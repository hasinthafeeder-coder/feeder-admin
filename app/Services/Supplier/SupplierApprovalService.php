<?php

namespace App\Services\Supplier;

use App\Services\Sms\AccountActivationSmsService;
use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\SupplierType;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\User;
use Feeder\Core\Services\PortalOwnerRoleService;
use Illuminate\Support\Facades\DB;

class SupplierApprovalService
{
    public function __construct(
        private readonly PortalOwnerRoleService $portalOwnerRoleService,
        private readonly AccountActivationSmsService $activationSmsService,
    ) {}

    public function approve(
        User $user,
        ?SupplierType $supplierType = null,
        ?CompanyClassification $classification = null,
    ): bool {
        $wasPendingApproval = $user->status === UserStatus::PENDING;

        $approved = DB::transaction(function () use ($user, $supplierType, $classification): bool {
            $this->portalOwnerRoleService->assignOwnerRole($user, PortalCode::SUPPLIER);

            $this->applyStatus($user, UserStatus::ACTIVE, CompanyStatus::ACTIVE);

            if ($user->company) {
                $companyUpdates = [];

                if ($supplierType !== null) {
                    $companyUpdates['supplier_type'] = $supplierType->value;
                }

                if ($classification !== null) {
                    $companyUpdates['company_classification'] = $classification->value;
                }

                if ($companyUpdates !== []) {
                    $user->company->update($companyUpdates);
                }
            }

            return true;
        });

        if ($approved && $wasPendingApproval) {
            $this->activationSmsService->sendSupplierActivation($user->fresh(['company.operationMarket.country']) ?? $user);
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
        return $this->updateStatus(
            $user,
            UserStatus::SUSPENDED,
            CompanyStatus::SUSPENDED
        );
    }

    public function activate(User $user): bool
    {
        return $this->updateStatus(
            $user,
            UserStatus::ACTIVE,
            CompanyStatus::ACTIVE
        );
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
        return DB::transaction(function () use ($user, $userStatus, $companyStatus): bool {
            $this->applyStatus($user, $userStatus, $companyStatus);

            return true;
        });
    }

    protected function applyStatus(User $user, UserStatus $userStatus, CompanyStatus $companyStatus): void
    {
        $user->update(['status' => $userStatus->value]);

        if ($user->company) {
            $user->company->update(['status' => $companyStatus->value]);
        }
    }
}
