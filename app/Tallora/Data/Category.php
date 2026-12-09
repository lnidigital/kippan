<?php

namespace App\Tallora\Data;

final readonly class Category
{
    public function __construct(
        public string $id,
        public string $name,
        public int $hueIndex,
        public bool $isIncome = false,
        public bool $hidden = false,
        public ?string $description = null,
    ) {}

    /**
     * @param  array<string, mixed>  $json  The app's Category JSON.
     */
    public static function fromArray(array $json): self
    {
        return new self(
            id: (string) $json['id'],
            name: (string) ($json['name'] ?? ''),
            hueIndex: (int) ($json['hueIndex'] ?? 0),
            isIncome: (bool) ($json['isIncome'] ?? false),
            hidden: (bool) ($json['hidden'] ?? false),
            description: isset($json['description']) && $json['description'] !== '' ? (string) $json['description'] : null,
        );
    }
}
