<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChatRoom extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'creator_email',
        'recipient_email',
        'name',
        'tag',
        'tag_color',
        'avatar_text',
        'avatar_color',
        'status',
        'has_megaphone',
        'has_online_dot',
        'is_anonim',
        'is_teman',
        'unread_count',
        'last_message',
        'last_time',
    ];

    protected function casts(): array
    {
        return [
            'has_megaphone' => 'boolean',
            'has_online_dot' => 'boolean',
            'is_anonim' => 'boolean',
            'is_teman' => 'boolean',
            'unread_count' => 'integer',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'chat_room_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
