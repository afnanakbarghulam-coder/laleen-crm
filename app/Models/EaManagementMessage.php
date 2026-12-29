<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EaManagementMessage extends Model
{
    public const SENDER_EA = 'ea';
    public const SENDER_STAFF = 'staff';
    public const SENDER_OWNER = 'owner';

    protected $table = 'ea_management_messages';

    protected $fillable = [
        'thread_id',
        'sender_type',
        'sender_user_id',
        'body',
        'metadata',
    ];

    protected $casts = [
        'thread_id' => 'integer',
        'sender_user_id' => 'integer',
        'metadata' => 'array',
    ];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(EaManagementThread::class, 'thread_id');
    }

    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function senderLabel(): string
    {
        return match ($this->sender_type) {
            self::SENDER_EA => 'Laleen EA',
            self::SENDER_OWNER => 'Afnan (Owner)',
            default => $this->senderUser?->name ?: 'Staff',
        };
    }
}
