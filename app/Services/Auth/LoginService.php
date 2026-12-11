<?php

namespace App\Services\Auth;

use App\Http\Requests\Auth\LoginRequest;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Admin portal authentication.
 *
 * Preserves Super Admin access (company_id may be null) while rejecting
 * inactive accounts and non-Admin portal users.
 */
class LoginService
{
    public function login(LoginRequest $request): User
    {
        $user = $this->findUser((string) $request->email);

        $this->validatePassword((string) $request->password, $user);
        $this->validateUserStatus($user);
        $this->validateAdminPortalAccess($user);

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();

        return $user;
    }

    private function findUser(string $email): User
    {
        $user = User::query()
            ->with(['role.portal', 'company.portal'])
            ->where('email', $email)
            ->first();

        if ($user === null) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        return $user;
    }

    private function validatePassword(string $password, User $user): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }
    }

    private function validateUserStatus(User $user): void
    {
        $status = $user->status instanceof UserStatus
            ? $user->status
            : UserStatus::tryFrom((string) $user->status);

        if ($status === UserStatus::ACTIVE) {
            return;
        }

        throw ValidationException::withMessages([
            'email' => $this->statusMessage($status),
        ]);
    }

    private function validateAdminPortalAccess(User $user): void
    {
        $userType = $user->user_type instanceof UserType
            ? $user->user_type->value
            : (string) $user->user_type;

        if ($userType === UserType::SUPER_ADMIN->value) {
            return;
        }

        $portalCode = $user->role?->portal?->code;
        $portalValue = $portalCode instanceof PortalCode
            ? $portalCode->value
            : (string) $portalCode;

        if ($portalValue === PortalCode::ADMIN->value) {
            return;
        }

        throw ValidationException::withMessages([
            'email' => 'You cannot login from this portal.',
        ]);
    }

    private function statusMessage(?UserStatus $status): string
    {
        return match ($status) {
            UserStatus::REGISTERING => 'Your registration is not completed.',
            UserStatus::PENDING => 'Your account is waiting for approval.',
            UserStatus::REJECTED => 'Your account application was rejected.',
            UserStatus::SUSPENDED => 'Your account has been suspended.',
            UserStatus::DELETED => 'Your account is no longer available.',
            default => 'Your account cannot login.',
        };
    }
}
