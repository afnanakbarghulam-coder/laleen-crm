<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramConfig extends Model
{
    public const TOPIC_KEYS = [
        'old_airport' => 'Old Airport Branch',
        'al_wakrah' => 'Al Wakrah Branch',
        'chat_leads' => 'Chat & Leads',
        'content_offers' => 'Content & Offers',
        'escalations' => 'Escalations',
    ];

    protected $table = 'telegram_config';

    protected $fillable = [
        'owner_chat_id',
        'hq_group_id',
        'topic_ids',
        'bot_enabled',
    ];

    protected $casts = [
        'owner_chat_id' => 'integer',
        'hq_group_id' => 'integer',
        'topic_ids' => 'array',
        'bot_enabled' => 'boolean',
    ];

    /**
     * Fetch or lazily create the singleton TelegramConfig row with canonical topic keys.
     */
    public static function current(): self
    {
        $config = static::query()->orderBy('id')->first();
        if (! $config) {
            $config = static::create([
                'owner_chat_id' => null,
                'hq_group_id' => null,
                'topic_ids' => static::emptyTopicMap(),
                'bot_enabled' => true,
            ]);
        }

        return $config;
    }

    /**
     * @return array<string, int|null>
     */
    public static function emptyTopicMap(): array
    {
        return [
            'old_airport' => null,
            'al_wakrah' => null,
            'chat_leads' => null,
            'content_offers' => null,
            'escalations' => null,
        ];
    }

    /**
     * Normalized topic IDs map with all 5 canonical keys present.
     *
     * @return array<string, int|null>
     */
    public function resolvedTopicIds(): array
    {
        $stored = is_array($this->topic_ids) ? $this->topic_ids : [];
        $out = [];
        foreach (array_keys(self::TOPIC_KEYS) as $key) {
            $val = $stored[$key] ?? null;
            $out[$key] = ($val !== null && $val !== '' && is_numeric($val)) ? (int) $val : null;
        }

        return $out;
    }

    public function topicThreadId(string $key): ?int
    {
        return $this->resolvedTopicIds()[$key] ?? null;
    }

    public function setTopicThreadId(string $key, ?int $threadId): void
    {
        if (! array_key_exists($key, self::TOPIC_KEYS)) {
            return;
        }

        $map = $this->resolvedTopicIds();
        $map[$key] = $threadId;
        $this->topic_ids = $map;
    }

    public function resolveTopicKeyByThreadId(?int $threadId): ?string
    {
        if ($threadId === null) {
            return null;
        }

        foreach ($this->resolvedTopicIds() as $key => $storedId) {
            if ($storedId !== null && $storedId === $threadId) {
                return $key;
            }
        }

        return null;
    }
}
