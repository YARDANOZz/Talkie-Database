<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserNotification extends Model
{
    protected $fillable = [
        'recipient_email',
        'actor_email',
        'actor_name',
        'actor_avatar_url',
        'type',
        'title',
        'body',
        'related_post_id',
        'related_chat_id',
        'is_read',
    ];

    protected function casts(): array
    {
        return [
            'is_read' => 'boolean',
        ];
    }
}
