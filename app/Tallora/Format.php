<?php

namespace App\Tallora;

use App\Enums\AccountKind;
use DateTimeImmutable;

/**
 * How the app prints money, dates and counts, so the web reads the same.
 * Mirrors the app's lib/app/core/utils/formatters.dart.
 */
class Format
{
    /** The app's category colors, by the index stored on each category. */
    private const HUES = [
        '#6C7BC4', '#8A7BB0', '#B07B96', '#B08A6C', '#9AA36C', '#6CA391',
        '#6C93A3', '#8896A8', '#A8879A', '#7B8FA0', '#A39A6C', '#97A38A',
    ];

    /**
     * `$1,234.56`. With $signed, prefixes `+` or `-`; otherwise only a
     * negative amount gets a sign.
     */
    public static function money(int $cents, string $symbol = '$', bool $signed = false): string
    {
        $abs = abs($cents);
        $body = number_format(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        $prefix = $signed ? ($cents < 0 ? '-' : '+') : ($cents < 0 ? '-' : '');

        return $prefix.$symbol.$body;
    }

    /**
     * What a person typed as an amount, in cents: `12.50`, `$1,200`, `-450`.
     * Null when it is not an amount, or is beyond what the ledger holds.
     */
    public static function parseCents(string $typed, string $symbol = '$', bool $allowNegative = false): ?int
    {
        $typed = str_replace([',', ' ', $symbol], '', trim($typed));
        $negative = $allowNegative && str_starts_with($typed, '-');
        $typed = $negative ? substr($typed, 1) : $typed;

        if (! preg_match('/^\d+(\.\d{1,2})?$|^\.\d{1,2}$/', $typed)) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $typed), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        if ($cents > LedgerRules::MAX_CENTS) {
            return null;
        }

        return $negative ? -$cents : $cents;
    }

    /** `12.50`, `-450.00`: cents as a form field shows them. */
    public static function decimal(int $cents): string
    {
        $abs = abs($cents);

        return ($cents < 0 ? '-' : '').intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * `$1.2k`, `$980`: for a chart axis, where four significant figures on
     * every gridline is noise. Mirrors the app's `Money.compact`.
     */
    public static function compact(int $cents, string $symbol = '$'): string
    {
        $units = abs($cents) / 100;

        $body = match (true) {
            $units >= 1_000_000 => number_format($units / 1_000_000, 1, '.', '').'m',
            $units >= 1000 => number_format($units / 1000, $units >= 10000 ? 0 : 1, '.', '').'k',
            default => (string) round($units),
        };

        return ($cents < 0 ? '-' : '').$symbol.$body;
    }

    /** `September 2026` */
    public static function monthYear(DateTimeImmutable $date): string
    {
        return $date->format('F Y');
    }

    /** `16 Sep` */
    public static function shortDate(DateTimeImmutable $date): string
    {
        return $date->format('j M');
    }

    /** `Wed, 16 Sep` */
    public static function dayDate(DateTimeImmutable $date): string
    {
        return $date->format('D, j M');
    }

    /** `16 September 2026` */
    public static function fullDate(DateTimeImmutable $date): string
    {
        return $date->format('j F Y');
    }

    /** `Today`, `Yesterday`, `4 days ago`, then the date after a week. */
    public static function relativeDay(DateTimeImmutable $date, DateTimeImmutable $today): string
    {
        $days = Day::between($date, $today);

        return match (true) {
            $days === 0 => 'Today',
            $days === 1 => 'Yesterday',
            $days > 1 && $days < 7 => "$days days ago",
            default => self::shortDate($date),
        };
    }

    /** `1 day`, `3 days` */
    /** "840 KB", "2.4 MB": a file's size. */
    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => round($bytes / 1048576, 1).' MB',
            $bytes >= 1024 => round($bytes / 1024).' KB',
            default => $bytes.' B',
        };
    }

    public static function plural(int $count, string $singular, ?string $plural = null): string
    {
        return $count.' '.($count === 1 ? $singular : ($plural ?? $singular.'s'));
    }

    public static function hue(?int $index): string
    {
        return $index === null ? '#8896A8' : self::HUES[$index % count(self::HUES)];
    }

    public static function accountKind(AccountKind $kind): string
    {
        return match ($kind) {
            AccountKind::Cash => 'Cash',
            AccountKind::Checking => 'Checking',
            AccountKind::Savings => 'Savings',
            AccountKind::Card => 'Card',
        };
    }
}
