<?php

namespace App\Tallora\Results;

/**
 * One rectangle of the spending treemap.
 */
final readonly class TreeCell
{
    public function __construct(
        public string $id,
        public float $value,
        public float $left,
        public float $top,
        public float $width,
        public float $height,
    ) {}
}
