<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\Category;
use App\Models\Deposit;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk()->assertSee('Email terverifikasi')
            ->assertSee('Simpan profil')->assertSee('Simpan kata sandi')
            ->assertSee('Hapus akun')->assertDontSee('Kirim ulang tautan verifikasi');
    }

    public function test_unverified_profile_has_a_separate_verification_form(): void
    {
        $this->actingAs(User::factory()->unverified()->create())->get('/profile')
            ->assertOk()->assertSee('Email belum terverifikasi')
            ->assertSee('form="send-verification"', false)
            ->assertSee('action="'.route('verification.send').'"', false);
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
                'whatsapp' => '081234567890',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
                'whatsapp' => '081234567890',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($user->fresh());
        $this->assertDatabaseHas('security_events', ['event' => 'account.deleted', 'http_status' => 200]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.deleted', 'subject_type' => 'user', 'subject_id' => $user->id]);
    }

    public function test_profile_update_normalizes_uppercase_email_and_rejects_disposable_and_duplicate(): void
    {
        $other = User::factory()->create(['email' => 'existing@example.com']);
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/profile', [
            'name' => 'Test User',
            'whatsapp' => '081234567890',
            'email' => '  USER.UPPER@Example.COM  ',
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');

        $this->assertSame('user.upper@example.com', $user->refresh()->email);
        $this->assertNull($user->email_verified_at);

        $this->patch('/profile', [
            'name' => 'Test User',
            'whatsapp' => '081234567890',
            'email' => 'EXISTING@EXAMPLE.COM',
        ])->assertSessionHasErrors('email');

        $this->patch('/profile', [
            'name' => 'Test User',
            'whatsapp' => '081234567890',
            'email' => 'baru@mailinator.com',
        ])->assertSessionHasErrors('email');

        $this->patch('/profile', [
            'name' => 'Test User',
            'whatsapp' => '081234567890',
            'email' => 'baru@sub.yopmail.com',
        ])->assertSessionHasErrors('email');

        $this->assertSame('user.upper@example.com', $user->refresh()->email);
        $this->assertSame('existing@example.com', $other->refresh()->email);
    }

    public function test_account_with_non_zero_balance_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        Balance::create(['user_id' => $user->id, 'amount' => 15000]);

        $this->actingAs($user)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'account');

        $this->assertAuthenticated();
        $this->assertNotNull($user->fresh());
        $this->assertDatabaseHas('balances', ['user_id' => $user->id, 'amount' => 15000]);
        $this->assertDatabaseHas('security_events', ['event' => 'account.deletion_blocked', 'user_id' => $user->id]);
    }

    public function test_account_with_transaction_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $category = Category::create(['name' => 'Game', 'slug' => 'game', 'type' => 'game']);
        $product = Product::create([
            'category_id' => $category->id, 'sku' => 'SKU-DEL-1', 'environment' => 'mock',
            'name' => 'Item', 'brand' => 'Brand', 'status' => 'active',
        ]);
        Transaction::create([
            'trx_id' => 'SKS-DEL-1', 'user_id' => $user->id, 'ref_id' => 'REF-DEL-1',
            'sku' => 'SKU-DEL-1', 'environment' => 'mock', 'max_cost' => 1000,
            'product_id' => $product->id, 'destination' => '123456', 'price' => 1500, 'cost' => 1000,
            'status' => 'success', 'channel' => 'panel', 'mode' => 'production',
        ]);

        $this->actingAs($user)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'account');

        $this->assertNotNull($user->fresh());
        $this->assertDatabaseHas('transactions', ['trx_id' => 'SKS-DEL-1']);
        $this->assertDatabaseHas('security_events', ['event' => 'account.deletion_blocked', 'user_id' => $user->id]);
    }

    public function test_account_with_deposit_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        Deposit::create([
            'user_id' => $user->id, 'merchant_ref' => 'DEP-DEL-1', 'method' => 'QRIS',
            'environment' => 'mock', 'amount' => 50000, 'expired_at' => now()->addHour(), 'status' => 'expired',
        ]);

        $this->actingAs($user)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'account');

        $this->assertNotNull($user->fresh());
        $this->assertDatabaseHas('deposits', ['merchant_ref' => 'DEP-DEL-1']);
        $this->assertDatabaseHas('security_events', ['event' => 'account.deletion_blocked', 'user_id' => $user->id]);
    }

    public function test_account_with_api_credential_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], null);

        $this->actingAs($user)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'account');

        $this->assertNotNull($user->fresh());
        $this->assertDatabaseHas('api_credentials', ['user_id' => $user->id]);
        $this->assertDatabaseHas('security_events', ['event' => 'account.deletion_blocked', 'user_id' => $user->id]);
    }

    public function test_account_with_balance_mutation_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        DB::table('balance_mutations')->insert([
            'user_id' => $user->id, 'type' => 'adjustment', 'amount' => 0, 'balance_after' => 0,
            'reference_type' => 'audit', 'reference_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'account');

        $this->assertNotNull($user->fresh());
        $this->assertDatabaseHas('balance_mutations', ['user_id' => $user->id]);
    }

    public function test_account_with_seller_order_log_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $category = Category::create(['name' => 'Game', 'slug' => 'game', 'type' => 'game']);
        $product = Product::create([
            'category_id' => $category->id, 'sku' => 'SKU-SLOG-1', 'environment' => 'mock',
            'name' => 'Item', 'brand' => 'Brand', 'status' => 'active',
        ]);
        DB::table('seller_order_logs')->insert([
            'product_id' => $product->id, 'supplier_product_id' => null, 'actor_id' => $user->id,
            'before' => json_encode(['1' => 1]), 'after' => json_encode(['1' => 2]), 'created_at' => now(),
        ]);

        $this->actingAs($user)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'account');

        $this->assertNotNull($user->fresh());
        $this->assertDatabaseHas('seller_order_logs', ['actor_id' => $user->id]);
        $this->assertDatabaseHas('security_events', ['event' => 'account.deletion_blocked', 'user_id' => $user->id]);
    }

    public function test_admin_account_cannot_be_self_deleted_even_without_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'account');

        $this->assertAuthenticated();
        $this->assertNotNull($admin->fresh());
        $this->assertDatabaseHas('security_events', ['event' => 'account.deletion_blocked', 'user_id' => $admin->id]);
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('userDeletion', 'password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }
}
