<?php

namespace App\Tallora\Data;

use App\Enums\TransactionKind;
use App\Tallora\Day;
use DateTimeImmutable;

/**
 * One ledger row. The amount is signed in the direction money moved for the
 * account: an expense is negative, income positive, and the two halves of a
 * transfer are equal and opposite.
 */
final readonly class Txn
{
    public function __construct(
        public string $id,
        public DateTimeImmutable $date,
        public string $accountId,
        public int $amountCents,
        public TransactionKind $kind,
        public ?string $categoryId = null,
        public string $note = '',
        public ?string $transferId = null,
        public bool $isSample = false,
    ) {}

    /**
     * @param  array<string, mixed>  $json  The app's Txn JSON.
     */
    public static function fromArray(array $json): self
    {
        return new self(
            id: (string) $json['id'],
            date: Day::parse((string) $json['date']),
            accountId: (string) ($json['accountId'] ?? ''),
            amountCents: (int) ($json['amountCents'] ?? 0),
            kind: TransactionKind::tryFrom((string) ($json['kind'] ?? '')) ?? TransactionKind::Expense,
            categoryId: isset($json['categoryId']) ? (string) $json['categoryId'] : null,
            note: (string) ($json['note'] ?? ''),
            transferId: isset($json['transferId']) ? (string) $json['transferId'] : null,
            isSample: (bool) ($json['isSample'] ?? false),
        );
    }
}
