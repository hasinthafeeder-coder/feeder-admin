<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementDeductionLine;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Read-only Admin presentation queries for Reseller Settlement Payment Batches.
 */
class AdminResellerSettlementReadService
{
    /**
     * @param  ?string  $reportType  PLUS, MINUS, or null for all batches (including COMBINED).
     */
    public function paginateBatches(int $perPage = 20, ?string $reportType = null): LengthAwarePaginator
    {
        $with = [
                'market',
                'invoices' => fn ($query) => $query->select([
                    'id',
                    'batch_id',
                    'reseller_id',
                    'currency_id',
                    'currency_code_snapshot',
                    'gross_earnings_total',
                    'debt_deduction_total',
                    'net_payable',
                    'amount_paid',
                    'outstanding_balance',
                    'payment_status',
                    'instruction_status',
                    'voided_at',
                    'effective_payment_id',
                ]),
                'reviewItems',
        ];

        if (Schema::hasTable('reseller_settlement_deduction_lines')) {
            $with[] = 'deductionLines';
        }

        $query = ResellerSettlementBatch::query()->with($with);

        if ($reportType === ResellerSettlementBatch::REPORT_TYPE_PLUS
            || $reportType === ResellerSettlementBatch::REPORT_TYPE_MINUS) {
            $query->where('report_type', $reportType);
        }

        $paginator = $query
            ->orderByDesc('settlement_date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $paginator->getCollection()->transform(function (ResellerSettlementBatch $batch): ResellerSettlementBatch {
            $invoices = $batch->invoices ?? collect();
            $deductionLines = $batch->relationLoaded('deductionLines')
                ? ($batch->deductionLines ?? collect())
                : collect();
            $isMinus = (string) ($batch->report_type ?? '') === ResellerSettlementBatch::REPORT_TYPE_MINUS;
            $batch->setAttribute(
                'reseller_count',
                $isMinus
                    ? $deductionLines->pluck('reseller_id')->unique()->count()
                    : $invoices->pluck('reseller_id')->unique()->count()
            );
            $batch->setAttribute(
                'payable_totals_by_currency',
                $isMinus
                    ? $this->deductionTotalsByCurrency($deductionLines)
                    : $this->netPayableTotalsByCurrency($invoices)
            );
            $batch->setAttribute(
                'currency_codes',
                $invoices->pluck('currency_code_snapshot')->filter()->unique()->sort()->values()->implode(', ')
            );
            $batch->setAttribute(
                'review_item_count',
                ($batch->reviewItems ?? collect())->count()
            );
            $batch->setAttribute(
                'settled_column',
                $this->settledColumnState($batch)
            );

            return $batch;
        });

