<?php

namespace App\Models;

use App\Services\OpsAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class EaExecutiveMemory extends Model
{
    public const CATEGORY_OWNER_DIRECTIVE = 'owner_directive';
    public const CATEGORY_TEAM_CONTEXT = 'team_context';
    public const CATEGORY_TEMPORARY_EXCEPTION = 'temporary_exception';
    public const CATEGORY_STRATEGIC_DECISION = 'strategic_decision';

    public const CATEGORIES = [
        self::CATEGORY_OWNER_DIRECTIVE => 'Owner Directive',
        self::CATEGORY_TEAM_CONTEXT => 'Team Context',
        self::CATEGORY_TEMPORARY_EXCEPTION => 'Temporary Exception',
        self::CATEGORY_STRATEGIC_DECISION => 'Strategic Decision',
    ];

    public const SOURCE_LIVE_VOICE = 'live_voice';
    public const SOURCE_OWNER_CHAT = 'owner_chat';
    public const SOURCE_MANUAL = 'manual';

    public const SOURCES = [
        self::SOURCE_LIVE_VOICE => 'Live Voice',
        self::SOURCE_OWNER_CHAT => 'Owner Chat',
        self::SOURCE_MANUAL => 'Manual',
    ];

    protected $table = 'ea_executive_memories';

    protected $fillable = [
        'category',
        'subject',
        'content',
        'source',
        'expires_at',
        'is_active',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function scopeActive(Builder $query, ?Carbon $asOf = null): Builder
    {
        $now = $asOf ? $asOf->copy() : now();

        return $query
            ->where('is_active', true)
            ->where(function (Builder $q) use ($now) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            });
    }

    public function scopeRecentActive(Builder $query, int $limit = 20, ?Carbon $asOf = null): Builder
    {
        return $query
            ->active($asOf)
            ->orderByDesc('id')
            ->limit(max(1, $limit));
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucwords(str_replace('_', ' ', (string) $this->category));
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? ucwords(str_replace('_', ' ', (string) $this->source));
    }

    public function isExpired(?Carbon $asOf = null): bool
    {
        $now = $asOf ? $asOf->copy() : now();

        return ! $this->is_active || ($this->expires_at !== null && $this->expires_at->lte($now));
    }

    public function expiresLabelAst(): string
    {
        if (! $this->expires_at) {
            return 'Permanent';
        }

        return 'Expires ' . $this->expires_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('j M Y');
    }
}
