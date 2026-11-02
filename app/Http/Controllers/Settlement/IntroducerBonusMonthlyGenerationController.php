<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminIntroducerBonusAuthorizationService;
use App\Services\Settlement\AdminIntroducerBonusBatchReadService;
use App\Services\Settlement\AdminIntroducerBonusMonthlyGenerationService;
use Feeder\Core\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Manual trigger for monthly introducer bonus generation.
 *
 * GET is read-only. POST calls the existing monthly settlement service only.
 */
class IntroducerBonusMonthlyGenerationController extends Controller
{
    public function __construct(
        private readonly AdminIntroducerBonusAuthorizationService $authorization,
        private readonly AdminIntroducerBonusMonthlyGenerationService $generation,
        private readonly AdminIntroducerBonusBatchReadService $batchRead,
    ) {}

    public function show(Request $request): View
    {
        $this->authorization->assertCanGenerate($this->actor($request));

        return view('pages.settlements.introducer-bonus.monthly-generation', [
            'page' => $this->generation->describe(),
            'result' => $request->session()->get('introducer_bonus_monthly_generation_result'),
            'history' => $this->history(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerate($actor);

        $request->validate([
            'confirm_generate' => ['required', 'accepted'],
        ], [
            'confirm_generate.required' => 'Confirm that you want to generate monthly introducer bonus batches.',
            'confirm_generate.accepted' => 'Confirm that you want to generate monthly introducer bonus batches.',
        ]);

        return redirect()
            ->route('settlements.introducer-bonus.monthly-generation')
            ->with('introducer_bonus_monthly_generation_result', $this->generation->generate($actor));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403, 'Forbidden: You do not have permission to access this resource.');
        }

        return $actor;
    }

    private function history(): ?LengthAwarePaginator
    {
        try {
            if (! Schema::hasTable('introducer_bonus_monthly_batches')) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $this->batchRead->paginate([]);
    }
}
