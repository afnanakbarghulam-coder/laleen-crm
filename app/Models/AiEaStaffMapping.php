<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiEaStaffMapping extends Model
{
    public const ROLES = [
        'owner' => 'Owner',
        'sales_coordinator' => 'Sales Coordinator',
        'chat_agent' => 'Chat Support Agent',
        'social_editor' => 'Social Media Editor',
        'b2b_partner' => 'B2B Marketing Partner',
        'branch_manager' => 'Branch Manager',
    ];

    protected $table = 'ai_ea_staff_mappings';

    protected $fillable = [
        'user_id',
        'name',
        'role',
        'telegram_user_id',
        'telegram_username',
        'active',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'telegram_user_id' => 'integer',
        'active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function nudges(): HasMany
    {
        return $this->hasMany(AiEaNudge::class, 'assigned_staff_id');
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role] ?? ucwords(str_replace('_', ' ', (string) $this->role));
    }

    /**
     * Format a clean Telegram HTML mention (`@username` if available, else `<a href="tg://user?id=...">Name</a>`, else bold Name).
     */
    public function telegramMentionHtml(): string
    {
        $username = ltrim(trim((string) ($this->telegram_username ?? '')), '@');
        if ($username !== '') {
            return '@' . e($username);
        }

        if ($this->telegram_user_id) {
            return '<a href="tg://user?id=' . (int) $this->telegram_user_id . '">' . e($this->name) . '</a>';
        }

        return '<b>' . e($this->name) . '</b>';
    }

    public static function findByTelegramIdentity(?int $telegramUserId, ?string $username = null): ?self
    {
        if ($telegramUserId !== null && $telegramUserId > 0) {
            $byId = static::where('telegram_user_id', $telegramUserId)->first();
            if ($byId) {
                return $byId;
            }
        }

        $cleanUser = ltrim(strtolower(trim((string) ($username ?? ''))), '@');
        if ($cleanUser !== '') {
            return static::whereRaw("LOWER(REPLACE(COALESCE(telegram_username, ''), '@', '')) = ?", [$cleanUser])->first();
        }

        return null;
    }

    public static function findActiveByNameOrRole(?string $nameHint = null, ?string $roleHint = null): ?self
    {
        $cleanName = strtolower(trim((string) ($nameHint ?? '')));
        if ($cleanName !== '') {
            $all = static::where('active', true)->get();
            foreach ($all as $row) {
                $rowLower = strtolower(trim((string) $row->name));
                if ($rowLower === $cleanName || str_contains($cleanName, $rowLower) || str_contains($rowLower, $cleanName)) {
                    return $row;
                }
            }
        }

        if ($roleHint !== null && $roleHint !== '') {
            return static::where('active', true)->where('role', $roleHint)->orderBy('id')->first();
        }

        return null;
    }
}
