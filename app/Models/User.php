<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    public function apiCredentials()
    {
        return $this->hasMany(ApiCredential::class);
    }

    public function balance()
    {
        return $this->hasOne(Balance::class);
    }

    public function hasPremium(): bool
    {
        return $this->role === 'member' && filled($this->partner_code);
    }

    public function isSpecial(): bool
    {
        return $this->role === 'member' && $this->h2h_level === 'special';
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin' && ! $this->isFrozen() && $this->hasVerifiedEmail();
    }

    public function isFrozen(): bool
    {
        return ($this->status ?? 'active') !== 'active';
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'security_pin_hash',
        'partner_code',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    public function revokeAdminSessions(): void
    {
        $this->forceFill(['remember_token' => Str::random(60)])->save();
        if (config('session.driver') === 'database') {
            DB::table(config('session.table'))->where('user_id', $this->id)->delete();
        }
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'low_balance_threshold' => 'integer',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
