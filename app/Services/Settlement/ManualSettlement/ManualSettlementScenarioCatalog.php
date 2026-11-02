<?php

namespace App\Services\Settlement\ManualSettlement;

use Feeder\Core\Enums\OrderStatus;
use InvalidArgumentException;

/**
 * Declares the manual settlement scenarios and the legal status path for each.
 *
 * The default set is 20 Sri Lankan orders and 6 Malaysian orders.
 * The 1,000-own-order introducer case is a separate scenario and is never
 * included in the default set.
 */
class ManualSettlementScenarioCatalog
{
    public const SCENARIO_DEFAULT = 'default';

    public const SCENARIO_OWN_ORDER_TARGET = 'own-order-target';

    public const MARKER_PREFIX = 'MANSETTLE:';

    /** @var list<string> */
    public const COURIER_CODES = ['ROYAL', 'TRANSEXPRESS', 'FARDAR'];

    /**
     * @return list<string>
     */
    public function scenarios(): array
    {
        return [self::SCENARIO_DEFAULT, self::SCENARIO_OWN_ORDER_TARGET];
    }

    public function assertScenario(string $scenario): string
    {
        $scenario = trim($scenario);
        if (! in_array($scenario, $this->scenarios(), true)) {
            throw new InvalidArgumentException(
                'Unknown scenario "'.$scenario.'". Use '.implode(' or ', $this->scenarios()).'.'
            );
        }

        return $scenario;
    }

