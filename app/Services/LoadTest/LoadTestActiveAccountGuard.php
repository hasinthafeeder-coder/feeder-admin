<?php

namespace App\Services\LoadTest;

use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Order\OrderAuthorizationGuard;
use Feeder\Core\Services\Order\SupplierOrderAuthorizationGuard;
use Feeder\Core\Services\ResellerSupplierAssignmentService;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Applies the existing reseller and supplier account rules to load-test orders.
 *
 * Reseller activity is OrderAuthorizationGuard::assertResellerContext.
 * Supplier activity is ResellerSupplierAssignmentService::eligibleSupplierQuery,
 * with SupplierOrderAuthorizationGuard::assertSupplierActor on new orders.
 * This guard does not choose a replacement account.
 */
final class LoadTestActiveAccountGuard
{
    public function __construct(
        private readonly OrderAuthorizationGuard $orders,
        private readonly SupplierOrderAuthorizationGuard $supplierOrders,
        private readonly ResellerSupplierAssignmentService $assignments,
    ) {}

    /**
     * @param  list<int>  $supplierIds
     * @return list<int>
     */
    public function activeSupplierIds(array $supplierIds): array
    {
        return $this->assignments->activeSupplierIds($supplierIds);
    }

    public function assertActiveReseller(User $reseller): void
    {
        try {
            $this->orders->assertResellerContext((int) $reseller->id, (int) $reseller->company_id);
        } catch (ValidationException $exception) {
            throw new RuntimeException(
                'Load-test reseller '.(int) $reseller->id.' is not an active reseller account. Refusing to create orders for that account.',
                0,
                $exception
            );
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public function assertEligibleForNewOrder(array $spec, User $reseller, User $supplier, Market $market): void
    {
        try {
            $context = $this->orders->assertResellerContext((int) $reseller->id, (int) $reseller->company_id);
            $this->orders->assertMarketAccess($context['company'], (int) $market->id);
            $this->supplierOrders->assertSupplierActor((int) $supplier->id);
            if (! $this->assignments->isActiveSupplierAccount((int) $supplier->id)) {
                throw ValidationException::withMessages([
                    'supplier_id' => ['The selected supplier is not available for assignment.'],
                ]);
            }
            $this->orders->assertSupplierAssigned($context['reseller'], (int) $supplier->id);
        } catch (ValidationException $exception) {
            throw new RuntimeException(
                'No eligible active reseller or supplier account for order sequence '.(int) $spec['sequence'].'. '
                .$this->validationText($exception)
                .' Refusing to create the order.',
                0,
                $exception
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, Order>  $existing
     */
    public function assertPersistedAccountsActive(array $specs, array $existing): void
    {
        $resellerKeys = [];
        $supplierIds = [];
        $rows = [];

        foreach ($specs as $spec) {
            $order = $existing[$spec['marker']] ?? null;
            if (! $order instanceof Order) {
                continue;
            }

            $resellerId = (int) $order->reseller_id;
            $companyId = (int) $order->reseller_company_id;
            $supplierId = (int) $order->supplier_id;
            $rows[] = [
                'sequence' => (int) $spec['sequence'],
                'reseller_key' => $resellerId.':'.$companyId,
                'supplier_id' => $supplierId,
            ];
            $resellerKeys[$resellerId.':'.$companyId] = [$resellerId, $companyId];
            $supplierIds[$supplierId] = $supplierId;
        }

        $activeSuppliers = array_fill_keys($this->assignments->activeSupplierIds(array_values($supplierIds)), true);
        $activeResellers = [];
        foreach ($resellerKeys as $key => [$resellerId, $companyId]) {
            $activeResellers[$key] = $this->resellerContextIsActive($resellerId, $companyId);
        }

        $inactive = [];
        foreach ($rows as $row) {
            $resellerActive = $activeResellers[$row['reseller_key']] ?? false;
            $supplierActive = isset($activeSuppliers[$row['supplier_id']]);
            if (! $resellerActive || ! $supplierActive) {
                $inactive[] = $row['sequence'];
            }
        }

        if ($inactive === []) {
            return;
        }

        throw new RuntimeException(
            'Load-test orders already exist with an inactive reseller or supplier account. Sequences: '
            .implode(', ', $inactive)
            .'. Refusing to reassign them or resume.'
        );
    }

    private function resellerContextIsActive(int $resellerId, int $companyId): bool
    {
        try {
            $this->orders->assertResellerContext($resellerId, $companyId);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    private function validationText(ValidationException $exception): string
    {
        $messages = [];
        foreach ($exception->errors() as $errors) {
            foreach ($errors as $error) {
                $messages[] = (string) $error;
            }
        }

        return $messages === [] ? $exception->getMessage() : implode(' ', $messages);
    }
}
