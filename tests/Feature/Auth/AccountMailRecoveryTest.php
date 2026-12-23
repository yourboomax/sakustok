<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AccountMailRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['mail.default' => 'array']);
        Event::listen(MessageSending::class, fn () => throw new TransportException('simulasi transport privat'));
    }

    public function test_failed_delivery_leaves_one_unverified_account_that_can_request_a_signed_link(): void
    {
        $this->post('/register', [
            'email' => 'uji@example.com', 'name' => 'Akun Uji', 'whatsapp' => '081234567890',
            'terms' => '1', 'password' => 'SandiAman123', 'password_confirmation' => 'SandiAman123',
        ])->assertRedirect('/verify-email')->assertSessionHas('status', 'verification-send-failed');
        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->get('/verify-email')->assertOk()->assertSee('Pengiriman email belum dapat dipastikan')
            ->assertSee('Kirim ulang')->assertDontSee('simulasi transport privat');
        $this->get('/deposit')->assertRedirect('/verify-email');
        $this->from('/verify-email')->post('/email/verification-notification')
            ->assertRedirect('/verify-email')->assertSessionHas('status', 'verification-send-failed');
        $this->get('/verify-email')->assertSee('Pengiriman email belum dapat dipastikan')
            ->assertDontSee('Tautan verifikasi baru sudah dikirim');
        $this->from('/profile')->post('/email/verification-notification')->assertRedirect('/profile');
        $this->get('/profile')->assertOk()->assertSee('Pengiriman email belum dapat dipastikan');
        $this->assertFalse($user->refresh()->hasVerifiedEmail());
        Notification::fake();
        $this->from('/verify-email')->post('/email/verification-notification')
            ->assertSessionHas('status', 'verification-link-sent');
        $link = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->actionUrl;
        $this->get($link.'&ubah=1')->assertForbidden();
        $this->assertFalse($user->refresh()->hasVerifiedEmail());
        $this->get($link)->assertRedirect();
        $this->assertTrue($user->refresh()->hasVerifiedEmail());
        $this->post('/email/verification-notification')->assertRedirect();
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_reset_transport_failure_and_throttle_have_the_same_generic_result_as_an_unknown_email(): void
    {
        $user = User::factory()->create();
        foreach ([$user->email, $user->email, 'unknown@example.com'] as $email) {
            $this->from('/forgot-password')->post('/forgot-password', compact('email'))
                ->assertRedirect('/forgot-password')->assertSessionHasNoErrors()
                ->assertSessionHas('status', __('passwords.sent'));
        }
        $this->get('/forgot-password')->assertSee('Jika email terdaftar')->assertSee('coba lagi')
            ->assertDontSee('sudah dikirim')->assertDontSee('simulasi transport privat');
        $this->travel(2)->minutes();
        Notification::fake();
        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        $this->assertGuest();
    }
}
