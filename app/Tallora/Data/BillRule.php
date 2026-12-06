<?php

namespace App\Tallora\Data;

use App\Enums\Cadence;
use App\Tallora\Day;
use DateTimeImmutable;

/**
 * Something that repeats: rent, a subscription, a salary. Expanded into dates
 * on demand, never written into the ledger. Signed like a transaction:
 * negative for money going out.
 */
final readonly class BillRule
{
    /**
     * @param  int  $anchorDay  Weekday 1–7 for weekly rules, day of month 1–31 otherwise.
     * @param  int  $anchorMonth  Month 1–12, for yearly rules only.
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $amountCents,
        public string $accountId,
        public Cadence $cadence,
        public int $anchorDay,
        public DateTimeImmutable $startsOn,
        public int $anchorMonth = 1,
        public ?string $categoryId = null,
        public ?DateTimeImmutable $endsOn = null,
        public bool $paused = false,
    ) {}

    public function isIncome(): bool
    {
        return $this->amountCents > 0;
    }

    /**
     * @param  array<string, mixed>  $json  The app's BillRule JSON.
     */
    public static function fromArray(array $json): self
    {
        return new self(
            id: (string) $json['id'],
            name: (string) ($json['name'] ?? ''),
            amountCents: (int) ($json['amountCents'] ?? 0),
            accountId: (string) ($json['accountId'] ?? ''),
            cadence: Cadence::tryFrom((string) ($json['cadence'] ?? '')) ?? Cadence::Monthly,
            anchorDay: (int) ($json['anchorDay'] ?? 1),
            startsOn: Day::parse((string) $json['startsOn']),
            anchorMonth: (int) ($json['anchorMonth'] ?? 1),
            categoryId: isset($json['categoryId']) ? (string) $json['categoryId'] : null,
            endsOn: isset($json['endsOn']) ? Day::parse((string) $json['endsOn']) : null,
            paused: (bool) ($json['paused'] ?? false),
        );
    }
}