    public function marker(string $runId): string
    {
        return self::MARKER_PREFIX.$runId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function orders(string $scenario): array
    {
        $scenario = $this->assertScenario($scenario);

        return $scenario === self::SCENARIO_OWN_ORDER_TARGET
            ? $this->ownOrderTargetOrders()
            : $this->defaultOrders();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function participants(string $scenario): array
    {
        $scenario = $this->assertScenario($scenario);

        if ($scenario === self::SCENARIO_OWN_ORDER_TARGET) {
            return [
                $this->supplier('lk_s1', 'LK', 'LKR'),
                $this->reseller('lk_target_parent', 'LK', 'LKR', false),
                $this->reseller('lk_target_child', 'LK', 'LKR', false),
            ];
        }

        return [
            $this->supplier('lk_s1', 'LK', 'LKR'),
            $this->supplier('lk_s2', 'LK', 'LKR'),
            $this->supplier('my_s1', 'MY', 'MYR'),
            $this->reseller('lk_a', 'LK', 'LKR', false),
            $this->reseller('lk_b', 'LK', 'LKR', false),
            $this->reseller('lk_c', 'LK', 'LKR', false),
            $this->reseller('lk_d', 'LK', 'LKR', true),
            $this->reseller('lk_e', 'LK', 'LKR', false),
            $this->reseller('lk_f', 'LK', 'LKR', false),
            $this->reseller('my_g', 'MY', 'MYR', true),
            $this->reseller('my_h', 'MY', 'MYR', false),
            $this->reseller('my_i', 'MY', 'MYR', false),
        ];
    }

    /**
     * Direct referral edges. The parent is approved and coded before the child is linked.
     * Exception flags are applied only to a new reseller while that reseller has no children.
     *
     * @return list<array{child: string, parent: string}>
     */
    public function referralEdges(string $scenario): array
    {
        $scenario = $this->assertScenario($scenario);

        if ($scenario === self::SCENARIO_OWN_ORDER_TARGET) {
            return [
                ['child' => 'lk_target_child', 'parent' => 'lk_target_parent'],
            ];
        }

        return [
            ['child' => 'lk_b', 'parent' => 'lk_a'],
            ['child' => 'lk_c', 'parent' => 'lk_b'],
            ['child' => 'lk_e', 'parent' => 'lk_d'],
            ['child' => 'my_h', 'parent' => 'my_g'],
        ];
    }

    /**
     * @return list<OrderStatus>
     */
    public function transitionPath(string $outcome): array
    {
        return match ($outcome) {
            'deliver', 'return_candidate', 'non_delivered' => [
                OrderStatus::PENDING,
                OrderStatus::CONFIRMED,
                OrderStatus::PRINT,
                OrderStatus::PRINTED,
                OrderStatus::PACKING,
                OrderStatus::DISPATCHED,
            ],
            'cancel' => [OrderStatus::PENDING, OrderStatus::CANCELLED],
            'bank_pending' => [OrderStatus::PENDING],
            default => throw new InvalidArgumentException('Unknown order outcome "'.$outcome.'".'),
        };
    }

    public function requiresShipment(string $outcome): bool
    {
        return in_array($outcome, ['deliver', 'return_candidate', 'non_delivered'], true);
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    public function eligibility(array $order): array
    {
        $outcome = (string) $order['outcome'];
        $payment = (string) $order['payment'];
        $willBeConfirmedBySuccessFile = $outcome === 'deliver';
        $bonus = $willBeConfirmedBySuccessFile && $order['introducer_parent_key'] !== null;

        $notes = match ($outcome) {
            'deliver' => $payment === 'bank_approved'
                ? 'Reseller earning uses the single approved bank-transfer amount. Supplier payable uses unit_cost_snapshot × quantity after the success file is confirmed.'
                : 'COD earning uses customer_payable_amount minus snapshotted cost, reseller courier charge, service charge, and company commission. Supplier payable uses unit_cost_snapshot × quantity after the success file is confirmed.',
            'bank_pending' => 'A pending bank-transfer submission locks status changes, and a confirmed order cannot accept a new submission. This order stays PENDING. It is not dispatched, not uploaded, and creates no earning and no supplier payable.',
            'return_candidate' => 'Left DISPATCHED for a supplier return scan. Not included in a success file. After the scan the same-day supplier batch shows a reference at 0.00. Malaysia has no non-delivery fine configured; do not expect an LKR 15.00 fine on a MYR order.',
            'cancel' => 'Cancelled before dispatch. Excluded from courier files and from every settlement.',
            'non_delivered' => 'Stays DISPATCHED. The waybill is only on a non-delivered problem-file row. No earning, supplier payable, or introducer bonus.',
            default => '',
        };

        if ($bonus && $order['introducer_parent_key'] === 'lk_target_parent') {
            $notes = 'Direct-referral bonus candidate only after the parent’s 1,000 own orders and this child order are confirmed delivered. Own orders count toward the target and do not themselves create a bonus line. The generator does not confirm delivery.';
        }

        return [
            'supplier_payable' => $willBeConfirmedBySuccessFile,
            'supplier_payable_basis' => 'order_items.unit_cost_snapshot × quantity',
            'reseller_earning' => $willBeConfirmedBySuccessFile,
            'reseller_earning_basis' => $payment === 'bank_approved'
                ? 'approved_bank_transfer_submission'
                : 'customer_payable_amount',
            'introducer_bonus' => $bonus,
            'introducer_parent_key' => $bonus ? $order['introducer_parent_key'] : null,
            'direct_referral_only' => true,
            'currency' => $order['currency'],
            'market' => $order['market'],
            'notes' => $notes,
        ];
    }

    /**
     * @return list<string>
     */
    public function staticLimitations(): array
    {
        return [
            'Native Royal Express, TransExpress, and Fardar parsers discard collected COD and courier-charge columns. These files do not test persisted courier remittance.',
            'A pending bank-transfer submission cannot coexist with DISPATCHED. Confirmed orders reject a new submission, and a pending submission locks transitions. The pending order is left PENDING and is omitted from success files.',
            'Do not generate a Sri Lankan introducer batch for October 2026 without first counting the existing delivered orders. This harness does not generate introducer, supplier, or reseller settlement batches.',
            'Do not modify or rebuild the paid Sri Lankan supplier batch dated 2026-10-14.',
            'Malaysia has no reseller transfer fee and no non-delivery fine in current settings. The harness does not configure either one.',
            'The 1,000-own-order introducer path is scenario "own-order-target" only. The default scenario does not create those orders.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function defaultOrders(): array
    {
        $rows = [
            ['lk_a', 'lk_s1', 'ROYAL', 'deliver', 'cod', null],
            ['lk_a', 'lk_s2', 'TRANSEXPRESS', 'deliver', 'cod', null],
            ['lk_b', 'lk_s1', 'FARDAR', 'deliver', 'cod', null],
            ['lk_b', 'lk_s2', 'ROYAL', 'deliver', 'cod', null],
            ['lk_c', 'lk_s1', 'TRANSEXPRESS', 'deliver', 'cod', null],
            ['lk_c', 'lk_s2', 'FARDAR', 'deliver', 'cod', null],
            ['lk_d', 'lk_s1', 'ROYAL', 'deliver', 'cod', null],
            ['lk_e', 'lk_s1', 'TRANSEXPRESS', 'deliver', 'cod', 'lk_d'],
            ['lk_e', 'lk_s2', 'FARDAR', 'deliver', 'cod', 'lk_d'],
            ['lk_f', 'lk_s1', 'ROYAL', 'deliver', 'cod', null],
            ['lk_f', 'lk_s2', 'TRANSEXPRESS', 'deliver', 'cod', null],
            ['lk_f', 'lk_s1', 'FARDAR', 'deliver', 'cod', null],
            ['lk_f', 'lk_s2', 'ROYAL', 'deliver', 'bank_approved', null],
            ['lk_f', 'lk_s1', 'ROYAL', 'bank_pending', 'bank_pending', null],
            ['lk_f', 'lk_s1', 'TRANSEXPRESS', 'return_candidate', 'cod', null],
            ['lk_f', 'lk_s2', 'FARDAR', 'return_candidate', 'cod', null],
            ['lk_f', 'lk_s1', null, 'cancel', 'cod', null],
            ['lk_f', 'lk_s2', null, 'cancel', 'cod', null],
            ['lk_f', 'lk_s1', 'ROYAL', 'non_delivered', 'cod', null],
            ['lk_f', 'lk_s2', 'TRANSEXPRESS', 'non_delivered', 'cod', null],
            ['my_g', 'my_s1', 'TRANSEXPRESS', 'deliver', 'cod', null],
            ['my_h', 'my_s1', 'TRANSEXPRESS', 'deliver', 'cod', 'my_g'],
            ['my_h', 'my_s1', 'FARDAR', 'deliver', 'cod', 'my_g'],
            ['my_i', 'my_s1', 'FARDAR', 'deliver', 'cod', null],
            ['my_i', 'my_s1', 'ROYAL', 'deliver', 'bank_approved', null],
            ['my_i', 'my_s1', 'TRANSEXPRESS', 'return_candidate', 'cod', null],
        ];

        $orders = [];
        foreach ($rows as $index => $row) {
            $orders[] = $this->order(
                index: $index + 1,
                reseller: $row[0],
                supplier: $row[1],
                courier: $row[2],
                outcome: $row[3],
                payment: $row[4],
                introducerParent: $row[5],
            );
        }

        return $orders;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ownOrderTargetOrders(): array
    {
        $orders = [];
        $couriers = self::COURIER_CODES;

        for ($index = 1; $index <= 1000; $index++) {
            $orders[] = $this->order(
                index: $index,
                reseller: 'lk_target_parent',
                supplier: 'lk_s1',
                courier: $couriers[($index - 1) % 3],
                outcome: 'deliver',
                payment: 'cod',
                introducerParent: null,
            );
        }

        $orders[] = $this->order(
            index: 1001,
            reseller: 'lk_target_child',
            supplier: 'lk_s1',
            courier: 'ROYAL',
            outcome: 'deliver',
            payment: 'cod',
            introducerParent: 'lk_target_parent',
        );

        return $orders;
    }

    /**
     * @return array<string, mixed>
     */
    private function order(
        int $index,
        string $reseller,
        string $supplier,
        ?string $courier,
        string $outcome,
        string $payment,
        ?string $introducerParent,
    ): array {
        $market = str_starts_with($reseller, 'my_') ? 'MY' : 'LK';
        $currency = $market === 'MY' ? 'MYR' : 'LKR';
        $intended = match ($outcome) {
            'cancel' => OrderStatus::CANCELLED->value,
            'bank_pending' => OrderStatus::PENDING->value,
            default => OrderStatus::DISPATCHED->value,
        };

        $order = [
            'sequence' => $index,
            'key' => $market.'_'.$outcome.'_'.$index,
            'reseller_key' => $reseller,
            'supplier_key' => $supplier,
            'market' => $market,
            'currency' => $currency,
            'courier' => $courier,
            'outcome' => $outcome,
            'payment' => $payment,
            'variant_slot' => ($index - 1) % 2,
            'introducer_parent_key' => $introducerParent,
            'intended_status' => $intended,
            'approved_amount' => $payment === 'bank_approved'
                ? ($currency === 'MYR' ? '1500.00' : '4000.00')
                : null,
            'pending_amount' => $payment === 'bank_pending'
                ? ($currency === 'MYR' ? '900.00' : '3200.00')
                : null,
        ];
        $order['expected_settlement_eligibility'] = $this->eligibility($order);

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function supplier(string $key, string $market, string $currency): array
    {
        return [
            'key' => $key,
            'role' => 'supplier',
            'market' => $market,
            'currency' => $currency,
            'target_exception' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reseller(string $key, string $market, string $currency, bool $exception): array
    {
        return [
            'key' => $key,
            'role' => 'reseller',
            'market' => $market,
            'currency' => $currency,
            'target_exception' => $exception,
        ];
    }
}
