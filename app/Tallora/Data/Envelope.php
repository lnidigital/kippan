<?php

namespace App\Tallora\Data;

/**
 * One category's allowance per budget period. What has been spent against it
 * is computed, never stored.
 */
final readonly class Envelope
{
    public function __construct(
        public string $id,
        public string $categoryId,
        public int $budgetCents,
        public bool $rollover = false,
    ) {}

    /**
     * @param  array<string, mixed>  $json  The app's Envelope JSON.
     */
    public static function fromArray(array $json): self
    {
        return new self(
            id: (string) $json['id'],
            categoryId: (string) ($json['categoryId'] ?? ''),
            budgetCents: (int) ($json['budgetCents'] ?? 0),
            rollover: (bool) ($json['rollover'] ?? false),
        );
    }
}
