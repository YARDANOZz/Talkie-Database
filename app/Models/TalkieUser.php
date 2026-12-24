<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TalkieUser extends Model
{
    protected $fillable = [
        'firebase_uid',
        'email',
        'handle',
        'display_name',
        'bio',
        'avatar_url',
        'fcm_token',
        'fcm_platform',
        'campus_short_name',
        'campus_full_name',
        'angkatan',
        'nim_masked',
        'role_label',
        'status',
        'last_seen_at',
    ];

    protected $hidden = [
        'firebase_uid',
        'fcm_token',
        'fcm_platform',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    public function menfessPosts(): HasMany
    {
        return $this->hasMany(MenfessPost::class, 'talkie_user_id');
    }
}
