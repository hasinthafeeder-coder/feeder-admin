<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Http\Requests\Supplier\UpdateSupplierClassificationRequest;
use App\Services\Supplier\SupplierService;
use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Models\User;
use Illuminate\Http\RedirectResponse;

class SupplierClassificationController extends Controller
{
    public function __construct(protected SupplierService $supplierService) {}

    public function update(UpdateSupplierClassificationRequest $request, User $user): RedirectResponse
    {
        $this->supplierService->updateCompanyClassification(
            $user,
            CompanyClassification::from($request->validated('company_classification'))
        );

        return redirect()
            ->route('suppliers.show', $user)
            ->with('success', 'Company classification updated successfully.');
    }
}
