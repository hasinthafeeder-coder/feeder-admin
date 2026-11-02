<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Authorization for the monthly introducer bonus settlement.
 *
 * Independent from resellers.financial.update and from supplier/reseller
 * daily settlement permissions.
 */
class AdminIntroducerBonusAuthorizationService
{
    public const PERMISSION_VIEW = 'settlements.introducer_bonus.view';

    public const PERMISSION_GENERATE = 'settlements.introducer_bonus.generate';

    public const PERMISSION_RECORD_PAYMENT = 'settlements.introducer_bonus.payments.record';

    public const PERMISSION_TARGET_EXCEPTION = 'resellers.introducer_bonus_exception.update';

    public function assertCanView(?User $actor): void
    {
        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_VIEW)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to access this resource.'
            );
        }
    }

    public function assertCanGenerate(?User $actor): void
    {
        $this->assertCanView($actor);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_GENERATE)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to generate introducer bonus settlements.'
            );
        }
    }

    public function assertCanRecordPayment(?User $actor): void
    {
        $this->assertCanView($actor);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to record introducer bonus payments.'
            );
        }
    }

    public function canGenerate(User $actor): bool
    {
        return $actor->hasPermission(self::PERMISSION_VIEW)
            && $actor->hasPermission(self::PERMISSION_GENERATE);
    }

    public function canRecordPayment(User $actor): bool
    {
        return $actor->hasPermission(self::PERMISSION_VIEW)
            && $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT);
    }
}
