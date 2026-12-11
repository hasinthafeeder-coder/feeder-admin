@extends('layout_main.app')



@php

    use Feeder\Core\Support\CurrencyDisplay;

@endphp



@section('content')

    <div class="main-content-container overflow-hidden">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">

            <h3 class="mb-0">Financial Settings</h3>

        </div>



        <div class="card bg-white border border-white rounded-10 p-20 mb-4">

            <form action="{{ route('settings.financial.update') }}" method="POST">

                @csrf



                <p class="text-muted fs-14 mb-4">

                    Configure independent market defaults for company commission, introducer bonus, reseller service charge,

                    and courier service fixed charges used by reseller settlements.

                    Amounts are stored in each market's native currency. Changing a market default does not update existing product variants, reseller overrides, or order-time financial snapshots.

                </p>



                <h5 class="mb-3">1. Market Default Company Commission</h5>

                <p class="text-muted fs-14">

                    Applied to newly created product variants when no explicit commission is supplied.

                </p>



                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Country</th>

                                <th>Currency</th>

                                <th>Status</th>

                                <th style="min-width: 220px;">Company Commission</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $currencyIso = CurrencyDisplay::inputLabel($market->currency);

                                    $commissionValue = old(

                                        'market_company_commissions.' . $market->uuid,

                                        $marketCommissions[$market->uuid] ?? ''

                                    );

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td>{{ $market->country?->name ?? '—' }}</td>

                                    <td>{{ CurrencyDisplay::formatCurrencyDescriptor($market->currency) }}</td>

                                    <td>

                                        @if ($market->is_active)

                                            <span class="badge bg-success-subtle text-success">Active</span>

                                        @else

                                            <span class="badge bg-secondary-subtle text-secondary">Inactive</span>

                                        @endif

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_company_commissions[{{ $market->uuid }}]"

                                                value="{{ $commissionValue }}"

                                                required

                                            >

                                        </div>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>



                <hr class="my-4">



                <h5 class="mb-3">2. Market Default Introducer Bonus</h5>

                <p class="text-muted fs-14">

                    Paid to introducers for eligible sales in each market. Independent from company commission and service charge.

                </p>



                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Country</th>

                                <th>Currency</th>

                                <th>Status</th>

                                <th style="min-width: 220px;">Introducer Bonus</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $currencyIso = CurrencyDisplay::inputLabel($market->currency);

                                    $introducerBonusValue = old(

                                        'market_introducer_bonuses.' . $market->uuid,

                                        $marketIntroducerBonuses[$market->uuid] ?? ''

                                    );

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td>{{ $market->country?->name ?? '—' }}</td>

                                    <td>{{ CurrencyDisplay::formatCurrencyDescriptor($market->currency) }}</td>

                                    <td>

                                        @if ($market->is_active)

                                            <span class="badge bg-success-subtle text-success">Active</span>

                                        @else

                                            <span class="badge bg-secondary-subtle text-secondary">Inactive</span>

                                        @endif

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_introducer_bonuses[{{ $market->uuid }}]"

                                                value="{{ $introducerBonusValue }}"

                                                required

                                            >

                                        </div>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>



                <hr class="my-4">



                <h5 class="mb-3">3. Market Default Reseller Service Charge</h5>

                <p class="text-muted fs-14">

                    Default service charge for resellers without a market-specific override.

                    Sri Lanka defaults to LKR 75.00 per eligible delivered order. Leave a market blank or set

                    0.00 to remove the charge for that market only — amounts stay native to each market currency

                    and never convert across LKR/MYR. Existing order and settlement snapshots are not rewritten.

                </p>



                <div class="table-responsive">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Country</th>

                                <th>Currency</th>

                                <th>Status</th>

                                <th style="min-width: 220px;">Service Charge</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $currencyIso = CurrencyDisplay::inputLabel($market->currency);

                                    $serviceChargeValue = old(

                                        'market_reseller_service_charges.' . $market->uuid,

                                        $marketServiceCharges[$market->uuid] ?? ''

                                    );

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td>{{ $market->country?->name ?? '—' }}</td>

                                    <td>{{ CurrencyDisplay::formatCurrencyDescriptor($market->currency) }}</td>

                                    <td>

                                        @if ($market->is_active)

                                            <span class="badge bg-success-subtle text-success">Active</span>

                                        @else

                                            <span class="badge bg-secondary-subtle text-secondary">Inactive</span>

                                        @endif

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_reseller_service_charges[{{ $market->uuid }}]"

                                                value="{{ $serviceChargeValue }}"

                                                placeholder="0.00"

                                            >

                                        </div>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>



                <hr class="my-4">

                <h5 class="mb-3">4. Market Operating Hours</h5>

                <p class="text-muted fs-14">

                    Inclusive local-time window used when a reseller or CCA confirms an order.

                    Each market uses its own timezone. Defaults are 07:00–21:00. Changing these values affects

                    new confirmations only — previously confirmed orders keep their persisted <code>after_hours</code> snapshot.

                </p>

                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Timezone</th>

                                <th>Status</th>

                                <th style="min-width: 140px;">Start (HH:MM)</th>

                                <th style="min-width: 140px;">End (HH:MM)</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $operatingHours = $marketOperatingHours[$market->uuid] ?? [
                                        'start' => '07:00',
                                        'end' => '21:00',
                                        'timezone' => '—',
                                        'configured' => false,
                                    ];

                                    $operatingStart = old('market_operating_hours.'.$market->uuid.'.start', $operatingHours['start'] ?? '07:00');
                                    $operatingEnd = old('market_operating_hours.'.$market->uuid.'.end', $operatingHours['end'] ?? '21:00');

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td><code>{{ $operatingHours['timezone'] ?? '—' }}</code></td>

                                    <td>

                                        @if (! empty($operatingHours['configured']))

                                            <span class="badge bg-success-subtle text-success">Configured</span>

                                        @else

                                            <span class="badge bg-secondary-subtle text-secondary">Using defaults</span>

                                        @endif

                                    </td>

                                    <td>

                                        <input

                                            type="text"

                                            class="form-control"

                                            name="market_operating_hours[{{ $market->uuid }}][start]"

                                            value="{{ $operatingStart }}"

                                            placeholder="07:00"

                                            pattern="^([01]\d|2[0-3]):([0-5]\d)$"

                                            maxlength="5"

                                        >

                                    </td>

                                    <td>

                                        <input

                                            type="text"

                                            class="form-control"

                                            name="market_operating_hours[{{ $market->uuid }}][end]"

                                            value="{{ $operatingEnd }}"

                                            placeholder="21:00"

                                            pattern="^([01]\d|2[0-3]):([0-5]\d)$"

                                            maxlength="5"

                                        >

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>

                <hr class="my-4">

                <h5 class="mb-3">5. Reseller Non-Delivery Fines</h5>

                <p class="text-muted fs-14">

                    Total fines charged to the reseller Minus Report when an order is non-delivered (RETURNED).

                    Amounts are totals, not additive. Ordinary returns receive only the base fine.

                    Out-of-office-hours uses the order <code>after_hours</code> flag; processing-order override uses

                    <code>duplicate_warning_overridden</code>. Per-reseller overrides on Reseller Profile affect the base

                    fine only. Leave a market blank to keep it unconfigured — fines will not be invented or currency-converted.

                </p>



                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Currency</th>

                                <th>Status</th>

                                <th style="min-width: 140px;">Base</th>

                                <th style="min-width: 140px;">After Hours</th>

                                <th style="min-width: 140px;">Processing Override</th>

                                <th style="min-width: 140px;">Combined</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $currencyIso = CurrencyDisplay::inputLabel($market->currency);

                                    $fineSchedule = $marketNonDeliveryFines[$market->uuid] ?? [
                                        'base' => '',
                                        'after_hours' => '',
                                        'processing_override' => '',
                                        'combined' => '',
                                        'configured' => false,
                                    ];

                                    $baseFine = old('market_non_delivery_fines.'.$market->uuid.'.base', $fineSchedule['base'] ?? '');
                                    $afterHoursFine = old('market_non_delivery_fines.'.$market->uuid.'.after_hours', $fineSchedule['after_hours'] ?? '');
                                    $processingFine = old('market_non_delivery_fines.'.$market->uuid.'.processing_override', $fineSchedule['processing_override'] ?? '');
                                    $combinedFine = old('market_non_delivery_fines.'.$market->uuid.'.combined', $fineSchedule['combined'] ?? '');

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td>{{ CurrencyDisplay::formatCurrencyDescriptor($market->currency) }}</td>

                                    <td>

                                        @if (! empty($fineSchedule['configured']))

                                            <span class="badge bg-success-subtle text-success">Configured</span>

                                        @else

                                            <span class="badge bg-warning-subtle text-warning">Not configured</span>

                                        @endif

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_non_delivery_fines[{{ $market->uuid }}][base]"

                                                value="{{ $baseFine }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_non_delivery_fines[{{ $market->uuid }}][after_hours]"

                                                value="{{ $afterHoursFine }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_non_delivery_fines[{{ $market->uuid }}][processing_override]"

                                                value="{{ $processingFine }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_non_delivery_fines[{{ $market->uuid }}][combined]"

                                                value="{{ $combinedFine }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>



                <hr class="my-4">



                <h5 class="mb-3">6. Reseller Settlement Transfer Fee</h5>

                <p class="text-muted fs-14">

                    Bank-transfer fee deducted once per payee reseller per settlement batch (not per order).

                    Amounts are native to each market currency. LKR defaults to 30.00. Leave other markets blank

                    until an explicit fee is configured — MYR invoices never receive a silent LKR fee or FX conversion.

                    Changing a fee does not rewrite issued settlement invoices; the applied amount is snapshotted

                    on each invoice at generation time.

                </p>



                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Currency</th>

                                <th>Status</th>

                                <th style="min-width: 220px;">Transfer Fee (per payee / batch)</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $currencyIso = CurrencyDisplay::inputLabel($market->currency);

                                    $transferFee = $marketTransferFees[$market->uuid] ?? [
                                        'amount' => '',
                                        'configured' => false,
                                        'currency_code' => null,
                                    ];

                                    $transferFeeValue = old(
                                        'market_reseller_settlement_transfer_fees.'.$market->uuid,
                                        $transferFee['amount'] ?? ''
                                    );

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td>{{ CurrencyDisplay::formatCurrencyDescriptor($market->currency) }}</td>

                                    <td>

                                        @if (! empty($transferFee['configured']))

                                            <span class="badge bg-success-subtle text-success">Configured</span>

                                        @else

                                            <span class="badge bg-warning-subtle text-warning">Not configured</span>

                                        @endif

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_reseller_settlement_transfer_fees[{{ $market->uuid }}]"

                                                value="{{ $transferFeeValue }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>



                <hr class="my-4">



                <h5 class="mb-3">7. Supplier Settlement Transfer Fee</h5>

                <p class="text-muted fs-14">

                    Bank-transfer fee deducted once per payee supplier per settlement batch (not per order line).

                    Amounts are native to each market currency. LKR defaults to 30.00. Leave other markets blank

                    until an explicit fee is configured — MYR invoices never receive a silent LKR fee or FX conversion.

                    Gross supplier payable stays on the invoice; the fee is snapshotted at generation and reduces net

                    cash transferred. Changing a fee does not rewrite issued settlement invoices.

                </p>



                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Currency</th>

                                <th>Status</th>

                                <th style="min-width: 220px;">Transfer Fee (per payee / batch)</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $currencyIso = CurrencyDisplay::inputLabel($market->currency);

                                    $supplierTransferFee = $marketSupplierTransferFees[$market->uuid] ?? [
                                        'amount' => '',
                                        'configured' => false,
                                        'currency_code' => null,
                                    ];

                                    $supplierTransferFeeValue = old(
                                        'market_supplier_settlement_transfer_fees.'.$market->uuid,
                                        $supplierTransferFee['amount'] ?? ''
                                    );

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td>{{ CurrencyDisplay::formatCurrencyDescriptor($market->currency) }}</td>

                                    <td>

                                        @if (! empty($supplierTransferFee['configured']))

                                            <span class="badge bg-success-subtle text-success">Configured</span>

                                        @else

                                            <span class="badge bg-warning-subtle text-warning">Not configured</span>

                                        @endif

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_supplier_settlement_transfer_fees[{{ $market->uuid }}]"

                                                value="{{ $supplierTransferFeeValue }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>



                <hr class="my-4">



                <h5 class="mb-3">8. Reseller Monthly Order Target &amp; Fine</h5>

                <p class="text-muted fs-14">

                    Monthly eligible-order target and fine for courier-confirmed Delivered orders.

                    Amounts are native to each market currency. LKR defaults to 1,000 orders / 10,000.00 fine with

                    enforcement enabled. Leave other markets blank until configured. Changing these values does not

                    rewrite existing monthly obligations — target and fine are snapshotted when an obligation is created.

                    Resellers receive a three-complete-month grace period from company registration before enforcement.

                </p>



                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Market</th>

                                <th>Currency</th>

                                <th style="min-width: 160px;">Monthly Target</th>

                                <th style="min-width: 180px;">Fine Amount</th>

                                <th style="min-width: 140px;">Enforcement</th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($markets as $market)

                                @php

                                    $currencyIso = CurrencyDisplay::inputLabel($market->currency);

                                    $monthlyConfig = $marketMonthlyOrderTargets[$market->uuid] ?? [];

                                    $targetValue = old(

                                        'market_monthly_order_targets.' . $market->uuid . '.target',

                                        $monthlyConfig['target'] ?? ''

                                    );

                                    $fineValue = old(

                                        'market_monthly_order_targets.' . $market->uuid . '.fine',

                                        $monthlyConfig['fine'] ?? ''

                                    );

                                    $enforcementValue = old(

                                        'market_monthly_order_targets.' . $market->uuid . '.enforcement_enabled',

                                        isset($monthlyConfig['enforcement_enabled'])

                                            ? ((bool) $monthlyConfig['enforcement_enabled'] ? '1' : '0')

                                            : ''

                                    );

                                @endphp

                                <tr>

                                    <td>

                                        <div class="fw-medium">{{ $market->name }}</div>

                                        <small class="text-muted text-uppercase">{{ $market->code }}</small>

                                    </td>

                                    <td>{{ CurrencyDisplay::formatCurrencyDescriptor($market->currency) }}</td>

                                    <td>

                                        <input

                                            type="number"

                                            min="0"

                                            step="1"

                                            class="form-control"

                                            name="market_monthly_order_targets[{{ $market->uuid }}][target]"

                                            value="{{ $targetValue }}"

                                            placeholder="Not configured"

                                            @cannot('settings.financial.update') readonly @endcannot

                                        >

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">{{ $currencyIso }}</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="market_monthly_order_targets[{{ $market->uuid }}][fine]"

                                                value="{{ $fineValue }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                    <td>

                                        <select

                                            class="form-select"

                                            name="market_monthly_order_targets[{{ $market->uuid }}][enforcement_enabled]"

                                            @cannot('settings.financial.update') disabled @endcannot

                                        >

                                            <option value="" @selected($enforcementValue === '' || $enforcementValue === null)>Not configured</option>

                                            <option value="1" @selected((string) $enforcementValue === '1')>Enabled</option>

                                            <option value="0" @selected((string) $enforcementValue === '0')>Disabled</option>

                                        </select>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>



                <hr class="my-4">



                <h5 class="mb-3">9. Courier Service Fixed Charges (Reseller Settlement)</h5>

                <p class="text-muted fs-14">

                    One fixed charge per courier service for reseller settlement calculations (Sri Lanka market).

                    This is not the weight-based customer shipping fee and must not be confused with delivery charges

                    in courier remittance Excel files. Leave blank to keep a service unconfigured. Changing a charge

                    does not rewrite existing order snapshots.

                </p>

                <div class="table-responsive mb-4">

                    <table class="table align-middle">

                        <thead>

                            <tr>

                                <th>Courier</th>

                                <th>Service</th>

                                <th>Code</th>

                                <th>Status</th>

                                <th style="min-width: 220px;">Fixed Charge (LKR)</th>

                            </tr>

                        </thead>

                        <tbody>

                            @forelse ($courierServices as $service)

                                @php

                                    $chargeValue = old(

                                        'courier_service_fixed_charges.' . $service->uuid,

                                        $courierFixedCharges[$service->uuid] ?? ''

                                    );

                                @endphp

                                <tr>

                                    <td>{{ $service->courier?->name ?? '—' }}</td>

                                    <td class="fw-medium">{{ $service->name }}</td>

                                    <td><small class="text-muted text-uppercase">{{ $service->code }}</small></td>

                                    <td>

                                        @if ($service->is_active)

                                            <span class="badge bg-success-subtle text-success">Active</span>

                                        @else

                                            <span class="badge bg-secondary-subtle text-secondary">Inactive</span>

                                        @endif

                                    </td>

                                    <td>

                                        <div class="input-group">

                                            <span class="input-group-text">LKR</span>

                                            <input

                                                type="number"

                                                min="0"

                                                step="0.01"

                                                class="form-control"

                                                name="courier_service_fixed_charges[{{ $service->uuid }}]"

                                                value="{{ $chargeValue }}"

                                                placeholder="Not configured"

                                                @cannot('settings.financial.update') readonly @endcannot

                                            >

                                        </div>

                                    </td>

                                </tr>

                            @empty

                                <tr>

                                    <td colspan="5" class="text-muted">No courier services are registered yet.</td>

                                </tr>

                            @endforelse

                        </tbody>

                    </table>

                </div>



                <div class="mt-4 d-flex justify-content-end">

                    @can('settings.financial.update')

                        <button type="submit" class="btn btn-primary text-white">Save</button>

                    @endcan

                </div>

            </form>

        </div>

    </div>

@endsection


