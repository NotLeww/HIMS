<?php

namespace App\Enums;

enum ItemPriority: string
{
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';

    public function label(): string
    {
        return match ($this) {
            self::High => 'High Priority',
            self::Medium => 'Medium',
            self::Low => 'Low',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::High => 'High',
            self::Medium => 'Medium',
            self::Low => 'Low',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::High => 'Essential / must not stock out — prioritized for regular & urgent replenishment',
            self::Medium => 'Standard operational inventory',
            self::Low => 'Routine / non-urgent stock',
        };
    }

    public function weight(): int
    {
        return match ($this) {
            self::High => 3,
            self::Medium => 2,
            self::Low => 1,
        };
    }

    public function badgeStatus(): string
    {
        return match ($this) {
            self::High => 'high_priority',
            self::Medium => 'medium_priority',
            self::Low => 'low_priority',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::High->value => 'High — Essential / Must not stock out',
            self::Medium->value => 'Medium — Standard supply',
            self::Low->value => 'Low — Routine / Non-urgent',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function filterOptions(): array
    {
        return [
            self::High->value => 'High Priority (Essential)',
            self::Medium->value => 'Medium Priority (Standard)',
            self::Low->value => 'Low Priority (Routine)',
        ];
    }
}
