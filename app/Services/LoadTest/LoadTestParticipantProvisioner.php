<?php

namespace App\Services\LoadTest;

use App\Services\Reseller\ResellerApprovalService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\ReferralRelationship;
use Feeder\Core\Models\User;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusTargetExceptionService;
use Feeder\Core\Services\Referral\ReferralService;
use Feeder\Core\Services\ResellerSupplierAssignmentService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Creates synthetic resellers for one run and links only those resellers.
 *
 * Existing users, assignments, and referral rows are left unchanged.
 */
final class LoadTestParticipantProvisioner
{
    public function __construct(
        private readonly LoadTestOrderPlan $plan,
        private readonly ResellerApprovalService $approval,
        private readonly IntroducerBonusTargetExceptionService $exceptions,
        private readonly ReferralService $referrals,
        private readonly ResellerSupplierAssignmentService $assignments,
        private readonly LoadTestActiveAccountGuard $accounts,
    ) {}

    /**
     * @param  array<string, Market>  $markets
     * @param  list<int>  $supplierIds
     * @return array<string, User>
     */
    public function provision(string $runId, array $markets, array $supplierIds, User $admin): array
    {
        $portal = Portal::query()->where('code', PortalCode::RESELLER->value)->first();
        if (! $portal instanceof Portal) {
            throw new RuntimeException('The reseller portal is required before load-test resellers can be approved.');
        }

        $users = [];
        foreach ($this->plan->participants() as $index => $participant) {
            $users[$participant['key']] = $this->ensureReseller(
                $runId,
                $participant,
                $index + 1,
                $markets[$participant['market']],
                $portal,
                $admin,
            );
        }

        foreach ($this->plan->participants() as $participant) {
            if ($participant['exception'] !== true) {
                continue;
            }
            $user = $users[$participant['key']];
            $this->assertOwnedByRun($user, $runId);
            $this->exceptions->update($user, true, $admin);
        }

        foreach ($this->plan->participants() as $participant) {
            $parentKey = $participant['parent'];
            if (! is_string($parentKey) || $parentKey === '') {
                continue;
            }
            $child = $users[$participant['key']]->fresh();
            $parent = $users[$parentKey]->fresh('referralCode');
            $this->assertOwnedByRun($child, $runId);
            $this->assertOwnedByRun($parent, $runId);
            $this->ensureReferral($child, $parent, $admin);
        }

        $suppliers = User::query()->whereIn('id', $supplierIds)->get()->keyBy('id');
        foreach ($users as $user) {
            $this->assertOwnedByRun($user, $runId);
            foreach ($supplierIds as $supplierId) {
                $supplier = $suppliers->get($supplierId);
                if (! $supplier instanceof User || $this->assignments->isSupplierAssigned((int) $user->id, (int) $supplierId)) {
                    continue;
                }
                try {
                    $this->assignments->assign($user->fresh(), (string) $supplier->uuid, $admin);
                } catch (ValidationException) {
                    continue;
                }
            }
        }

        return $users;
    }

    /**
     * @param  array{key: string, market: string, exception: bool, parent: string|null}  $participant
     */
    private function ensureReseller(
        string $runId,
        array $participant,
        int $index,
        Market $market,
        Portal $portal,
        User $admin,
    ): User {
        $email = $this->email($runId, $participant['key']);
        $existing = User::query()->where('email', $email)->first();
        if ($existing instanceof User) {
            $this->assertOwnedByRun($existing, $runId);
            $status = $existing->status instanceof UserStatus
                ? $existing->status
                : UserStatus::tryFrom((string) $existing->status);
            if ($status === UserStatus::PENDING) {
                $this->approval->approve(
                    $existing->fresh(),
                    (string) $market->country->uuid,
                    [(string) $market->uuid],
                    $admin,
                );
            }

            $reseller = $existing->fresh('company');
            $this->accounts->assertActiveReseller($reseller);

            return $reseller;
        }

        $phone = $this->plan->participantPhone($participant['market'], $index);
        if (User::query()->where('phone', $phone)->exists()) {
            throw new RuntimeException('Participant phone '.$phone.' already belongs to another user.');
        }

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::PENDING->value,
            'phone_verified_at' => now(),
        ]);

        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'owner_user_id' => $user->id,
            'status' => CompanyStatus::PENDING->value,
            'name' => LoadTestOrderPlan::MARKER_PREFIX.' '.$runId.' '.$participant['key'],
            'phone' => $phone,
            'customer_care_phone' => $phone,
            'registration_number' => 'LT-'.strtoupper(substr(sha1($runId.$participant['key']), 0, 12)),
        ]);
        $user->company_id = $company->id;
        $user->save();

        try {
            $this->approval->approve(
                $user->fresh(),
                (string) $market->country->uuid,
                [(string) $market->uuid],
                $admin,
            );
        } catch (ValidationException $exception) {
            throw new RuntimeException($this->validationMessage($exception), 0, $exception);
        }

        $reseller = $user->fresh('company');
        $this->accounts->assertActiveReseller($reseller);

        return $reseller;
    }

    private function ensureReferral(User $child, User $parent, User $admin): void
    {
        $existing = ReferralRelationship::query()->where('child_user_id', $child->id)->first();
        if ($existing instanceof ReferralRelationship) {
            if ((int) $existing->parent_user_id !== (int) $parent->id) {
                throw new RuntimeException('Load-test reseller '.$child->id.' is already linked to a different parent.');
            }

            return;
        }

        $code = (string) ($parent->referralCode->code ?? '');
        if ($code === '' || (int) ($parent->referralCode->user_id ?? 0) !== (int) $parent->id) {
            throw new RuntimeException('Load-test parent '.$parent->id.' has no referral code.');
        }

        try {
            $this->referrals->createPermanentRelationship($child, $code, $admin);
        } catch (ValidationException $exception) {
            throw new RuntimeException($this->validationMessage($exception), 0, $exception);
        }
    }

    private function email(string $runId, string $key): string
    {
        return 'loadtest.'.strtolower($runId).'.'.$key.'@example.test';
    }

    private function assertOwnedByRun(User $user, string $runId): void
    {
        $email = strtolower((string) $user->email);
        if (! str_starts_with($email, 'loadtest.'.strtolower($runId).'.') || ! str_ends_with($email, '@example.test')) {
            throw new RuntimeException('Refusing to change user '.$user->id.' because it is outside this load-test run.');
        }
    }

    private function validationMessage(ValidationException $exception): string
    {
        $messages = [];
        foreach ($exception->errors() as $errors) {
            foreach ($errors as $error) {
                $messages[] = (string) $error;
            }
        }

        return $messages === [] ? $exception->getMessage() : implode(' ', $messages);
    }
}
