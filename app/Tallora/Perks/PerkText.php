<?php

namespace App\Tallora\Perks;

use App\Models\CardPerk;
use App\Tallora\Format;
use App\Tallora\Ledger;

/**
 * How a card perk reads in a list: "3% · Eating out", "$15 a month · at Uber".
 */
final class PerkText
{
    public static function describe(CardPerk $perk, Ledger $ledger, string $symbol): string
    {
        return match ($perk->kind) {
            'reward' => self::percent((int) $perk->rate_bp).' · '.($perk->category_client_id !== null ? $ledger->categoryName($perk->category_client_id) : __('everything else')),
            'credit' => Format::money((int) $perk->amount_cents, $symbol).' '.self::per((string) $perk->cadence).($perk->merchant ? ' · '.__('at :m', ['m' => $perk->merchant]) : ($perk->category_client_id ? ' · '.$ledger->categoryName($perk->category_client_id) : '')),
            'fee' => Format::money((int) $perk->amount_cents, $symbol).' '.__('a year').($perk->month ? ' · '.__('charged in :m', ['m' => date('F', (int) mktime(0, 0, 0, $perk->month, 1))]) : ''),
            default => '',
        };
    }

    public static function percent(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.').'%';
    }

    public static function per(string $cadence): string
    {
        return match ($cadence) {
            'quarterly' => __('a quarter'),
            'semiannual' => __('every six months'),
            'yearly' => __('a year'),
            default => __('a month'),
        };
    }
}
