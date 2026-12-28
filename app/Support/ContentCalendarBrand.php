<?php

namespace App\Support;

class ContentCalendarBrand
{
    public const SALON = 'laleen_beauty_salon';
    public const RITUALS = 'laleen_rituals';

    public const PLAN_STORIES = 'stories';
    public const PLAN_REELS = 'reels';

    /**
     * @var array<string, array{
     *   key: string,
     *   label: string,
     *   short_label: string,
     *   subtitle: string,
     *   timezone: string,
     *   timezone_short: string,
     *   stories_per_day: int,
     *   default_slot_times: array<int, string>
     * }>
     */
    public const DEFINITIONS = [
        self::SALON => [
            'key' => self::SALON,
            'label' => 'Laleen Beauty Salon',
            'short_label' => 'Laleen Beauty Salon',
            'subtitle' => 'Doha — Old Airport & Al Wakrah',
            'timezone' => 'Asia/Qatar',
            'timezone_short' => 'AST',
            'stories_per_day' => 5,
            'default_slot_times' => [
                1 => '11:30 AM',
                2 => '3:00 PM',
                3 => '6:30 PM',
                4 => '9:30 PM',
                5 => '10:30 PM',
            ],
        ],
        self::RITUALS => [
            'key' => self::RITUALS,
            'label' => 'Laleen Rituals',
            'short_label' => 'Laleen Rituals',
            'subtitle' => 'Pakistan E-Commerce',
            'timezone' => 'Asia/Karachi',
            'timezone_short' => 'PKT',
            'stories_per_day' => 5,
            'default_slot_times' => [
                1 => '11:30 AM',
                2 => '3:00 PM',
                3 => '6:30 PM',
                4 => '9:30 PM',
                5 => '10:30 PM',
            ],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function normalize(?string $raw): string
    {
        $clean = strtolower(trim((string) $raw));
        if (in_array($clean, [self::RITUALS, 'rituals', 'laleen-rituals', 'laleen rituals'], true)) {
            return self::RITUALS;
        }

        return self::SALON;
    }

    /**
     * @return array{
     *   key: string,
     *   label: string,
     *   short_label: string,
     *   subtitle: string,
     *   timezone: string,
     *   timezone_short: string,
     *   stories_per_day: int,
     *   default_slot_times: array<int, string>
     * }
     */
    public static function meta(string $brand): array
    {
        $key = self::normalize($brand);

        return self::DEFINITIONS[$key];
    }

    public static function label(string $brand): string
    {
        return self::meta($brand)['label'];
    }

    public static function storiesPerDay(string $brand): int
    {
        return self::meta($brand)['stories_per_day'];
    }

    public static function timezone(string $brand): string
    {
        return self::meta($brand)['timezone'];
    }
}
