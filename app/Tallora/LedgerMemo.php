<?php

namespace App\Tallora;

use Closure;

/**
 * The ledgers built during one request, so a page and the dialogs on it
 * (the entry window, the bill window, card credits) load the organization's
 * accounts, categories, budgets, bills and entries once instead of each.
 *
 * Any write to the database empties it (see AppServiceProvider), so figures
 * worked out after a save always come from what was saved.
 */
final class LedgerMemo
{
    /** @var array<string, mixed> */
    private array $items = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $make
     * @return T
     */
    public function remember(string $key, Closure $make): mixed
    {
        return $this->items[$key] ??= $make();
    }

    public function flush(): void
    {
        $this->items = [];
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }
}
