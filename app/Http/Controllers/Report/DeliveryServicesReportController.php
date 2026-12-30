<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Requests\Report\IndexDeliveryServicesReportRequest;
use App\Services\Report\DeliveryServicesReportService;
use Illuminate\View\View;

class DeliveryServicesReportController extends Controller
{
    public function __construct(
        private readonly DeliveryServicesReportService $deliveryServices,
    ) {}

    public function index(IndexDeliveryServicesReportRequest $request): View
    {
        return view('pages.reports.delivery-services', [
            'report' => $this->deliveryServices->report($request->marketId(), $request->courierId()),
        ]);
    }
}
