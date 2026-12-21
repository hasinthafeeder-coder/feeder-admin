<?php

namespace App\Http\Controllers;

use App\Services\FileServer\FileProxyService;
use Feeder\Core\Models\User;
use Feeder\Core\Services\CourierTicket\CourierTicketAttachmentService;
use Feeder\Core\Services\Expense\CompanyExpenseLedgerService;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetReceiptService;
use Feeder\Core\Services\Order\OrderPaymentReviewService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class FileProxyController extends Controller
{
    public function __construct(
        private readonly FileProxyService $fileProxyService,
        private readonly OrderPaymentReviewService $paymentReviewService,
        private readonly CompanyExpenseLedgerService $expenseLedger,
        private readonly ResellerMonthlyOrderTargetReceiptService $monthlyTargetReceipts,
        private readonly CourierTicketAttachmentService $courierTicketAttachments,
    ) {}

    public function thumbnail(string $uuid, string $size = 'md'): Response
    {
        $this->authorizeStoredFile($uuid);

        return $this->fileProxyService->thumbnail($uuid, $size);
    }

    public function view(string $uuid): Response
    {
        $this->authorizeStoredFile($uuid);

        return $this->fileProxyService->view($uuid);
    }

    public function download(string $uuid): Response
    {
        $this->authorizeStoredFile($uuid);

        return $this->fileProxyService->download($uuid);
    }

    private function authorizeStoredFile(string $uuid): void
    {
        $this->authorizePaymentProof($uuid);

        $actor = Auth::user();

        if ($actor === null) {
            abort(403);
        }

        $this->expenseLedger->authorizeSupportingDocument($actor, $uuid);

        if ($actor instanceof User) {
            $this->monthlyTargetReceipts->authorizeFileAccess($actor, $uuid);
            $this->courierTicketAttachments->authorizeFileAccess($actor, $uuid);
        }
    }

    private function authorizePaymentProof(string $uuid): void
    {
        $actor = Auth::user();

        if ($actor === null) {
            abort(403);
        }

        $this->paymentReviewService->authorizeFileAccessIfPaymentProof($actor, $uuid);
    }
}
