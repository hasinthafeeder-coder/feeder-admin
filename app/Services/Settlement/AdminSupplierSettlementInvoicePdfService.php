<?php

namespace App\Services\Settlement;

use Barryvdh\DomPDF\PDF;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Response;

/**
 * Read-only Dompdf generation for a persisted supplier settlement invoice.
 *
 * Does not create or mutate batches, invoices, invoice lines, payments,
 * payment status, bank exports, or settlement status.
 */
class AdminSupplierSettlementInvoicePdfService
{
    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  array{
     *     batch: SupplierSettlementBatch,
     *     supplierCompany: Company,
     *     invoice: SupplierSettlementInvoice
     * }  $detail
     */
    public function download(array $detail): Response
    {
        /** @var PDF $pdf */
        $pdf = $this->container->make('dompdf.wrapper');

        $pdf->loadView('pages.settlements.suppliers.invoice-pdf', [
            'batch' => $detail['batch'],
            'supplierCompany' => $detail['supplierCompany'],
            'invoice' => $detail['invoice'],
        ])->setPaper('a4', 'portrait');

        return $pdf->download($this->safeFilename($detail['invoice']));
    }

    public function safeFilename(SupplierSettlementInvoice $invoice): string
    {
        $base = (string) ($invoice->invoice_number ?: $invoice->uuid);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?: 'supplier-settlement-invoice';
        $safe = trim((string) $safe, '-._');

        if ($safe === '') {
            $safe = 'supplier-settlement-invoice';
        }

        return $safe.'.pdf';
    }
}
