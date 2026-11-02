<?php

namespace App\Services\LoadTest;

use RuntimeException;

/**
 * In-memory reservation of already-available variant quantities.
 *
 * Non-consuming orders do not reduce the balance. The ledger never
 * increases stock and never writes inventory rows.
 */
final class LoadTestStockLedger
{
    /**
     * @param  array<int, int>  $remaining
     */
    public function __construct(
        private array $remaining,
    ) {}

    public function accepts(int $variantId, int $quantity, bool $consumes): bool
    {
        if ($quantity < 1 || ! array_key_exists($variantId, $this->remaining)) {
            return false;
        }

        if (! $consumes) {
            return true;
        }

        return (int) $this->remaining[$variantId] >= $quantity;
    }

    public function take(int $variantId, int $quantity, bool $consumes): void
    {
        if ($quantity < 1) {
            throw new RuntimeException('Variant quantity must be at least 1.');
        }

        if (! $consumes) {
            if (! array_key_exists($variantId, $this->remaining)) {
                throw new RuntimeException('Variant '.$variantId.' is not in the load-test catalog.');
            }

            return;
        }

        $available = (int) ($this->remaining[$variantId] ?? 0);
        if ($available < $quantity) {
            throw new RuntimeException(
                'Variant '.$variantId.' has '.$available.' available and the plan needs '.$quantity.'.'
            );
        }

        $this->remaining[$variantId] = $available - $quantity;
    }
}
