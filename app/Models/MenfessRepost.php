<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenfessRepost extends Model
{
    public const PRIVACY_ONLY_ME = 'only_me';

    public const PRIVACY_FRIENDS = 'friends';

    public const PRIVACY_EVERYONE = 'everyone';

    public const PRIVACY_VALUES = [
        self::PRIVACY_ONLY_ME,
        self::PRIVACY_FRIENDS,
        self::PRIVACY_EVERYONE,
    ];

    protected $fillable = [
        'post_id',
        'user_email',
        'privacy',
    ];

    public function post(): BelongsTo
    {
        return $this->belongsTo(MenfessPost::class, 'post_id');
    }
}
