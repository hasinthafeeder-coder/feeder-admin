<?php

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Controller;
use App\Http\Requests\Order\IndexOrderRequest;
use App\Services\Order\AdminOrderListFormatter;
use App\Services\Order\AdminOrderListService;
use Feeder\Core\Enums\OrderStatus;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function __construct(
        private readonly AdminOrderListService $orders,
        private readonly AdminOrderListFormatter $formatter,
    ) {}

    public function index(IndexOrderRequest $request): View
    {
        return view('pages.orders.index', [
            'orders' => $this->orders->paginate($request),
            'summary' => $this->orders->summary($request),
            'markets' => $this->orders->marketFilterOptions(),
            'resellers' => $this->orders->resellerFilterOptions(),
            'suppliers' => $this->orders->supplierFilterOptions(),
            'statuses' => OrderStatus::cases(),
            'filters' => $this->orders->filters($request),
            'formatter' => $this->formatter,
        ]);
    }
}
