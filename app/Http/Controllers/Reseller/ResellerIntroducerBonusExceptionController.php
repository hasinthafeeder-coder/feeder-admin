<?php

namespace App\Http\Controllers\Reseller;

use App\Http\Controllers\Controller;
use Feeder\Core\Models\User;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusTargetExceptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ResellerIntroducerBonusExceptionController extends Controller
{
    public function __construct(
        private readonly IntroducerBonusTargetExceptionService $exceptions,
    ) {}

    public function update(Request $request, User $user): RedirectResponse
    {
        $request->validate([
            'introducer_bonus_target_exception' => ['required', 'boolean'],
        ]);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403, 'Forbidden: You do not have permission to access this resource.');
        }

        $this->exceptions->update(
            $user,
            $request->boolean('introducer_bonus_target_exception'),
            $actor,
        );

        return redirect()
            ->route('resellers.show', $user)
            ->with('success', 'The introducer bonus target exception was updated. The bonus formula is unchanged.');
    }
}
