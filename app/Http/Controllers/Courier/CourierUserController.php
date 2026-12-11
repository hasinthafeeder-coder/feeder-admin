<?php

namespace App\Http\Controllers\Courier;

use App\Http\Controllers\Controller;
use App\Services\Courier\CourierUserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CourierUserController extends Controller
{
    public function __construct(
        private readonly CourierUserService $courierUsers,
    ) {}

    public function index(Request $request): View
    {
        $filters = [
            'search' => (string) $request->query('search', ''),
            'status' => (string) $request->query('status', ''),
            'courier_service_id' => $request->query('courier_service_id') ? (int) $request->query('courier_service_id') : null,
        ];

        $users = $this->courierUsers->paginate(
            $request->user(),
            $filters['search'],
            $filters['status'],
            $filters['courier_service_id'],
        );

        return view('pages.courier-users.index', [
            'users' => $users,
            'courierServices' => $this->courierUsers->availableCourierServices(),
            'filters' => $filters,
        ]);
    }

    public function create(Request $request): View
    {
        return view('pages.courier-users.create', [
            'courierServices' => $this->courierUsers->availableCourierServices(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'courier_service_id' => ['required', 'integer', 'exists:courier_services,id'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $this->courierUsers->create($request->user(), [
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'courier_service_id' => (int) $validated['courier_service_id'],
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()
            ->route('ui.courier-users.index')
            ->with('status', 'Courier user account created successfully.');
    }

    public function edit(Request $request, string $courierUser): View
    {
        $user = $this->courierUsers->findByUuid($request->user(), $courierUser);

        return view('pages.courier-users.edit', [
            'courierUser' => $user,
            'courierServices' => $this->courierUsers->availableCourierServices(),
        ]);
    }

    public function update(Request $request, string $courierUser): RedirectResponse
    {
        $user = $this->courierUsers->findByUuid($request->user(), $courierUser);

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'courier_service_id' => ['required', 'integer', 'exists:courier_services,id'],
            'is_active' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ]);

        $this->courierUsers->update($request->user(), $user, [
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'courier_service_id' => (int) $validated['courier_service_id'],
            'is_active' => $request->boolean('is_active', true),
            'password' => $validated['password'] ?? null,
        ]);

        return redirect()
            ->route('ui.courier-users.index')
            ->with('status', 'Courier user account updated successfully.');
    }

    public function activate(Request $request, string $courierUser): RedirectResponse
    {
        $user = $this->courierUsers->findByUuid($request->user(), $courierUser);
        $this->courierUsers->activate($request->user(), $user);

        return redirect()
            ->route('ui.courier-users.index')
            ->with('status', 'Courier user account activated.');
    }

    public function deactivate(Request $request, string $courierUser): RedirectResponse
    {
        $user = $this->courierUsers->findByUuid($request->user(), $courierUser);
        $this->courierUsers->deactivate($request->user(), $user);

        return redirect()
            ->route('ui.courier-users.index')
            ->with('status', 'Courier user account deactivated.');
    }

    public function resetPassword(Request $request, string $courierUser): RedirectResponse
    {
        $user = $this->courierUsers->findByUuid($request->user(), $courierUser);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $this->courierUsers->resetPassword($request->user(), $user, $validated['password']);

        return redirect()
            ->route('ui.courier-users.edit', $user->uuid)
            ->with('status', 'Courier user password has been reset.');
    }
}
