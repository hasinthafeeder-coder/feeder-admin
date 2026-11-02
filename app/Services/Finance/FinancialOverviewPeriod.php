<?php

namespace App\Services\Finance;

/**
 * Inclusive calendar bounds for the financial overview.
 *
 * Null means that side is open. Dates are Y-m-d strings already validated
 * by the admin request.
 */
final class FinancialOverviewPeriod
{
    public function __construct(
        public readonly ?string $from,
        public readonly ?string $to,
    ) {}

    public function isBounded(): bool
    {
        return $this->from !== null || $this->to !== null;
    }
}
