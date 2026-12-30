@php
    $supplierName = $invoice->supplier_company_name_snapshot
        ?: ($supplierCompany->name ?? ($invoice->supplierCompany?->name ?? '—'));
    $currency = $invoice->currency_code_snapshot ?: '—';
    $orderDateForLine = static function ($line): string {
        $order = $line->relationLoaded('order') ? $line->order : null;
        if ($order === null) {
            return '—';
        }

        $date = $order->confirmed_at ?? $order->created_at;

        return $date ? $date->format('Y-m-d') : '—';
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ \Feeder\Core\Support\Branding\DocumentTitle::make('Invoice '.$invoice->invoice_number, \Feeder\Core\Support\Branding\PortalBrand::ADMIN) }}</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #111;
            margin: 24px;
            font-size: 12px;
        }
        h1 {
            font-size: 18px;
            margin: 0 0 4px;
        }
        .meta {
            color: #444;
            margin-bottom: 18px;
            line-height: 1.5;
        }
        .totals {
            margin-top: 16px;
            font-size: 13px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
        }
        th, td {
            border: 1px solid #ccc;
            padding: 6px 8px;
            text-align: left;
            vertical-align: top;
        }
        th {
            background: #f3f3f3;
            font-size: 11px;
        }
        .note {
            margin-top: 16px;
            font-size: 11px;
            color: #555;
        }
        .numeric {
            text-align: right;
            white-space: nowrap;
        }
    </style>
</head>
<body id="adminSupplierSettlementInvoicePdfPage">
    <h1>Supplier Settlement Invoice {{ $invoice->invoice_number }}</h1>
    <div class="meta">
        Supplier: {{ $supplierName }}<br>
        Batch: {{ $batch->batch_number }}
        · Business date: {{ optional($batch->settlement_date)->format('Y-m-d') ?? '—' }}
        · Market: {{ $batch->market_code_snapshot ?: ($batch->market?->code ?? '—') }}<br>
        Currency: {{ $currency }}
        · Payment status: {{ $invoice->payment_status ?: '—' }}
        · Instruction status: {{ $invoice->instruction_status ?: '—' }}
    </div>

    <table>
        <thead>
            <tr>
                <th>Order</th>
                <th>Order Date</th>
                <th>Product / Variant</th>
                <th class="numeric">Qty</th>
                <th class="numeric">Unit Cost</th>
                <th class="numeric">Line Payable</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($invoice->payableLines as $line)
                <tr>
                    <td>{{ $line->order_number_snapshot ?: '—' }}</td>
                    <td>{{ $orderDateForLine($line) }}</td>
                    <td>{{ $line->product_name_snapshot }} / {{ $line->variant_name_snapshot }}</td>
                    <td class="numeric">{{ number_format((int) $line->quantity) }}</td>
                    <td class="numeric">{{ number_format((float) $line->unit_cost, 2) }}</td>
                    <td class="numeric">{{ number_format((float) $line->line_payable, 2) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="6">No payable lines on this invoice.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="totals">
        Gross payable (sum of lines):
        <strong>{{ $currency }} {{ number_format((float) $invoice->payable_total, 2) }}</strong><br>
        Transfer fee:
        <strong>{{ $currency }} {{ number_format((float) ($invoice->transfer_fee_amount ?? 0), 2) }}</strong>
        @if (($invoice->transfer_fee_status ?? '') === \Feeder\Core\Models\SupplierSettlementInvoice::TRANSFER_FEE_STATUS_NOT_CONFIGURED)
            <span>(transfer_fee_not_configured)</span>
        @endif
        <br>
        Net payable (cash transferred):
        <strong>{{ $currency }} {{ number_format((float) ($invoice->net_payable ?? $invoice->payable_total), 2) }}</strong>
    </div>

    <p class="note">
        PDF download only. Generating this file does not create payments, lock the batch, prepare a bank export,
        or mutate settlement data. Gross payable is the sum of lines; the bank transfer fee is snapshotted at generation;
        payment and bank export use net payable. Returned references are never included as payable lines.
    </p>
</body>
</html>