        return $paginator;
    }

    /**
     * Tab counts for the Payment Batches list. Uses persisted report_type only.
     *
     * @return array{all: int, PLUS: int, MINUS: int}
     */
    public function batchReportTypeCounts(): array
    {
        $counts = ResellerSettlementBatch::query()
            ->selectRaw('report_type, COUNT(*) as aggregate')
            ->groupBy('report_type')
            ->pluck('aggregate', 'report_type');

        $plus = (int) ($counts[ResellerSettlementBatch::REPORT_TYPE_PLUS] ?? 0);
        $minus = (int) ($counts[ResellerSettlementBatch::REPORT_TYPE_MINUS] ?? 0);
        $combined = (int) ($counts[ResellerSettlementBatch::REPORT_TYPE_COMBINED] ?? 0);
        $other = (int) $counts->sum() - $plus - $minus - $combined;

        return [
            'all' => $plus + $minus + $combined + $other,
            ResellerSettlementBatch::REPORT_TYPE_PLUS => $plus,
            ResellerSettlementBatch::REPORT_TYPE_MINUS => $minus,
        ];
    }

    /**
     * @param  Collection<int, ResellerSettlementInvoice>  $invoices
     * @return list<array{currency: string, amount: float}>
     */
    public function netPayableTotalsByCurrency(Collection $invoices): array
    {
        return $invoices
            ->filter(static fn ($invoice): bool => filled($invoice->currency_code_snapshot))
            ->groupBy(static fn ($invoice): string => (string) $invoice->currency_code_snapshot)
            ->map(static fn (Collection $rows): float => round(
                $rows->sum(static fn ($invoice): float => (float) $invoice->net_payable),
                2
            ))
            ->sortKeys()
            ->map(static fn (float $amount, string $currency): array => [
                'currency' => $currency,
                'amount' => $amount,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, ResellerSettlementDeductionLine>  $lines
     * @return list<array{currency: string, amount: float}>
     */
    public function deductionTotalsByCurrency(Collection $lines): array
    {
        return $lines
            ->filter(static fn ($line): bool => filled($line->currency_code_snapshot))
            ->groupBy(static fn ($line): string => (string) $line->currency_code_snapshot)
            ->map(static fn (Collection $rows): float => round(
                $rows->sum(static fn ($line): float => (float) $line->outstanding_amount_snapshot),
                2
            ))
            ->sortKeys()
            ->map(static fn (float $amount, string $currency): array => [
                'currency' => $currency,
                'amount' => $amount,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{
     *     mode: string,
     *     label: string,
     *     title: string,
     *     invoice_count: int
     * }
     */
    public function settledColumnState(ResellerSettlementBatch $batch): array
    {
        if ((string) ($batch->report_type ?? '') === ResellerSettlementBatch::REPORT_TYPE_MINUS) {
            return [
                'mode' => 'report_only',
                'label' => 'Not settled',
                'title' => 'Minus Report inclusion does not record a payment or reduce outstanding debt.',
                'invoice_count' => 0,
            ];
        }

        $invoices = $batch->relationLoaded('invoices')
            ? ($batch->invoices ?? collect())
            : ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->get();

        $active = $invoices->filter(
            static fn (ResellerSettlementInvoice $invoice): bool => $invoice->voided_at === null
                && $invoice->instruction_status === ResellerSettlementInvoice::INSTRUCTION_STATUS_ACTIVE
        );

        $count = $active->count();
        if ($count === 0) {
            return [
                'mode' => 'empty',
                'label' => '—',
                'title' => 'No active invoices',
                'invoice_count' => 0,
            ];
        }

        // Cleared = nothing left to transfer (recorded payment or full debt offset).
        $cleared = $active->filter(
            static fn (ResellerSettlementInvoice $invoice): bool => (float) $invoice->outstanding_balance <= 0
        )->count();
        $partialCash = $active->where(
            'payment_status',
            ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_PAID,
        )->count();
        $partialMixed = $active->where(
            'payment_status',
            ResellerSettlementInvoice::PAYMENT_STATUS_PARTIAL_AND_OFFSET,
        )->count();
        $partialOffset = $active->where(
            'payment_status',
            ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_OFFSET,
        )->count();
        $paidViaPayment = $active->filter(
            static fn (ResellerSettlementInvoice $invoice): bool => $invoice->payment_status === ResellerSettlementInvoice::PAYMENT_STATUS_PAID
                && (float) $invoice->amount_paid > 0
        )->count();

        if ($cleared === $count) {
            return [
                'mode' => 'settled',
                'label' => 'Settled',
                'title' => 'All active invoices have zero outstanding (cash paid, debt offset, or previous-invoice offset)',
                'invoice_count' => $count,
            ];
        }

        if ($cleared > 0 || $partialCash > 0 || $partialOffset > 0 || $partialMixed > 0 || $paidViaPayment > 0) {
            return [
                'mode' => 'partial',
                'label' => 'Partial',
                'title' => sprintf(
                    '%d of %d invoices cleared; %d partially paid by cash; %d partially settled by internal offset; %d open with both cash and an internal offset',
                    $cleared,
                    $count,
                    $partialCash,
                    $partialOffset,
                    $partialMixed,
                ),
                'invoice_count' => $count,
            ];
        }

        return [
            'mode' => 'unsettled',
            'label' => 'Unsettled',
            'title' => 'No payments recorded yet',
            'invoice_count' => $count,
        ];
    }

    /**
     * Invoices that must be paid for the batch to be considered settled.
     *
     * Excludes voided invoices and non-positive payables. Does not use batch lock
     * or external transfer state.
     *
     * @param  Collection<int, ResellerSettlementInvoice>  $invoices
     * @return Collection<int, ResellerSettlementInvoice>
     */
    public function requiredSettlementInvoices(Collection $invoices): Collection
    {
        return $this->settlementRequiredInvoices($invoices);
    }

    /**
     * Invoices that must be paid for the batch to be considered settled.
     *
     * @param  Collection<int, ResellerSettlementInvoice>  $invoices
     * @return Collection<int, ResellerSettlementInvoice>
     */
    public function settlementRequiredInvoices(Collection $invoices): Collection
    {
        return $invoices
            ->filter(function (ResellerSettlementInvoice $invoice): bool {
                if ($invoice->voided_at !== null) {
                    return false;
                }

                if ($invoice->instruction_status === ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED) {
                    return false;
                }

                return (float) $invoice->net_payable > 0;
            })
            ->values();
    }

    public function batchIsFullySettled(Collection $requiredInvoices): bool
    {
        if ($requiredInvoices->isEmpty()) {
            return false;
        }

        return $requiredInvoices->every(
            fn (ResellerSettlementInvoice $invoice): bool => $this->invoiceIsSettledOnLedger($invoice)
        );
    }

    public function invoiceIsSettledOnLedger(ResellerSettlementInvoice $invoice): bool
    {
        return $invoice->payment_status === ResellerSettlementInvoice::PAYMENT_STATUS_PAID
            && $invoice->effective_payment_id !== null;
    }

    /**
     * Unpaid invoices that the existing payment-recording rules can accept.
     *
     * @param  Collection<int, ResellerSettlementInvoice>  $requiredInvoices
     * @return Collection<int, ResellerSettlementInvoice>
     */
    public function unpaidEligibleSettlementInvoices(
        ResellerSettlementBatch $batch,
        Collection $requiredInvoices,
    ): Collection {
        $marketCurrencyId = $batch->market?->currency_id !== null
            ? (int) $batch->market->currency_id
            : null;

        return $requiredInvoices
            ->filter(function (ResellerSettlementInvoice $invoice) use ($batch, $marketCurrencyId): bool {
                if ($this->invoiceIsSettledOnLedger($invoice)) {
                    return false;
                }

                if ($batch->voided_at !== null
                    || $batch->status !== ResellerSettlementBatch::STATUS_LOCKED) {
                    return false;
                }

                if ($invoice->instruction_status !== ResellerSettlementInvoice::INSTRUCTION_STATUS_ACTIVE) {
                    return false;
                }

                if ($invoice->payment_status !== ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID) {
                    return false;
                }

                if ($invoice->effective_payment_id !== null) {
                    return false;
                }

                if ($marketCurrencyId === null || (int) $invoice->currency_id !== $marketCurrencyId) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    public function loadBatch(ResellerSettlementBatch $batch): ResellerSettlementBatch
    {
        $relations = [
            'market.currency',
            'generatedByUser',
            'lockedByUser',
            'invoices.earningLines',
            'invoices.debtAllocations',
            'invoices.reseller',
            'invoices.currency',
            'reviewItems',
        ];

        if (Schema::hasTable('reseller_settlement_deduction_lines')) {
            $relations[] = 'deductionLines';
        }

        return $batch->fresh($relations) ?? $batch->load($relations);
    }

    public function paginateDeductionLines(ResellerSettlementBatch $batch, int $perPage = 25): LengthAwarePaginator
    {
        if (! Schema::hasTable('reseller_settlement_deduction_lines')) {
            return new ConcreteLengthAwarePaginator([], 0, $perPage);
        }

        return ResellerSettlementDeductionLine::query()
            ->where('batch_id', $batch->id)
            ->orderBy('effective_date_snapshot')
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'deductions_page')
            ->withQueryString();
    }

    public function paginateBatchInvoices(ResellerSettlementBatch $batch, int $perPage = 25): LengthAwarePaginator
    {
        return ResellerSettlementInvoice::query()
            ->where('batch_id', $batch->id)
            ->with(['reseller', 'currency', 'earningLines', 'debtAllocations'])
            ->orderBy('reseller_name_snapshot')
            ->orderBy('currency_code_snapshot')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return array{
     *     batch: ResellerSettlementBatch,
     *     invoice: ResellerSettlementInvoice
     * }
     */
    public function loadBatchInvoiceDetail(
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): array {
        if ((int) $invoice->batch_id !== (int) $batch->id) {
            throw new NotFoundHttpException('Settlement invoice not found for this payment batch.');
        }

        $loadedBatch = $this->loadBatch($batch);
        $loadedInvoice = ResellerSettlementInvoice::query()
            ->whereKey($invoice->id)
            ->with([
                'reseller',
                'resellerCompany',
                'currency',
                'earningLines.order',
                'debtAllocations',
                'offsetsIssued.targetInvoice:id,uuid,invoice_number',
                'offsetsReceived.sourceInvoice:id,uuid,invoice_number',
                'offsetsReceived.sourceBatch:id,uuid,batch_number',
                'payments.confirmedByUser',
                'effectivePayment',
            ])
            ->firstOrFail();

        return [
            'batch' => $loadedBatch,
            'invoice' => $loadedInvoice,
        ];
    }

    public function displayActor(?object $user): string
    {
        if ($user === null) {
            return '—';
        }

        $name = trim((string) ($user->name ?? ''));
        if ($name !== '') {
            return $name;
        }

        $email = trim((string) ($user->email ?? ''));

        return $email !== '' ? $email : ('User #'.($user->id ?? '?'));
    }

    public function paginatePayments(int $perPage = 25): LengthAwarePaginator
    {
        return ResellerPayment::query()
            ->with(['invoice.batch', 'reseller', 'currency', 'confirmedByUser'])
            ->where('entry_type', ResellerPayment::ENTRY_TYPE_PAYMENT)
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function loadPayment(ResellerPayment $payment): ResellerPayment
    {
        return $payment->fresh([
            'invoice.batch.market',
            'invoice.earningLines',
            'reseller',
            'resellerCompany',
            'currency',
            'confirmedByUser',
        ]) ?? $payment->load([
            'invoice.batch.market',
            'invoice.earningLines',
            'reseller',
            'resellerCompany',
            'currency',
            'confirmedByUser',
        ]);
    }
}
