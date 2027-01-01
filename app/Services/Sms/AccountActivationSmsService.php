<?php

namespace App\Services\Sms;

use Feeder\Core\Contracts\Sms\SmsGatewayInterface;
use Feeder\Core\Exceptions\SmsGatewayException;
use Feeder\Core\Models\User;
use Feeder\Core\Support\RegistrationMobileGatewayNumber;
use Illuminate\Support\Facades\Log;
use Throwable;

class AccountActivationSmsService
{
    public const RESELLER_MESSAGE = 'Your feeder reseller account is activated now';

    public const SUPPLIER_MESSAGE = 'Your feeder supplier account is activated now';

    public function __construct(
        private readonly SmsGatewayInterface $smsGateway,
    ) {}

    public function sendSupplierActivation(User $user): void
    {
        $this->send($user, self::SUPPLIER_MESSAGE, 'supplier');
    }

    public function sendResellerActivation(User $user): void
    {
        $this->send($user, self::RESELLER_MESSAGE, 'reseller');
    }

    private function send(User $user, string $message, string $accountType): void
    {
        try {
            $user->loadMissing('company.operationMarket.country');

            $phone = trim((string) $user->phone);
            $isoCode = $user->company?->operationMarket?->country?->iso_code;
            $gatewayNumber = RegistrationMobileGatewayNumber::fromNormalizedPhone(
                $phone,
                is_string($isoCode) ? $isoCode : null,
            );

            if ($gatewayNumber === null) {
                Log::warning('Account activation SMS skipped because the personal mobile number is invalid.', [
                    'account_type' => $accountType,
                    'user_uuid' => $user->uuid,
                ]);

                return;
            }

            $result = $this->smsGateway->send(
                $gatewayNumber['country_code'],
                $gatewayNumber['numbers'],
                $message,
            );

            if (! $result->accepted) {
                Log::warning('Account activation SMS was not accepted by the gateway.', [
                    'account_type' => $accountType,
                    'user_uuid' => $user->uuid,
                    'provider_status' => $result->providerStatus,
                    'provider_status_code' => $result->providerStatusCode,
                ]);
            }
        } catch (SmsGatewayException $exception) {
            Log::warning('Account activation SMS could not be sent.', [
                'account_type' => $accountType,
                'user_uuid' => $user->uuid,
                'reason' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Account activation SMS failed unexpectedly.', [
                'account_type' => $accountType,
                'user_uuid' => $user->uuid,
                'error' => $exception::class,
            ]);
        }
    }
}
