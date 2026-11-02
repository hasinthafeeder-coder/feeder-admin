<?php

namespace Tests\Feature\LoadTest;

use App\Services\LoadTest\LoadTestCourierPaymentUpdateFileGenerator;
use Feeder\Core\Enums\OrderPaymentMethod;
use Feeder\Core\Enums\OrderPaymentReviewStatus;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderItem;
use Feeder\Core\Models\OrderPaymentSubmission;
use Illuminate\Support\Collection;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Focused audit-check coverage for the load-test courier payment file generator.
 *
 * These tests call the private auditOrder helper with in-memory order graphs and
 * do not open the shared dropshipping database.
 */
class LoadTestCourierPaymentUpdateFileGeneratorAuditTest extends TestCase
{
    public function test_approved_bank_transfer_does_not_flag_supplier_payable_against_stored_cod(): void
    {
        $order = $this->order(
            customerPayable: '800.00',
            itemsSubtotal: '0.00',
            courierFee: '800.00',
            unitCost: '4978.90',
            unitCommission: '137.04',
            unitSelling: '0.00',
            lineSelling: '0.00',
            companyCommission: '137.04',
        );
        $order->setRelation('paymentSubmissions', new Collection([
            $this->approvedBankTransfer(1, '100000.00'),
        ]));

        $result = $this->audit($order, '800.00');

        $this->assertSame(
            [],
            array_values(array_filter(
                $result['critical'],
                static fn (array $finding): bool => ($finding['code'] ?? '') === 'SUPPLIER_PAYABLE_EXCEEDS_COD'
            )),
        );
    }

    public function test_cod_order_still_flags_when_supplier_payable_exceeds_cod(): void
    {
        $order = $this->order(
            customerPayable: '800.00',
            itemsSubtotal: '0.00',
            courierFee: '800.00',
            unitCost: '4978.90',
            unitCommission: '137.04',
            unitSelling: '0.00',
            lineSelling: '0.00',
            companyCommission: '137.04',
        );
        $order->setRelation('paymentSubmissions', new Collection());

        $result = $this->audit($order, '800.00');

        $codes = array_column($result['critical'], 'code');
        $this->assertContains('SUPPLIER_PAYABLE_EXCEEDS_COD', $codes);

        $finding = collect($result['critical'])
            ->first(static fn (array $row): bool => ($row['code'] ?? '') === 'SUPPLIER_PAYABLE_EXCEEDS_COD');
        $this->assertIsArray($finding);
        $this->assertStringContainsString('exceeds eligible amount 800.00', (string) $finding['detail']);
        $this->assertStringContainsString('source=COD', (string) $finding['detail']);
    }

    /**
     * @return array{row: array<string, mixed>, critical: list<array<string, mixed>>, warnings: list<array<string, mixed>>, unverifiable: list<array<string, mixed>>}
     */
    private function audit(Order $order, string $cod): array
    {
        $generator = app(LoadTestCourierPaymentUpdateFileGenerator::class);
        $method = new ReflectionMethod(LoadTestCourierPaymentUpdateFileGenerator::class, 'auditOrder');

        /** @var array{row: array<string, mixed>, critical: list<array<string, mixed>>, warnings: list<array<string, mixed>>, unverifiable: list<array<string, mixed>>} $result */
        $result = $method->invoke(
            $generator,
            $order,
            null,
            $cod,
            'LKR',
            collect(),
            collect(),
            collect(),
            collect(),
        );

        return $result;
    }

    private function order(
        string $customerPayable,
        string $itemsSubtotal,
        string $courierFee,
        string $unitCost,
        string $unitCommission,
        string $unitSelling,
        string $lineSelling,
        string $companyCommission,
    ): Order {
        $order = new Order([
            'order_number' => '12624000065',
            'customer_payable_amount' => $customerPayable,
            'discount_amount' => '0.00',
            'courier_fee_amount' => $courierFee,
            'items_subtotal' => $itemsSubtotal,
            'company_commission_amount' => $companyCommission,
            'reseller_service_charge_snapshot' => '75.00',
            'reseller_courier_charge_snapshot' => '450.00',
        ]);
        $order->id = 1;
        $order->setRelation('items', new Collection([
            new OrderItem([
                'id' => 1,
                'quantity' => 1,
                'unit_cost_snapshot' => $unitCost,
                'unit_company_commission_snapshot' => $unitCommission,
                'unit_selling_price' => $unitSelling,
                'line_selling_total' => $lineSelling,
            ]),
        ]));
        $order->setRelation('resellerDebtObligations', new Collection());

        return $order;
    }

    private function approvedBankTransfer(int $id, string $amount): OrderPaymentSubmission
    {
        $submission = new OrderPaymentSubmission([
            'method' => OrderPaymentMethod::BANK_TRANSFER,
            'review_status' => OrderPaymentReviewStatus::APPROVED,
            'amount' => $amount,
        ]);
        $submission->id = $id;
        $submission->syncOriginal();

        return $submission;
    }
}
