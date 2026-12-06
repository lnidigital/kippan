<?php

namespace App\Tallora\Data;

use App\Tallora\Day;
use DateTimeImmutable;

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
        public ?int $targetCents = null,
        public ?DateTimeImmutable $targetDate = null,
        public ?DateTimeImmutable $startsOn = null,
    ) {}

    /**
     * An envelope with a target is a goal: set aside for later, not for spending today.
     */
    public function isGoal(): bool
    {
        return $this->targetCents !== null;
    }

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
            targetCents: isset($json['targetCents']) ? (int) $json['targetCents'] : null,
            targetDate: isset($json['targetDate']) ? Day::parse((string) $json['targetDate']) : null,
            startsOn: isset($json['startsOn']) ? Day::parse((string) $json['startsOn']) : null,
        );
    }
}
