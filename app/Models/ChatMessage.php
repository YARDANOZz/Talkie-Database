<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChatMessage extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'chat_room_id',
        'sender_email',
        'is_me',
        'text',
        'time',
        'type',
        'media_path',
        'file_name',
        'file_size',
        'duration',
        'delivered_at',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'is_me' => 'boolean',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    public function chatRoom(): BelongsTo
    {
        return $this->belongsTo(ChatRoom::class, 'chat_room_id');
    }

    public function pollVotes(): HasMany
    {
        return $this->hasMany(ChatPollVote::class, 'chat_message_id');
    }
}
