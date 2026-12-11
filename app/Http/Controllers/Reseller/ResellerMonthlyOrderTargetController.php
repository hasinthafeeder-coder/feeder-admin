<?php

namespace App\Http\Controllers\Reseller;

use App\Http\Controllers\Controller;
use Feeder\Core\Models\ResellerMonthlyOrderTargetReceipt;
use Feeder\Core\Models\User;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetReceiptService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ResellerMonthlyOrderTargetController extends Controller
{
    public function __construct(
        private readonly ResellerMonthlyOrderTargetReceiptService $receipts,
    ) {}

    public function approveReceipt(
        Request $request,
        User $user,
        ResellerMonthlyOrderTargetReceipt $receipt,
    ): RedirectResponse {
        $this->assertReceiptBelongsToReseller($user, $receipt);
        $this->receipts->approveReceipt($receipt, $request->user());

        return redirect()
            ->route('resellers.show', $user)
            ->with('success', 'Monthly target fine receipt approved. Fine marked paid and account reactivated when eligible.');
    }

    public function rejectReceipt(
        Request $request,
        User $user,
        ResellerMonthlyOrderTargetReceipt $receipt,
    ): RedirectResponse {
        $request->validate([
            'rejection_remark' => ['required', 'string', 'max:2000'],
        ]);

        $this->assertReceiptBelongsToReseller($user, $receipt);
        $this->receipts->rejectReceipt(
            $receipt,
            $request->user(),
            (string) $request->input('rejection_remark'),
        );

        return redirect()
            ->route('resellers.show', $user)
            ->with('success', 'Monthly target fine receipt rejected. The account remains suspended.');
    }

    private function assertReceiptBelongsToReseller(User $user, ResellerMonthlyOrderTargetReceipt $receipt): void
    {
        $receipt->loadMissing('obligation');

        if ((int) $receipt->obligation?->reseller_company_id !== (int) $user->company_id) {
            abort(404);
        }
    }
}
