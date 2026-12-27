<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\ApiCredential;
use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TwoFactorGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        app(TwoFactorGate::class)->accountChange($request, function (User $user) use ($request) {
            abort_if($user->isFrozen(), 403);
            $user->fill($request->safe()->only(['name', 'email']));
            $user->whatsapp = $request->validated('whatsapp');
            if ($user->role === 'member' && $request->has('store_name')) {
                $user->store_name = $request->validated('store_name');
            }

            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }

            $user->save();
        });

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $blockedReason = DB::transaction(function () use ($request, $user): ?string {
            $locked = User::lockForUpdate()->findOrFail($user->id);
            abort_if($locked->isFrozen(), 403);
            if ($locked->role === 'admin') {
                $this->recordDeletionEvent('account.deletion_blocked', $locked->id, $request->ip(), 422);

                return 'Akun admin tidak dapat dihapus melalui halaman profil. Gunakan prosedur pengelolaan admin.';
            }

            $hasBalance = Balance::where('user_id', $locked->id)->where('amount', '!=', 0)->exists();
            if ($hasBalance) {
                $this->recordDeletionEvent('account.deletion_blocked', $locked->id, $request->ip(), 422);

                return 'Akun masih memiliki saldo. Kosongkan saldo atau hubungi admin sebelum menghapus akun.';
            }

            $hasIntegrityHistory = Transaction::where('user_id', $locked->id)->exists()
                || Deposit::where('user_id', $locked->id)->exists()
                || BalanceMutation::where('user_id', $locked->id)->exists()
                || ApiCredential::where('user_id', $locked->id)->exists()
                || DB::table('member_tickets')->where('user_id', $locked->id)->exists()
                || DB::table('reseller_links')->where('member_id', $locked->id)->orWhere('sponsor_id', $locked->id)->exists()
                || DB::table('member_transfers')->where('sender_id', $locked->id)->orWhere('recipient_id', $locked->id)->exists()
                || DB::table('testimonials')->where('user_id', $locked->id)->exists()
                || DB::table('audit_logs')->where('actor_id', $locked->id)->exists()
                || DB::table('catalog_syncs')->where('actor_id', $locked->id)->exists()
                || DB::table('fraud_alerts')->where('reviewer_id', $locked->id)->exists()
                || DB::table('seller_order_logs')->where('actor_id', $locked->id)->exists();

            if ($hasIntegrityHistory) {
                $this->recordDeletionEvent('account.deletion_blocked', $locked->id, $request->ip(), 422);

                return 'Akun tidak dapat dihapus karena memiliki riwayat transaksi, deposit, mutasi saldo, kredensial API, atau catatan audit. Hubungi admin untuk penutupan akun.';
            }

            $this->recordDeletionEvent('account.deleted', null, $request->ip(), 200);
            DB::table('audit_logs')->insert([
                'actor_id' => null, 'action' => 'account.deleted', 'subject_type' => 'user',
                'subject_id' => $locked->id, 'before' => json_encode(['status' => $locked->status], JSON_THROW_ON_ERROR),
                'after' => json_encode(['deleted' => true, 'source' => 'self-service'], JSON_THROW_ON_ERROR),
                'ip' => $request->ip(), 'created_at' => now(),
            ]);
            $locked->delete();

            return null;
        }, 3);

        if ($blockedReason !== null) {
            throw ValidationException::withMessages(['account' => $blockedReason])->errorBag('userDeletion');
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    private function recordDeletionEvent(string $event, ?int $userId, ?string $ip, int $status): void
    {
        DB::table('security_events')->insert([
            'event' => $event, 'user_id' => $userId, 'ip' => $ip,
            'http_status' => $status, 'created_at' => now(),
        ]);
    }
}
