<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class CompanyService
{
    /**
     * Katalog publik berupa ringkasan layanan per kategori (brand dan jumlah produk),
     * karena daftar per produk berisi belasan ribu baris dan membuat halaman berukuran megabyte.
     */
    public function catalog(): array
    {
        $rows = DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->join('product_prices as prices', 'prices.product_id', '=', 'p.id')
            ->where('prices.tier', 'public')->where('p.environment', TradingMode::current())
            ->where('p.status', 'active')->where('c.type', '!=', 'sandbox')->whereNotNull('p.brand')
            ->whereExists(fn ($query) => $query->from('supplier_products as s')
                ->whereColumn('s.product_id', 'p.id')->where('s.is_active', true)->where('s.is_blocked', false)
                ->where('s.cost', '>', 0)->whereRaw('s.cost + prices.min_margin <= prices.price'))
            ->groupBy('c.type', 'p.brand')->orderBy('p.brand')
            ->get(['c.type', 'p.brand', DB::raw('COUNT(*) AS total')]);

        return $rows->groupBy('type')->all();
    }

    public function publicData(): array
    {
        $info = DB::table('settings')->whereIn('key', ['address', 'hotline', 'support_email', 'min_deposit'])->pluck('value', 'key');

        return [
            'company' => $info,
            'minimum' => (int) ($info['min_deposit'] ?? config('h2h.tripay.minimum')),
            'testimonials' => DB::table('testimonials')->where('published', true)->latest('updated_at')->limit(6)->get(['display_name', 'quote']),
        ];
    }

    public function contact(array $input): void
    {
        DB::table('contact_messages')->insert([...$input, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function subscribe(string $email): void
    {
        DB::table('newsletter_subscribers')->insertOrIgnore(['email' => strtolower($email), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function testimonial(User $user, array $input): void
    {
        abort_unless($user->role === 'member' && ! $user->isFrozen() && $user->hasVerifiedEmail(), 403);
        DB::table('testimonials')->upsert([[
            'user_id' => $user->id, 'display_name' => $input['display_name'], 'quote' => $input['quote'],
            'published' => false, 'created_at' => now(), 'updated_at' => now(),
        ]], ['user_id'], ['display_name', 'quote', 'published', 'updated_at']);
    }
}
