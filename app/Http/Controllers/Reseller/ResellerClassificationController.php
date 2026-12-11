<?php

namespace App\Http\Controllers\Reseller;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reseller\UpdateResellerClassificationRequest;
use App\Services\Reseller\ResellerService;
use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Models\User;
use Illuminate\Http\RedirectResponse;

class ResellerClassificationController extends Controller
{
    public function __construct(protected ResellerService $resellerService) {}

    public function update(UpdateResellerClassificationRequest $request, User $user): RedirectResponse
    {
        $this->resellerService->updateCompanyClassification(
            $user,
            CompanyClassification::from($request->validated('company_classification'))
        );

        return redirect()
            ->route('resellers.show', $user)
            ->with('success', 'Company classification updated successfully.');
    }
}
