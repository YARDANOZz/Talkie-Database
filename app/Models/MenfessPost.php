<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenfessPost extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'talkie_user_id',
        'user_email',
        'author_name',
        'author_handle',
        'time_ago',
        'target_title',
        'content',
        'tag',
        'category',
        'base_type',
        'is_anonymous',
        'allow_comments',
        'likes_count',
        'legacy_likes_count',
        'is_liked',
        'replies_count',
        'repost_count',
        'legacy_repost_count',
        'is_reposted',
        'is_saved',
        'is_user_post',
        'image_path',
        'video_path',
        'music_title',
        'liked_by_text',
        'hashtag',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'is_anonymous' => 'boolean',
            'allow_comments' => 'boolean',
            'is_liked' => 'boolean',
            'is_reposted' => 'boolean',
            'is_saved' => 'boolean',
            'is_user_post' => 'boolean',
            'likes_count' => 'integer',
            'legacy_likes_count' => 'integer',
            'replies_count' => 'integer',
            'repost_count' => 'integer',
            'legacy_repost_count' => 'integer',
        ];
    }

    public function talkieUser(): BelongsTo
    {
        return $this->belongsTo(TalkieUser::class, 'talkie_user_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(MenfessComment::class, 'post_id')
            ->whereNull('parent_id')
            ->orderBy('created_at');
    }

    public function allComments(): HasMany
    {
        return $this->hasMany(MenfessComment::class, 'post_id')
            ->orderBy('created_at');
    }

    public function reposts(): HasMany
    {
        return $this->hasMany(MenfessRepost::class, 'post_id');
    }
}
