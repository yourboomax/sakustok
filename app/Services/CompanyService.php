<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CompanyService
{
    public const CONTACT_RULES = [
        'address' => ['string', 'max:250'],
        'hotline' => ['string', 'max:30', 'regex:/\A\+?(?:[() .-]*[0-9]){6,15}[() .-]*\z/'],
        'support_email' => ['string', 'email:rfc', 'max:254'],
    ];

    /**
     * Katalog publik berupa ringkasan layanan per kategori (brand dan jumlah produk),
     * karena daftar per produk berisi belasan ribu baris dan membuat halaman berukuran megabyte.
     */
    public function catalog(): array
    {
        try {
            $query = $this->sellable();
        } catch (H2hException) {
            // Mode tak dikenali. Halaman publik tetap dapat dibuka tanpa penawaran.
            return [];
        }
        $rows = $query
            ->groupBy('c.type', 'p.brand')->orderBy('p.brand')
            ->get(['c.type', 'p.brand', DB::raw('COUNT(*) AS total')]);

        return $rows->groupBy('type')->all();
    }

    /**
     * Satu kategori untuk halaman /produk/{kategori}, atau null bila tidak ada produk siap jual.
     * Slug kategori dibatasi huruf, angka, dan tanda hubung agar aman dipakai di URL.
     */
    public function category(string $slug): ?array
    {
        if (! preg_match('/\A[a-z0-9-]{1,40}\z/D', $slug)) {
            return null;
        }
        $rows = $this->sellable()->where('c.slug', $slug)
            ->groupBy('c.id', 'c.slug', 'c.name', 'c.type', 'p.brand')->orderBy('p.brand')
            ->get(['c.slug', 'c.name', 'c.type', 'p.brand', DB::raw('COUNT(*) AS total')]);

        return $rows->isEmpty() ? null : [
            'slug' => $rows[0]->slug, 'name' => $rows[0]->name, 'type' => $rows[0]->type, 'brands' => $rows,
        ];
    }

    /** Satu brand dalam kategori, atau null bila slug tidak dikenal atau tidak ada produk siap jual. */
    public function brand(string $category, string $brand): ?array
    {
        if (! preg_match('/\A[a-z0-9-]{1,40}\z/D', $brand)) {
            return null;
        }
        $category = $this->category($category);
        if ($category === null) {
            return null;
        }
        $wanted = str_replace('-', ' ', $brand);
        $match = $category['brands']->first(fn ($row) => mb_strtolower($row->brand) === $wanted);

        return $match === null ? null : [...$category, 'brand' => $match->brand, 'total' => (int) $match->total];
    }

    public function brandProducts(string $category, string $brand): LengthAwarePaginator
    {
        return $this->sellable()->where('c.slug', $category)->where('p.brand', $brand)
            ->orderBy('p.name')->orderBy('p.id')
            ->paginate(24, ['p.name', 'p.description', 'p.process_estimate', 'p.notes']);
    }

    /** @return array<string, array{name: string, type: string, total: int}> */
    public function categoryIndex(): array
    {
        $rows = $this->sellable()->groupBy('c.slug', 'c.name', 'c.type')->orderBy('c.name')
            ->get(['c.slug', 'c.name', 'c.type', DB::raw('COUNT(*) AS total')]);

        $index = [];
        foreach ($rows as $row) {
            $index[$row->slug] = ['name' => $row->name, 'type' => $row->type, 'total' => (int) $row->total];
        }

        return $index;
    }

    /**
     * Hanya produk yang benar-benar bisa dijual: aktif, punya harga tier publik, dan
     * minimal satu seller aktif dengan harga di atas modal ditambah margin minimum.
     */
    private function sellable(): Builder
    {
        return DB::table('products as p')->whereNull('p.deleted_at')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->join('product_prices as prices', 'prices.product_id', '=', 'p.id')
            ->where('prices.tier', 'public')->where('p.environment', TradingMode::current())
            ->where('p.status', 'active')->where('c.type', '!=', 'sandbox')->whereNotNull('p.brand')
            ->whereExists(fn ($query) => $query->from('supplier_products as s')
                ->whereColumn('s.product_id', 'p.id')->where('s.is_active', true)->where('s.is_blocked', false)
                ->where('s.supplier', '!=', 'sandbox')->where('s.cost', '>', 0)
                ->whereRaw('s.cost <= prices.price - CASE WHEN prices.min_margin > 0 THEN prices.min_margin ELSE 0 END'));
    }

    public function publicData(): array
    {
        $info = DB::table('settings')->whereIn('key', ['address', 'hotline', 'support_email', 'min_deposit', 'site_name', 'maintenance_message'])->pluck('value', 'key');
        // Pengaturan lama bisa berisi spasi atau tanda baca saja.
        foreach (self::CONTACT_RULES as $key => $rules) {
            if (blank($info[$key] ?? null) || Validator::make([$key => $info[$key]], [$key => $rules])->fails()) {
                $info->forget($key);
            }
        }

        return [
            'company' => $info,
            'siteName' => filled($info['site_name'] ?? null) ? $info['site_name'] : null,
            'maintenance' => filled($info['maintenance_message'] ?? null) ? $info['maintenance_message'] : null,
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
        DB::transaction(function () use ($user, $input) {
            abort_unless(ActiveAccount::lock($user->id)->role === 'member', 403);
            DB::table('testimonials')->upsert([[
                'user_id' => $user->id, 'display_name' => $input['display_name'], 'quote' => $input['quote'],
                'published' => false, 'created_at' => now(), 'updated_at' => now(),
            ]], ['user_id'], ['display_name', 'quote', 'published', 'updated_at']);
        }, 3);
    }
}
