<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenfessComment extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'post_id',
        'parent_id',
        'user_email',
        'author_name',
        'time_ago',
        'text',
        'likes_count',
        'legacy_likes_count',
        'is_liked',
        'avatar_initials',
        'avatar_bg_color',
        'reply_to_user',
        'image_path',
    ];

    protected function casts(): array
    {
        return [
            'is_liked' => 'boolean',
            'likes_count' => 'integer',
            'legacy_likes_count' => 'integer',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(MenfessPost::class, 'post_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(MenfessComment::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(MenfessComment::class, 'parent_id')
            ->orderBy('created_at');
    }
}
