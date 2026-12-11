<?php

namespace App\Services\Courier;

use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\CourierUserAssignment;
use Feeder\Core\Models\Role;
use Feeder\Core\Models\User;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\UuidService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CourierUserService
{
    public const ROLE_SLUG = 'courier';

    public const PERMISSION_VIEW = 'courier_users.view';

    public const PERMISSION_CREATE = 'courier_users.create';

    public const PERMISSION_UPDATE = 'courier_users.update';

    public const PERMISSION_ACTIVATE = 'courier_users.activate';

    public const PERMISSION_DEACTIVATE = 'courier_users.deactivate';

    public function __construct(
        private readonly PermissionService $permissionService,
    ) {}

    public function paginate(
        User $actor,
        ?string $search = null,
        ?string $status = null,
        ?int $courierServiceId = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->assertActorCan($actor, self::PERMISSION_VIEW);

        $query = $this->courierUserQuery()
            ->with(['profile', 'role', 'courierAssignment.courierService.courier'])
            ->orderByDesc('users.id');

        $search = trim((string) $search);
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $inner) use ($like): void {
                $inner->where('users.email', 'like', $like)
                    ->orWhere('users.phone', 'like', $like)
                    ->orWhereHas('profile', function (Builder $p) use ($like): void {
                        $p->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like);
                    });
            });
        }

        $status = strtolower(trim((string) $status));
        if ($status === 'active') {
            $query->where('users.status', UserStatus::ACTIVE->value);
        } elseif ($status === 'inactive') {
            $query->where('users.status', UserStatus::SUSPENDED->value);
        }

        if ($courierServiceId !== null && $courierServiceId > 0) {
            $query->whereHas('courierAssignment', fn (Builder $q) => $q->where('courier_service_id', $courierServiceId));
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function findByUuid(User $actor, string $uuid): User
    {
        $this->assertActorCan($actor, self::PERMISSION_VIEW);

        $user = $this->courierUserQuery()
            ->where('users.uuid', $uuid)
            ->with(['profile', 'role', 'courierAssignment.courierService.courier'])
            ->first();

        if ($user === null) {
            throw (new ModelNotFoundException)->setModel(User::class, [$uuid]);
        }

        return $user;
    }

    /**
     * @return Collection<int, CourierService>
     */
    public function availableCourierServices(): Collection
    {
        return CourierService::query()
            ->with('courier')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array{first_name: string, last_name: string, email: string, password: string, courier_service_id: int, is_active?: bool}  $data
     */
    public function create(User $actor, array $data): User
    {
        $this->assertActorCan($actor, self::PERMISSION_CREATE);

        $email = strtolower(trim($data['email']));
        $firstName = trim($data['first_name']);
        $lastName = trim($data['last_name']);
        $password = (string) $data['password'];
        $courierServiceId = (int) $data['courier_service_id'];
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;

        $this->assertEmailAvailable($email);
        $service = $this->resolveCourierService($courierServiceId);
        $role = $this->resolveCourierRole();

        return DB::transaction(function () use ($actor, $email, $firstName, $lastName, $password, $service, $role, $isActive): User {
            /** @var User $user */
            $user = User::query()->create([
                'uuid' => UuidService::generate(),
                'company_id' => null,
                'role_id' => $role->id,
                'email' => $email,
                'password' => Hash::make($password),
                'user_type' => UserType::EMPLOYEE->value,
                'status' => $isActive ? UserStatus::ACTIVE->value : UserStatus::SUSPENDED->value,
                'is_master_reseller' => false,
            ]);

            UserProfile::query()->create([
                'uuid' => UuidService::generate(),
                'user_id' => $user->id,
                'first_name' => $firstName,
                'last_name' => $lastName,
            ]);

            CourierUserAssignment::query()->create([
                'user_id' => $user->id,
                'courier_service_id' => $service->id,
                'assigned_by' => $actor->id,
            ]);

            return $user->fresh(['profile', 'role', 'courierAssignment.courierService.courier']);
        });
    }

    /**
     * @param  array{first_name: string, last_name: string, email: string, courier_service_id: int, is_active?: bool, password?: string|null}  $data
     */
    public function update(User $actor, User $courierUser, array $data): User
    {
        $this->assertActorCan($actor, self::PERMISSION_UPDATE);

        $managed = $this->findByUuid($actor, (string) $courierUser->uuid);
        $email = strtolower(trim($data['email']));
        $firstName = trim($data['first_name']);
        $lastName = trim($data['last_name']);
        $courierServiceId = (int) $data['courier_service_id'];
        $password = isset($data['password']) && trim((string) $data['password']) !== ''
            ? (string) $data['password']
            : null;

        $this->assertEmailAvailable($email, (int) $managed->id);
        $service = $this->resolveCourierService($courierServiceId);

        return DB::transaction(function () use ($actor, $managed, $email, $firstName, $lastName, $service, $password, $data): User {
            $managed->email = $email;
            if ($password !== null) {
                $managed->password = Hash::make($password);
            }
            if (array_key_exists('is_active', $data)) {
                $managed->status = $data['is_active'] ? UserStatus::ACTIVE : UserStatus::SUSPENDED;
            }
            $managed->save();

            $profile = $managed->profile ?? new UserProfile([
                'uuid' => UuidService::generate(),
                'user_id' => $managed->id,
            ]);
            $profile->first_name = $firstName;
            $profile->last_name = $lastName;
            $profile->save();

            CourierUserAssignment::query()->updateOrCreate(
                ['user_id' => $managed->id],
                [
                    'courier_service_id' => $service->id,
                    'assigned_by' => $actor->id,
                ]
            );

            return $managed->fresh(['profile', 'role', 'courierAssignment.courierService.courier']);
        });
    }

    public function activate(User $actor, User $courierUser): User
    {
        $this->assertActorCan($actor, self::PERMISSION_ACTIVATE);
        $managed = $this->findByUuid($actor, (string) $courierUser->uuid);
        $managed->status = UserStatus::ACTIVE;
        $managed->save();

        return $managed->fresh(['profile', 'role', 'courierAssignment.courierService.courier']);
    }

    public function deactivate(User $actor, User $courierUser): User
    {
        $this->assertActorCan($actor, self::PERMISSION_DEACTIVATE);
        $managed = $this->findByUuid($actor, (string) $courierUser->uuid);
        $managed->status = UserStatus::SUSPENDED;
        $managed->save();

        return $managed->fresh(['profile', 'role', 'courierAssignment.courierService.courier']);
    }

    public function resetPassword(User $actor, User $courierUser, string $newPassword): User
    {
        $this->assertActorCan($actor, self::PERMISSION_UPDATE);
        $managed = $this->findByUuid($actor, (string) $courierUser->uuid);
        $managed->password = Hash::make($newPassword);
        $managed->save();

        return $managed->fresh(['profile', 'role', 'courierAssignment.courierService.courier']);
    }

    private function courierUserQuery(): Builder
    {
        return User::query()
            ->whereNull('users.company_id')
            ->whereNull('users.deleted_at')
            ->whereHas('role', function (Builder $q): void {
                $q->where('slug', self::ROLE_SLUG)
                    ->whereNull('deleted_at')
                    ->whereHas('portal', fn (Builder $p) => $p->where('code', PortalCode::ADMIN->value));
            });
    }

    private function assertActorCan(User $actor, string $permission): void
    {
        if (! $this->permissionService->hasPermission($actor, $permission)) {
            throw new AuthorizationException('You do not have permission to manage courier accounts.');
        }
    }

    private function assertEmailAvailable(string $email, ?int $ignoreUserId = null): void
    {
        $taken = User::query()
            ->where('email', $email)
            ->when($ignoreUserId !== null, fn (Builder $q) => $q->where('id', '!=', $ignoreUserId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'email' => ['This email address is already registered.'],
            ]);
        }
    }

    private function resolveCourierService(int $courierServiceId): CourierService
    {
        $service = CourierService::query()->find($courierServiceId);
        if ($service === null) {
            throw ValidationException::withMessages([
                'courier_service_id' => ['The selected courier service does not exist.'],
            ]);
        }

        return $service;
    }

    private function resolveCourierRole(): Role
    {
        $role = Role::query()
            ->where('slug', self::ROLE_SLUG)
            ->whereNull('deleted_at')
            ->whereHas('portal', fn (Builder $p) => $p->where('code', PortalCode::ADMIN->value))
            ->first();

        if ($role === null) {
            throw ValidationException::withMessages([
                'role' => ['The courier user role is not configured. Run database migrations first.'],
            ]);
        }

        return $role;
    }
}
