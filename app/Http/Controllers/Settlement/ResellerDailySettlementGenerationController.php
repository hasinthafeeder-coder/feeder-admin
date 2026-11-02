<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminResellerDailySettlementGenerationService;
use App\Services\Settlement\AdminResellerSettlementAuthorizationService;
use Feeder\Core\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Manual trigger for the daily reseller settlement processor.
 *
 * GET is read-only. POST is the only mutation and delegates to the existing processor.
 */
class ResellerDailySettlementGenerationController extends Controller
{
    public function __construct(
        private readonly AdminResellerSettlementAuthorizationService $authorization,
        private readonly AdminResellerDailySettlementGenerationService $generation,
    ) {}

    public function show(Request $request): View
    {
        $this->authorization->assertCanGenerateSettlements($this->actor($request));

        return view('pages.settlements.resellers.daily-generation', [
            'page' => $this->generation->describe(),
            'result' => $request->session()->get('reseller_daily_generation_result'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerateSettlements($actor);

        $request->validate([
            'confirm_generate' => ['required', 'accepted'],
        ], [
            'confirm_generate.required' => 'Confirm that you want to generate reseller daily settlements.',
            'confirm_generate.accepted' => 'Confirm that you want to generate reseller daily settlements.',
        ]);

        return redirect()
            ->route('settlements.resellers.daily-generation')
            ->with('reseller_daily_generation_result', $this->generation->generate($actor));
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
