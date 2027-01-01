<?php

namespace App\Services\Reseller;

use App\Services\Sms\AccountActivationSmsService;
use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\CompanySuspensionReason;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\User;
use Feeder\Core\Services\MarketService;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetSuspensionService;
use Feeder\Core\Services\PortalOwnerRoleService;
use Feeder\Core\Services\Referral\ReferralService;
use Feeder\Core\Services\ResellerMarketAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResellerApprovalService
{
    public function __construct(
        private readonly MarketService $marketService,
        private readonly ResellerMarketAccessService $marketAccessService,
        private readonly PortalOwnerRoleService $portalOwnerRoleService,
        private readonly ReferralService $referralService,
        private readonly ResellerMonthlyOrderTargetSuspensionService $monthlyTargetSuspensions,
        private readonly AccountActivationSmsService $activationSmsService,
    ) {}

    public function approve(
        User $user,
        ?string $homeCountryUuid = null,
        array $allowedMarketUuids = [],
        ?User $approvedBy = null,
        ?CompanyClassification $classification = null,
    ): bool {
        if ($user->status === UserStatus::SUSPENDED) {
            return $this->activate($user);
        }

        if ($user->status !== UserStatus::PENDING) {
            throw ValidationException::withMessages([
                'user' => 'Only pending resellers can be approved with market settings.',
            ]);
        }

        if ($classification === null) {
            throw ValidationException::withMessages([
                'company_classification' => 'Company classification is required.',
            ]);
        }

        $company = $this->resolveResellerCompany($user);
        $homeCountry = $this->marketService->findActiveCountryByUuid((string) $homeCountryUuid);

        if (! $homeCountry) {
            throw ValidationException::withMessages([
                'home_country_id' => 'The selected home country is invalid or inactive.',
            ]);
        }

        $markets = $this->marketService->resolveActiveMarketsByUuids($allowedMarketUuids);

        if ($markets->isEmpty()) {
            throw ValidationException::withMessages([
                'allowed_market_ids' => 'At least one allowed market is required.',
            ]);
        }

        $approved = DB::transaction(function () use ($user, $company, $homeCountry, $markets, $approvedBy, $classification): bool {
            $this->portalOwnerRoleService->assignOwnerRole($user, PortalCode::RESELLER);

            $company->update([
                'home_country_id' => $homeCountry->id,
                'company_classification' => $classification->value,
            ]);

            $this->marketAccessService->syncMarketAccess(
                $company,
                $markets->pluck('id')->map(fn ($id) => (int) $id)->all(),
                $approvedBy
            );

            $user->update(['status' => UserStatus::ACTIVE->value]);
            $company->update([
                'status' => CompanyStatus::ACTIVE->value,
                'approved_at' => $company->approved_at ?? now(),
            ]);
            $this->referralService->ensureEligibleResellerHasReferralCode($user->fresh());

            return true;
        });

        if ($approved) {
            $this->activationSmsService->sendResellerActivation($user->fresh(['company.operationMarket.country']) ?? $user);
        }

        return $approved;
    }

    public function reject(User $user): bool
    {
        return $this->updateStatus(
            $user,
            UserStatus::REJECTED,
            CompanyStatus::REJECTED
        );
    }

    public function suspend(User $user): bool
    {
        return DB::transaction(function () use ($user) {
            $updated = $this->updateStatus(
                $user,
                UserStatus::SUSPENDED,
                CompanyStatus::SUSPENDED
            );

            if ($updated && $user->company) {
                $this->monthlyTargetSuspensions->recordAdminSuspension(
                    $user->company->fresh(),
                    auth()->user() instanceof User ? auth()->user() : null,
                );
            }

            return $updated;
        });
    }

    public function activate(User $user): bool
    {
        $company = $user->company;

        if (
            $company
            && $company->status === CompanyStatus::SUSPENDED
            && $company->suspension_reason === CompanySuspensionReason::MONTHLY_ORDER_TARGET_FINE
        ) {
            $this->monthlyTargetSuspensions->manuallyReactivate(
                $company,
                auth()->user() instanceof User ? auth()->user() : $user,
                'Manual reactivation from reseller profile',
            );

            return true;
        }

        return DB::transaction(function () use ($user) {
            $updated = $this->updateStatus(
                $user,
                UserStatus::ACTIVE,
                CompanyStatus::ACTIVE
            );

            if ($updated && $user->company) {
                $this->monthlyTargetSuspensions->clearSuspensionMetadata($user->company->fresh());
            }

            return $updated;
        });
    }

    public function delete(User $user): bool
    {
        return DB::transaction(function () use ($user) {
            $user->update(['status' => UserStatus::DELETED->value]);

            if ($user->company) {
                $user->company()->delete();
            }

            $user->delete();

            return true;
        });
    }

    protected function updateStatus(User $user, UserStatus $userStatus, CompanyStatus $companyStatus): bool
    {
        return DB::transaction(function () use ($user, $userStatus, $companyStatus) {
            $user->update(['status' => $userStatus->value]);

            if ($user->company) {
                $payload = ['status' => $companyStatus->value];

                if ($companyStatus === CompanyStatus::ACTIVE && $user->company->approved_at === null) {
                    $payload['approved_at'] = now();
                }

                $user->company->update($payload);
            }

            if ($userStatus === UserStatus::ACTIVE) {
                $this->referralService->ensureEligibleResellerHasReferralCode($user->fresh());
            }

            return true;
        });
    }

    protected function resolveResellerCompany(User $user): Company
    {
        $company = $user->company;

        if (! $company) {
            throw ValidationException::withMessages([
                'user' => 'Reseller company record was not found.',
            ]);
        }

        $company->loadMissing('portal');

        if ($company->portal?->code !== PortalCode::RESELLER->value) {
            throw ValidationException::withMessages([
                'user' => 'The selected user is not a reseller company owner.',
            ]);
        }

        return $company;
    }
}
