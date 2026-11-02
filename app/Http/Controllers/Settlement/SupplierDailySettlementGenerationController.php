<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use App\Services\Settlement\AdminSupplierSettlementAuthorizationService;
use Feeder\Core\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Manual trigger for the daily supplier settlement processor.
 *
 * GET is read-only. POST is the only mutation and delegates to the existing processor.
 */
class SupplierDailySettlementGenerationController extends Controller
{
    public function __construct(
        private readonly AdminSupplierSettlementAuthorizationService $authorization,
        private readonly AdminSupplierDailySettlementGenerationService $generation,
    ) {}

    public function show(Request $request): View
    {
        $this->authorization->assertCanGenerateSettlements($this->actor($request));

        return view('pages.settlements.suppliers.daily-generation', [
            'page' => $this->generation->describe(),
            'result' => $request->session()->get('supplier_daily_generation_result'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerateSettlements($actor);

        $request->validate([
            'confirm_generate' => ['required', 'accepted'],
        ], [
            'confirm_generate.required' => 'Confirm that you want to generate supplier daily settlements.',
            'confirm_generate.accepted' => 'Confirm that you want to generate supplier daily settlements.',
        ]);

        return redirect()
            ->route('settlements.suppliers.daily-generation')
            ->with('supplier_daily_generation_result', $this->generation->generate($actor));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403, 'Forbidden: You do not have permission to access this resource.');
        }

        return $actor;
    }
}
