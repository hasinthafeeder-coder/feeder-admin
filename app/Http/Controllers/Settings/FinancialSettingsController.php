<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Services\Courier\CourierServiceFixedChargeService;
use Feeder\Core\Services\IntroducerBonusService;
use Feeder\Core\Services\MarketDefaultCompanyCommissionService;
use Feeder\Core\Services\MarketService;
use Feeder\Core\Services\Order\AfterHoursDeterminationService;
use Feeder\Core\Services\ResellerServiceChargeService;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetSettingsService;
use Feeder\Core\Services\Settlement\ResellerNonDeliveryFineSettingsService;
use Feeder\Core\Services\Settlement\ResellerSettlementTransferFeeSettingsService;
use Feeder\Core\Services\Settlement\SupplierSettlementTransferFeeSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FinancialSettingsController extends Controller
{
    public function __construct(
        protected ResellerServiceChargeService $serviceChargeService,
        protected IntroducerBonusService $introducerBonusService,
        protected MarketDefaultCompanyCommissionService $marketCommissionService,
        protected MarketService $marketService,
        protected CourierServiceFixedChargeService $courierFixedChargeService,
        protected ResellerNonDeliveryFineSettingsService $nonDeliveryFineSettings,
        protected ResellerSettlementTransferFeeSettingsService $transferFeeSettings,
        protected SupplierSettlementTransferFeeSettingsService $supplierTransferFeeSettings,
        protected AfterHoursDeterminationService $afterHoursDeterminationService,
        protected ResellerMonthlyOrderTargetSettingsService $monthlyOrderTargetSettings,
    ) {}

    public function index(): View
    {
        $markets = $this->marketService->listMarketsForFinancialConfiguration();

        $marketCommissions = $markets->mapWithKeys(function ($market) {
            $value = $this->marketCommissionService->hasDefaultCompanyCommission($market)
                ? $this->marketCommissionService->getDefaultCompanyCommission($market)
                : '';

            return [$market->uuid => $value];
        });

        $marketIntroducerBonuses = $markets->mapWithKeys(function ($market) {
            $value = $this->introducerBonusService->hasIntroducerBonus($market)
                ? $this->introducerBonusService->getIntroducerBonus($market)
                : '';

            return [$market->uuid => $value];
        });

        $marketServiceCharges = $markets->mapWithKeys(function ($market) {
            $value = $this->serviceChargeService->hasDefaultCharge($market)
                ? $this->serviceChargeService->getDefaultCharge($market)
                : '';

            return [$market->uuid => $value];
        });

        $marketNonDeliveryFines = $markets->mapWithKeys(function ($market) {
            $schedule = $this->nonDeliveryFineSettings->getSchedule($market);

            return [$market->uuid => $schedule];
        });

        $marketOperatingHours = $markets->mapWithKeys(function ($market) {
            return [$market->uuid => $this->afterHoursDeterminationService->getOperatingWindow($market)];
        });

        $marketTransferFees = $markets->mapWithKeys(function ($market) {
            $fee = $this->transferFeeSettings->getFee($market);

            return [$market->uuid => $fee];
        });

        $marketSupplierTransferFees = $markets->mapWithKeys(function ($market) {
            $fee = $this->supplierTransferFeeSettings->getFee($market);

            return [$market->uuid => $fee];
        });

        $marketMonthlyOrderTargets = $markets->mapWithKeys(function ($market) {
            return [$market->uuid => $this->monthlyOrderTargetSettings->getConfig($market)];
        });

        $courierServices = $this->courierFixedChargeService->listServicesForConfiguration();

        $courierFixedCharges = $courierServices->mapWithKeys(function (CourierService $service) {
            $value = $this->courierFixedChargeService->getConfiguredCharge($service) ?? '';

            return [$service->uuid => $value];
        });

        return view('pages.settings.financial', [
            'markets' => $markets,
            'marketCommissions' => $marketCommissions,
            'marketIntroducerBonuses' => $marketIntroducerBonuses,
            'marketServiceCharges' => $marketServiceCharges,
            'marketNonDeliveryFines' => $marketNonDeliveryFines,
            'marketOperatingHours' => $marketOperatingHours,
            'marketTransferFees' => $marketTransferFees,
            'marketSupplierTransferFees' => $marketSupplierTransferFees,
            'marketMonthlyOrderTargets' => $marketMonthlyOrderTargets,
            'courierServices' => $courierServices,
            'courierFixedCharges' => $courierFixedCharges,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'market_company_commissions' => ['required', 'array'],
            'market_company_commissions.*' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'market_introducer_bonuses' => ['required', 'array'],
            'market_introducer_bonuses.*' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'market_reseller_service_charges' => ['required', 'array'],
            // Empty removes the market default (new orders resolve to 0.00).
            // Existing order/earning/settlement snapshots are never rewritten.
            'market_reseller_service_charges.*' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_non_delivery_fines' => ['nullable', 'array'],
            'market_non_delivery_fines.*.base' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_non_delivery_fines.*.after_hours' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_non_delivery_fines.*.processing_override' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_non_delivery_fines.*.combined' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_operating_hours' => ['nullable', 'array'],
            'market_operating_hours.*.start' => ['nullable', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'market_operating_hours.*.end' => ['nullable', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'market_reseller_settlement_transfer_fees' => ['nullable', 'array'],
            'market_reseller_settlement_transfer_fees.*' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_supplier_settlement_transfer_fees' => ['nullable', 'array'],
            'market_supplier_settlement_transfer_fees.*' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_monthly_order_targets' => ['nullable', 'array'],
            'market_monthly_order_targets.*.target' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'market_monthly_order_targets.*.fine' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'market_monthly_order_targets.*.enforcement_enabled' => ['nullable', 'in:0,1'],
            'courier_service_fixed_charges' => ['nullable', 'array'],
            'courier_service_fixed_charges.*' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ]);

        $markets = $this->marketService->listMarketsForFinancialConfiguration()->keyBy('uuid');

        foreach ((array) $request->input('market_company_commissions', []) as $marketUuid => $amount) {
            $market = $markets->get($marketUuid);

            if ($market === null) {
                continue;
            }

            $this->marketCommissionService->setDefaultCompanyCommission($market, $amount);
        }

        foreach ((array) $request->input('market_introducer_bonuses', []) as $marketUuid => $amount) {
            $market = $markets->get($marketUuid);

            if ($market === null) {
                continue;
            }

            $this->introducerBonusService->setIntroducerBonus($market, $amount);
        }

        foreach ((array) $request->input('market_reseller_service_charges', []) as $marketUuid => $amount) {
            $market = $markets->get($marketUuid);

            if ($market === null) {
                continue;
            }

            $this->serviceChargeService->setDefaultCharge($market, $amount);
        }

        foreach ((array) $request->input('market_non_delivery_fines', []) as $marketUuid => $amounts) {
            $market = $markets->get($marketUuid);

            if ($market === null || ! is_array($amounts)) {
                continue;
            }

            $base = $amounts['base'] ?? null;
            $afterHours = $amounts['after_hours'] ?? null;
            $processing = $amounts['processing_override'] ?? null;
            $combined = $amounts['combined'] ?? null;

            // Partial/empty schedules leave the market unconfigured (configuration gap).
            // Do not invent defaults or FX-convert from another market.
            $filled = [$base, $afterHours, $processing, $combined];
            $allEmpty = collect($filled)->every(fn ($v) => $v === null || $v === '');
            $allFilled = collect($filled)->every(fn ($v) => $v !== null && $v !== '');

            if ($allEmpty || ! $allFilled) {
                continue;
            }

            $this->nonDeliveryFineSettings->setSchedule($market, [
                'base' => $base,
                'after_hours' => $afterHours,
                'processing_override' => $processing,
                'combined' => $combined,
            ]);
        }

        foreach ((array) $request->input('market_operating_hours', []) as $marketUuid => $hours) {
            $market = $markets->get($marketUuid);

            if ($market === null || ! is_array($hours)) {
                continue;
            }

            $start = $hours['start'] ?? null;
            $end = $hours['end'] ?? null;
            $allEmpty = ($start === null || $start === '') && ($end === null || $end === '');
            $allFilled = ($start !== null && $start !== '') && ($end !== null && $end !== '');

            // Partial rows are ignored. Existing confirmed orders keep their snapshots.
            if ($allEmpty || ! $allFilled) {
                continue;
            }

            $this->afterHoursDeterminationService->setOperatingWindow(
                $market,
                (string) $start,
                (string) $end,
            );
        }

        foreach ((array) $request->input('market_reseller_settlement_transfer_fees', []) as $marketUuid => $amount) {
            $market = $markets->get($marketUuid);

            if ($market === null) {
                continue;
            }

            // Empty means leave unconfigured. Do not invent an LKR fee or FX-convert.
            if ($amount === null || $amount === '') {
                continue;
            }

            $this->transferFeeSettings->setFee($market, $amount);
        }

        foreach ((array) $request->input('market_supplier_settlement_transfer_fees', []) as $marketUuid => $amount) {
            $market = $markets->get($marketUuid);

            if ($market === null) {
                continue;
            }

            // Empty means leave unconfigured. Do not invent an LKR fee or FX-convert.
            if ($amount === null || $amount === '') {
                continue;
            }

            $this->supplierTransferFeeSettings->setFee($market, $amount);
        }

        foreach ((array) $request->input('market_monthly_order_targets', []) as $marketUuid => $values) {
            $market = $markets->get($marketUuid);

            if ($market === null || ! is_array($values)) {
                continue;
            }

            $target = $values['target'] ?? null;
            $fine = $values['fine'] ?? null;
            $enforcement = $values['enforcement_enabled'] ?? null;
            $allEmpty = ($target === null || $target === '')
                && ($fine === null || $fine === '')
                && ($enforcement === null || $enforcement === '');
            $allFilled = ($target !== null && $target !== '')
                && ($fine !== null && $fine !== '')
                && ($enforcement !== null && $enforcement !== '');

            // Partial rows are ignored. Existing obligations keep their snapshots.
            if ($allEmpty || ! $allFilled) {
                continue;
            }

            $this->monthlyOrderTargetSettings->setConfig($market, [
                'target' => $target,
                'fine' => $fine,
                'enforcement_enabled' => $enforcement,
            ]);
        }

        $courierServices = $this->courierFixedChargeService
            ->listServicesForConfiguration()
            ->keyBy('uuid');

        foreach ((array) $request->input('courier_service_fixed_charges', []) as $serviceUuid => $amount) {
            $service = $courierServices->get($serviceUuid);

            if ($service === null) {
                continue;
            }

            // Empty means leave unconfigured (null). Do not invent a default.
            if ($amount === null || $amount === '') {
                continue;
            }

            $this->courierFixedChargeService->setFixedCharge($service, $amount);
        }

        return redirect()->route('settings.financial')->with('success', 'Financial settings updated successfully.');
    }
}
