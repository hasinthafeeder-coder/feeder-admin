<?php

namespace App\Services\Reseller;

use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ResellerService
{
    public function getList(): array
    {
        $statuses = [
            UserStatus::PENDING,
            UserStatus::ACTIVE,
            UserStatus::REJECTED,
            UserStatus::SUSPENDED,
        ];

        $result = [];

        foreach ($statuses as $status) {
            $result[$status->value] = $this->getListByStatus($status);
        }

        return $result;
    }

    /**
     * Reseller company owners with one of the given account statuses, as listed in Manage Resellers.
     *
     * @return Builder<User>
     */
    public function accounts(UserStatus ...$statuses): Builder
    {
        return User::query()
            ->where('users.user_type', UserType::OWNER->value)
            ->whereHas('company.portal', function ($query) {
                $query->where('code', PortalCode::RESELLER->value);
            })
            ->whereIn('users.status', array_column($statuses, 'value'));
    }

    private function getListByStatus(UserStatus $status): LengthAwarePaginator
    {
        $classification = CompanyClassification::tryFrom((string) request('company_classification', ''));

        return $this->accounts($status)
            ->with([
                'profile',
                'company.allowedMarkets.country',
            ])
            ->when(request('search'), function ($query) {
                $search = request('search');

                $query->where(function ($q) use ($search) {

                    $q->where('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")

                        ->orWhereHas('profile', function ($profile) use ($search) {
                            $profile->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('nic', 'like', "%{$search}%");
                        })

                        ->orWhereHas('company', function ($company) use ($search) {
                            $company->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->when($classification !== null, function ($query) use ($classification) {
                $query->whereHas('company', function ($company) use ($classification) {
                    $company->where('company_classification', $classification->value);
                });
            })
            ->latest()
            ->paginate(15)
            ->withQueryString();
    }

    public function getProfile(User $user): User
    {
        return $user->load([
            'profile',
            'company.address',
            'company.bankAccounts',
            'company.homeCountry',
            'company.allowedMarkets',
            'company.operationMarket.country',
            'referralCode' => function ($query): void {
                $query->withTrashed();
            },
            'referralCode.activatedByUser.profile',
            'referralCode.lastChangedByUser.profile',
            'parentReseller.parent.profile',
            'parentReseller.parent.company',
            'introducerBonusTargetExceptionUpdatedBy',
        ]);
    }

    public function updateCompanyClassification(User $user, CompanyClassification $classification): void
    {
        $user->loadMissing('company.portal');

        if (! $user->isReseller() || ! $user->company) {
            throw ValidationException::withMessages([
                'company_classification' => 'Reseller company could not be found.',
            ]);
        }

        $user->company->update([
            'company_classification' => $classification->value,
        ]);
    }
}
