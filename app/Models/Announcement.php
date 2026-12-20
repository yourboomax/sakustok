<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Announcement extends Model
{
    public const LEVELS = ['info' => 'Info', 'penting' => 'Penting', 'pemeliharaan' => 'Pemeliharaan'];

    protected $guarded = ['id'];

    protected $casts = ['is_published' => 'boolean', 'published_at' => 'datetime', 'active_until' => 'datetime'];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function scopeVisible($query)
    {
        return $query->where('is_published', true)->whereNotNull('published_at')->where('published_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('active_until')->orWhere('active_until', '>', now()));
    }
}
