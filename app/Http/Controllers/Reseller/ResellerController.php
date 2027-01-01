<?php

namespace App\Http\Controllers\Reseller;

use App\Http\Controllers\Controller;
use App\Services\Reseller\ResellerService;
use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Bank\SriLankaBankBranchCatalog;
use Feeder\Core\Services\MarketService;
use Feeder\Core\Services\Referral\ReferralService;
use Feeder\Core\Services\ResellerServiceChargeService;
use Feeder\Core\Services\ResellerSupplierAssignmentService;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetReceiptService;
use Feeder\Core\Services\Settlement\ResellerNonDeliveryFineSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ResellerController extends Controller
{
    public function __construct(
        protected ResellerService $resellerService,
        protected ReferralService $referralService,
        protected ResellerSupplierAssignmentService $assignmentService,
        protected MarketService $marketService,
        protected ResellerServiceChargeService $serviceChargeService,
        protected ResellerNonDeliveryFineSettingsService $nonDeliveryFineSettings,
        protected ResellerMonthlyOrderTargetReceiptService $monthlyOrderTargetReceipts,
        protected SriLankaBankBranchCatalog $sriLankaBankBranchCatalog,
    ) {}

    public function index(): View
    {
        $resellers = $this->resellerService->getList();

        return view('pages.reseller.list', [
            'pending' => $resellers['PENDING'],
            'active' => $resellers['ACTIVE'],
            'rejected' => $resellers['REJECTED'],
            'suspended' => $resellers['SUSPENDED'],
            'activeCountries' => $this->marketService->listActiveCountries(),
            'activeMarkets' => $this->marketService->listActiveMarkets(),
        ]);
    }

    public function show(User $user): View
    {
        $this->referralService->ensureEligibleResellerHasReferralCode($user);
        $reseller = $this->resellerService->getProfile($user);

        $monthlyTargetObligations = $reseller->company
            ? $this->monthlyOrderTargetReceipts->obligationsForCompany($reseller->company)
            : [];

        $assignmentClassification = CompanyClassification::tryFrom(
            (string) request('company_classification', '')
        );

        $sriLankaBanks = [];
        $bankCatalogError = null;

        try {
            $sriLankaBanks = $this->sriLankaBankBranchCatalog->listBanks();
        } catch (\RuntimeException) {
            $bankCatalogError = 'Unable to load banks.';
        }

        return view('pages.reseller.profile', [
            'reseller' => $reseller,
            'sriLankaBanks' => $sriLankaBanks,
            'bankCatalogError' => $bankCatalogError,
            'assignedSuppliers' => $this->assignmentService->listAssignedSuppliers($reseller),
            'assignableSuppliers' => $assignmentClassification !== null
                ? $this->assignmentService->listAssignableSuppliers($reseller, $assignmentClassification)
                : collect(),
            'assignmentClassification' => $assignmentClassification,
            'activeCountries' => $this->marketService->listActiveCountries(),
            'activeMarkets' => $this->marketService->listActiveMarkets(),
            'resellerServiceCharges' => $this->serviceChargeService->buildResellerProfileContext($reseller),
            'resellerBaseNonDeliveryFines' => $this->nonDeliveryFineSettings->buildResellerProfileContext($reseller),
            'monthlyTargetObligations' => $monthlyTargetObligations,
        ]);
    }

    public function activateReferralLink(User $user): RedirectResponse
    {
        $this->referralService->toggleActivation($user, true, auth()->user());

        return redirect()->route('resellers.show', $user)->with('success', 'Referral link activated.');
    }

    public function deactivateReferralLink(User $user): RedirectResponse
    {
        $this->referralService->toggleActivation($user, false, auth()->user());

        return redirect()->route('resellers.show', $user)->with('success', 'Referral link deactivated.');
    }
}
