<?php

namespace App\Tallora\Data;

use App\Enums\AccountKind;

/**
 * Where money sits. Read by the engine; shaped like the app's Account.
 */
final readonly class Account
{
    public function __construct(
        public string $id,
        public string $name,
        public AccountKind $kind,
        public int $openingCents,
        public bool $archived = false,
    ) {}

    /**
     * @param  array<string, mixed>  $json  The app's Account JSON.
     */
    public static function fromArray(array $json): self
    {
        return new self(
            id: (string) $json['id'],
            name: (string) ($json['name'] ?? ''),
            kind: AccountKind::tryFrom((string) ($json['kind'] ?? '')) ?? AccountKind::Cash,
            openingCents: (int) ($json['openingCents'] ?? 0),
            archived: (bool) ($json['archived'] ?? false),
        );
    }
}
