<?php

namespace App\Services\Settlement;

use Barryvdh\DomPDF\PDF;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Response;

/**
 * Read-only Dompdf generation for a persisted reseller settlement invoice.
 *
 * Does not create or mutate batches, invoices, lines, payments, or statuses.
 */
class AdminResellerSettlementInvoicePdfService
{
    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  array{batch: mixed, invoice: ResellerSettlementInvoice}  $detail
     */
    public function download(array $detail): Response
    {
        /** @var PDF $pdf */
        $pdf = $this->container->make('dompdf.wrapper');

        $pdf->loadView('pages.settlements.resellers.invoice-pdf', [
            'batch' => $detail['batch'],
            'invoice' => $detail['invoice'],
        ])->setPaper('a4', 'portrait');

        return $pdf->download($this->safeFilename($detail['invoice']));
    }

    public function safeFilename(ResellerSettlementInvoice $invoice): string
    {
        $base = (string) ($invoice->invoice_number ?: $invoice->uuid);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?: 'reseller-settlement-invoice';
        $safe = trim((string) $safe, '-._');

        if ($safe === '') {
            $safe = 'reseller-settlement-invoice';
        }

        return $safe.'.pdf';
    }
}
