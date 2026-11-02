<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use App\Services\Settlement\AdminSupplierSettlementReadService;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementAccountDesignation;
use Feeder\Core\Models\SupplierSettlementBankExport;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\SupplierSettlementInvoiceLine;
use Feeder\Core\Services\Settlement\SupplierSettlementPayableEligibilityEvaluator;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteSettlementUiDatabase;
use Tests\TestCase;

/**
 * Admin one-way supplier settlement payment recording.
 *
 * Uses isolated SQLite only — never the shared dropshipping database.
 * Does not exercise payment reversal workflows.
 */
class AdminSupplierSettlementPaymentRecordingTest extends TestCase
{
    use UsesIsolatedSqliteSettlementUiDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteSettlementUiDatabase();
        config(['cache.default' => 'array']);
        Storage::fake('local');
        $this->allowPermissions([
            'settlements.suppliers.view',
            'dashboard.view',
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
            'settlements.suppliers.payments.record',
        ]);
        $this->stubPayableEligibility();
    }

    public function test_authorized_admin_can_record_full_payment_against_locked_invoice(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $admin = $this->makeAdmin();
        $url = $this->paymentRoute($fixture);

        $this->actingAs($admin)
            ->from($this->supplierShowRoute($fixture))
            ->post($url, $this->validPaymentPayload($fixture, bankReference: 'BNK-ADMIN-1'))
            ->assertRedirect($this->supplierShowRoute($fixture))
            ->assertSessionHas('success');

        $invoice = $fixture['invoice']->fresh();
        $this->assertSame(SupplierSettlementInvoice::PAYMENT_STATUS_PAID, $invoice->payment_status);
        $this->assertNotNull($invoice->effective_payment_id);
        $this->assertSame(
            [SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_PAID],
            SupplierSettlementInvoiceLine::query()
                ->where('invoice_id', $invoice->id)
                ->pluck('line_payment_status')
                ->all()
        );

        $payment = SupplierPayment::query()->findOrFail($invoice->effective_payment_id);
        $this->assertSame(SupplierPayment::ENTRY_TYPE_PAYMENT, $payment->entry_type);
        $this->assertSame('12450.00', (string) $payment->amount);
        $this->assertSame('LKR', $payment->currency_code_snapshot);
        $this->assertSame('BNK-ADMIN-1', $payment->bank_reference);
        $this->assertSame($admin->id, (int) $payment->confirmed_by);
        $this->assertSame(1, SupplierPayment::query()->count());

        $this->actingAs($admin)
            ->get($this->supplierShowRoute($fixture))
            ->assertOk()
            ->assertSee($payment->payment_number)
            ->assertSee('Recorded payment')
            ->assertSee('status-badge is-paid', false)
            ->assertDontSee('id="supplierSettlementRecordPaymentForm-'.$invoice->uuid.'"', false);

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('Supplier-wise Payments')
            ->assertDontSee('Payment Summary')
            ->assertSee($fixture['supplier']->name)
            ->assertSee('12,450.00')
            ->assertSee(route('settlements.suppliers.payments.show', $payment), false);

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.payments.show', $payment))
            ->assertOk()
            ->assertSee($payment->payment_number)
            ->assertSee($fixture['invoice']->invoice_number)
            ->assertSee('BNK-ADMIN-1');
    }

    public function test_rejects_amount_different_from_payable_total(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $payload = $this->validPaymentPayload($fixture);
        $payload['amount'] = '12449.99';

        $this->actingAs($this->makeAdmin())
            ->from($this->supplierShowRoute($fixture))
            ->post($this->paymentRoute($fixture), $payload)
            ->assertRedirect($this->supplierShowRoute($fixture))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
        $this->assertNull($fixture['invoice']->fresh()->effective_payment_id);
    }

    public function test_rejects_duplicate_payment_attempts_with_different_idempotency_keys(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $admin = $this->makeAdmin();
        $url = $this->paymentRoute($fixture);

        $this->actingAs($admin)
            ->post($url, $this->validPaymentPayload($fixture, idempotencyKey: 'pay-first'))
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->from($this->supplierShowRoute($fixture))
            ->post($url, $this->validPaymentPayload($fixture, idempotencyKey: 'pay-second'))
            ->assertRedirect($this->supplierShowRoute($fixture))
            ->assertSessionHas('error');

        $this->assertSame(1, SupplierPayment::query()->where('entry_type', SupplierPayment::ENTRY_TYPE_PAYMENT)->count());
        $this->assertSame(
            1,
            SupplierSettlementInvoice::query()
                ->whereKey($fixture['invoice']->id)
                ->whereNotNull('effective_payment_id')
                ->count()
        );
    }

    public function test_identical_idempotent_retry_does_not_create_second_payment(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $admin = $this->makeAdmin();
        $url = $this->paymentRoute($fixture);
        $payload = $this->validPaymentPayload($fixture, idempotencyKey: 'pay-idem-same');

        $this->actingAs($admin)->post($url, $payload)->assertSessionHas('success');
        $firstId = (int) SupplierPayment::query()->value('id');

        $this->actingAs($admin)->post($url, $payload)->assertSessionHas('success');

        $this->assertSame(1, SupplierPayment::query()->count());
        $this->assertSame($firstId, (int) SupplierPayment::query()->value('id'));
    }

    public function test_rejects_invoice_belonging_to_another_batch_or_supplier(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $other = $this->seedLockedPayableFixture(
            marketCode: 'MY',
            currencyCode: 'MYR',
            batchNumber: 'SSB-MY-20261012-01',
            invoiceNumber: 'SSI-MY-20261012-0001',
        );

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.suppliers.invoices.payments.record', [
                $fixture['batch'],
                $fixture['supplier'],
                $other['invoice'],
            ]), $this->validPaymentPayload($fixture))
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.suppliers.invoices.payments.record', [
                $fixture['batch'],
                $other['supplier'],
                $fixture['invoice'],
            ]), $this->validPaymentPayload($fixture))
            ->assertNotFound();

        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_rejects_currency_mismatch_and_enforces_market_currency(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $foreignCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'USD']);

        $payload = $this->validPaymentPayload($fixture);
        $payload['currency_id'] = $foreignCurrencyId;

        $this->actingAs($this->makeAdmin())
            ->from($this->supplierShowRoute($fixture))
            ->post($this->paymentRoute($fixture), $payload)
            ->assertRedirect($this->supplierShowRoute($fixture))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierPayment::query()->count());

        // Invoice currency diverged from batch market currency.
        $fixture['invoice']->forceFill(['currency_id' => $foreignCurrencyId, 'currency_code_snapshot' => 'USD'])->save();
        $marketMismatchPayload = $this->validPaymentPayload($fixture);
        $marketMismatchPayload['currency_id'] = $foreignCurrencyId;

        $this->actingAs($this->makeAdmin())
            ->from($this->supplierShowRoute($fixture))
            ->post($this->paymentRoute($fixture), $marketMismatchPayload)
            ->assertRedirect($this->supplierShowRoute($fixture))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_view_permission_alone_cannot_record_payment(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);

        $this->actingAs($this->makeAdmin())
            ->post($this->paymentRoute($fixture), $this->validPaymentPayload($fixture))
            ->assertForbidden();

        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_payment_form_shown_only_for_eligible_unpaid_invoices_with_permission(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $invoiceUuid = $fixture['invoice']->uuid;

        $this->actingAs($this->makeAdmin())
            ->get($this->supplierShowRoute($fixture))
            ->assertOk()
            ->assertSee('id="supplierSettlementRecordPaymentForm-'.$invoiceUuid.'"', false)
            ->assertSee('Record payment')
            ->assertSee('Print Invoice')
            ->assertSee('Download PDF')
            ->assertSee('Preparing or downloading a settlement workbook is not confirmation');

        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);
        $this->actingAs($this->makeAdmin())
            ->get($this->supplierShowRoute($fixture))
            ->assertOk()
            ->assertDontSee('id="supplierSettlementRecordPaymentForm-'.$invoiceUuid.'"', false);
    }

    public function test_bank_export_preparation_remains_separate_from_payment_recording(): void
    {
        $fixture = $this->seedLockedPayableFixture(withDesignations: true);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('success');

        $this->assertSame(1, SupplierSettlementBankExport::query()->where('batch_id', $fixture['batch']->id)->count());
        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );

        $this->actingAs($admin)
            ->post($this->paymentRoute($fixture), $this->validPaymentPayload($fixture))
            ->assertSessionHas('success');

        $this->assertSame(1, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_missing_platform_origin_does_not_block_invoice_export_or_manual_payment(): void
    {
        $fixture = $this->seedLockedPayableFixture(withDesignations: false);
        $this->seedSupplierRegisteredBankAccountOnly($fixture);
        $admin = $this->makeAdmin();

        $this->assertSame(
            0,
            SupplierSettlementAccountDesignation::query()
                ->where('role', SupplierSettlementAccountDesignation::ROLE_PLATFORM_ORIGIN)
                ->count()
        );

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertSessionHas('success');

        $export = SupplierSettlementBankExport::query()
            ->where('batch_id', $fixture['batch']->id)
            ->where('status', SupplierSettlementBankExport::STATUS_READY)
            ->firstOrFail();
        $this->assertNull($export->exportLines()->first()->origin_company_bank_account_id);
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );

        $this->actingAs($admin)
            ->post($this->paymentRoute($fixture), $this->validPaymentPayload($fixture, bankReference: 'MANUAL-OUTSIDE'))
            ->assertSessionHas('success');

        $invoice = $fixture['invoice']->fresh();
        $this->assertSame(SupplierSettlementInvoice::PAYMENT_STATUS_PAID, $invoice->payment_status);
        $payment = SupplierPayment::query()->findOrFail($invoice->effective_payment_id);
        $this->assertSame('MANUAL-OUTSIDE', $payment->bank_reference);
    }

    public function test_lock_export_print_and_pdf_remain_intact_after_payment_recording(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertSessionHas('success');

        $this->seedAccountDesignations($fixture);

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->post($this->paymentRoute($fixture), $this->validPaymentPayload($fixture))
            ->assertSessionHas('success');

        $printUrl = route('settlements.suppliers.batches.suppliers.invoices.print', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);
        $pdfUrl = route('settlements.suppliers.batches.suppliers.invoices.pdf', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);

        $this->actingAs($admin)->get($printUrl)->assertOk()->assertSee($fixture['invoice']->invoice_number);
        $this->actingAs($admin)->get($pdfUrl)->assertOk();

        $export = SupplierSettlementBankExport::query()->where('batch_id', $fixture['batch']->id)->firstOrFail();
        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches.exports.download', [
                $fixture['batch'],
                $export,
            ]))
            ->assertOk();

        $this->assertSame(SupplierSettlementBatch::STATUS_LOCKED, $fixture['batch']->fresh()->status);
        $this->assertSame(1, SupplierPayment::query()->where('entry_type', SupplierPayment::ENTRY_TYPE_PAYMENT)->count());
        $this->assertSame(0, SupplierPayment::query()->where('entry_type', SupplierPayment::ENTRY_TYPE_REVERSAL)->count());
    }

    public function test_outstanding_balance_clears_after_successful_payment(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $readService = app(AdminSupplierSettlementReadService::class);

        $before = $readService->buildPaymentLedgerSummary();
        $outstandingBefore = collect($before['by_currency'])
            ->firstWhere('currency', 'LKR')['outstanding_amount'] ?? 0;
        $this->assertSame(12450.0, (float) $outstandingBefore);

        $this->actingAs($this->makeAdmin())
            ->post($this->paymentRoute($fixture), $this->validPaymentPayload($fixture))
            ->assertSessionHas('success');

        $after = $readService->buildPaymentLedgerSummary();
        $outstandingAfter = collect($after['by_currency'])
            ->firstWhere('currency', 'LKR')['outstanding_amount'] ?? 0;
        $this->assertSame(0.0, (float) $outstandingAfter);
        $this->assertSame(1, (int) $after['payment_record_count']);
    }

    public function test_requires_bank_transfer_confirmation_and_csrf_fields(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $payload = $this->validPaymentPayload($fixture);
        unset($payload['bank_transfer_confirmed']);

        $this->actingAs($this->makeAdmin())
            ->from($this->supplierShowRoute($fixture))
            ->post($this->paymentRoute($fixture), $payload)
            ->assertRedirect($this->supplierShowRoute($fixture))
            ->assertSessionHasErrors('bank_transfer_confirmed');

        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_batches_page_shows_settled_text_without_settle_button_when_fully_paid(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post($this->paymentRoute($fixture), $this->validPaymentPayload($fixture))
            ->assertSessionHas('success');

        $response = $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('status-badge is-settled', false)
            ->assertSee('>Settled<', false)
            ->assertDontSee('id="supplierSettlementBatchSettleButton-'.$fixture['batch']->uuid.'"', false);

        $rowHtml = $this->extractBatchesTableRowHtml($response->getContent(), $fixture['batch']->batch_number);
        $this->assertStringContainsString('Settled', $rowHtml);
        $this->assertStringNotContainsString('>Settle</', $rowHtml);
    }

    public function test_batches_page_shows_settle_button_for_eligible_locked_batch_with_permission(): void
    {
        $fixture = $this->seedLockedPayableFixture();

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('id="supplierSettlementBatchSettleButton-'.$fixture['batch']->uuid.'"', false)
            ->assertSee('id="supplierSettlementBatchSettleModal"', false)
            ->assertDontSee('status-badge is-settled', false);

        $rowHtml = $this->extractBatchesTableRowHtml($response->getContent(), $fixture['batch']->batch_number);
        $this->assertMatchesRegularExpression('/>\s*Settle\s*</', $rowHtml);
    }

    public function test_settle_modal_markup_is_present_without_recording_payment_on_get(): void
    {
        $fixture = $this->seedLockedPayableFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('id="supplierSettlementBatchSettleModal"', false)
            ->assertSee('Confirm Settlement')
            ->assertSee('Cancel')
            ->assertSee('records payment through the existing payment ledger');

        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_cancelling_settle_leaves_no_payment_records(): void
    {
        $fixture = $this->seedLockedPayableFixture();

        // Opening the batches page (modal is client-side only) must not create ledger rows.
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk();

        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertNull($fixture['invoice']->fresh()->effective_payment_id);
    }

    public function test_confirming_batch_settle_records_payment_through_ledger(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), [
                'idempotency_key' => 'batch-settle-one',
                'bank_transfer_confirmed' => '1',
                'bank_reference' => 'BATCH-BNK-1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHas('success');

        $invoice = $fixture['invoice']->fresh();
        $this->assertSame(SupplierSettlementInvoice::PAYMENT_STATUS_PAID, $invoice->payment_status);
        $this->assertNotNull($invoice->effective_payment_id);

        $payment = SupplierPayment::query()->findOrFail($invoice->effective_payment_id);
        $this->assertSame(SupplierPayment::ENTRY_TYPE_PAYMENT, $payment->entry_type);
        $this->assertSame('12450.00', (string) $payment->amount);
        $this->assertSame('BATCH-BNK-1', $payment->bank_reference);
        $this->assertSame($admin->id, (int) $payment->confirmed_by);
        $this->assertSame(1, SupplierPayment::query()->count());

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('status-badge is-settled', false);
    }

    public function test_multi_invoice_batch_settled_only_after_every_required_invoice_is_paid(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $secondSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Second Supplies',
        ]);
        $secondInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0002',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $secondSupplier->id,
            'supplier_company_name_snapshot' => 'Second Supplies',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '500.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);
        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $secondInvoice->id,
            'settlement_date' => '2026-10-12',
            'order_id' => 1002,
            'order_item_id' => 2002,
            'order_number_snapshot' => 'ORD-100200',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $fixture['admin']->id,
            'shipment_id' => 2,
            'tracking_number_snapshot' => 'TRK-2',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 2,
            'product_id' => 2,
            'product_variant_id' => 2,
            'product_name_snapshot' => 'Watch',
            'variant_name_snapshot' => 'Blue',
            'quantity' => 1,
            'unit_cost' => '500.00',
            'line_payable' => '500.00',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        $admin = $this->makeAdmin();

        // Paying only one invoice must not mark the batch Settled.
        $this->actingAs($admin)
            ->post($this->paymentRoute($fixture), $this->validPaymentPayload($fixture))
            ->assertSessionHas('success');

        $partialHtml = $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('id="supplierSettlementBatchSettleButton-'.$fixture['batch']->uuid.'"', false)
            ->getContent();
        $this->assertStringNotContainsString('status-badge is-settled', $this->extractBatchesTableRowHtml(
            $partialHtml,
            $fixture['batch']->batch_number
        ));

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), [
                'idempotency_key' => 'batch-settle-multi',
                'bank_transfer_confirmed' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHas('success');

        $this->assertSame(SupplierSettlementInvoice::PAYMENT_STATUS_PAID, $secondInvoice->fresh()->payment_status);
        $this->assertSame(2, SupplierPayment::query()->where('entry_type', SupplierPayment::ENTRY_TYPE_PAYMENT)->count());

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('id="supplierSettlementBatchSettled-'.$fixture['batch']->uuid.'"', false)
            ->assertDontSee('id="supplierSettlementBatchSettleButton-'.$fixture['batch']->uuid.'"', false);
    }

    public function test_multi_currency_batch_settle_lists_totals_separately_and_rejects_mixed_market_currency(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);
        $myrSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'MYR Supplies',
        ]);
        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0099',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $myrSupplier->id,
            'supplier_company_name_snapshot' => 'MYR Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '820.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('LKR 12,450.00')
            ->assertSee('MYR 820.00')
            ->assertSee('Not eligible');

        $rowHtml = $this->extractBatchesTableRowHtml($response->getContent(), $fixture['batch']->batch_number);
        $this->assertStringContainsString('Not eligible', $rowHtml);
        $this->assertStringNotContainsString('>Settle</', $rowHtml);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), [
                'idempotency_key' => 'batch-settle-fx',
                'bank_transfer_confirmed' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_open_batch_cannot_be_settled_until_locked(): void
    {
        $fixture = $this->seedOpenBatchFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('Lock required')
            ->assertDontSee('id="supplierSettlementBatchSettleButton-'.$fixture['batch']->uuid.'"', false);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), [
                'idempotency_key' => 'batch-settle-open',
                'bank_transfer_confirmed' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_view_permission_alone_cannot_settle_batch(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('Unsettled')
            ->assertDontSee('id="supplierSettlementBatchSettleButton-'.$fixture['batch']->uuid.'"', false);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), [
                'idempotency_key' => 'batch-settle-forbidden',
                'bank_transfer_confirmed' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_duplicate_batch_settle_requests_do_not_create_duplicate_payments(): void
    {
        $fixture = $this->seedLockedPayableFixture();
        $admin = $this->makeAdmin();
        $payload = [
            'idempotency_key' => 'batch-settle-idem',
            'bank_transfer_confirmed' => '1',
            'bank_reference' => 'DUP-1',
        ];

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), $payload)
            ->assertSessionHas('success');

        $firstId = (int) SupplierPayment::query()->value('id');

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), $payload)
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), [
                'idempotency_key' => 'batch-settle-idem-different',
                'bank_transfer_confirmed' => '1',
            ])
            ->assertSessionHas('success');

        $this->assertSame(1, SupplierPayment::query()->count());
        $this->assertSame($firstId, (int) SupplierPayment::query()->value('id'));
    }

    public function test_batch_settle_requires_bank_transfer_confirmation(): void
    {
        $fixture = $this->seedLockedPayableFixture();

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.settle', $fixture['batch']), [
                'idempotency_key' => 'batch-settle-no-confirm',
            ])
            ->assertSessionHasErrors('bank_transfer_confirmed');

        $this->assertSame(0, SupplierPayment::query()->count());
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;

        $permissionService = Mockery::mock(PermissionService::class);
        $permissionService->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $permissionService->shouldReceive('hasAnyPermission')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->intersect($this->allowedPermissions)->isNotEmpty());
        $permissionService->shouldReceive('hasAllPermissions')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->diff($this->allowedPermissions)->isEmpty());

        $this->app->instance(PermissionService::class, $permissionService);
    }

    private function extractBatchesTableRowHtml(string $html, string $batchNumber): string
    {
        $tableStart = strpos($html, 'id="supplierSettlementBatchesTable"');
        $this->assertNotFalse($tableStart, 'Payment batches table was not found.');

        $tableHtml = substr($html, $tableStart);
        $rowMarker = '>'.$batchNumber.'<';
        $rowMarkerPos = strpos($tableHtml, $rowMarker);
        $this->assertNotFalse($rowMarkerPos, "Batch row for {$batchNumber} was not found.");

        $rowStart = strrpos(substr($tableHtml, 0, $rowMarkerPos), '<tr');
        $this->assertNotFalse($rowStart, "Opening <tr> for {$batchNumber} was not found.");

        $rowEndRelative = strpos(substr($tableHtml, $rowStart), '</tr>');
        $this->assertNotFalse($rowEndRelative, "Closing </tr> for {$batchNumber} was not found.");

        return substr($tableHtml, $rowStart, $rowEndRelative + strlen('</tr>'));
    }

    private function stubPayableEligibility(): void
    {
        $eligibility = Mockery::mock(SupplierSettlementPayableEligibilityEvaluator::class);
        $eligibility->shouldReceive('assertLineStillPayable')->andReturnNull();
        $eligibility->shouldReceive('hasInvoiceLine')->andReturn(false);
        $eligibility->shouldReceive('collectPayableCandidates')->andReturn([
            'candidates' => [],
            'exceptions' => [],
        ]);

        $this->app->instance(SupplierSettlementPayableEligibilityEvaluator::class, $eligibility);
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'email' => 'admin-supplier-settlement-pay-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }

    /**
     * @param  array{
     *     batch: SupplierSettlementBatch,
     *     supplier: Company,
     *     invoice: SupplierSettlementInvoice
     * }  $fixture
     */
    private function paymentRoute(array $fixture): string
    {
        return route('settlements.suppliers.batches.suppliers.invoices.payments.record', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);
    }

    /**
     * @param  array{
     *     batch: SupplierSettlementBatch,
     *     supplier: Company
     * }  $fixture
     */
    private function supplierShowRoute(array $fixture): string
    {
        return route('settlements.suppliers.batches.suppliers.show', [
            $fixture['batch'],
            $fixture['supplier'],
        ]);
    }

    /**
     * @param  array{
     *     invoice: SupplierSettlementInvoice,
     *     currencyId: int
     * }  $fixture
     * @return array<string, mixed>
     */
    private function validPaymentPayload(
        array $fixture,
        ?string $idempotencyKey = null,
        ?string $bankReference = null,
    ): array {
        return [
            'amount' => (string) ($fixture['invoice']->net_payable ?? $fixture['invoice']->payable_total),
            'currency_id' => $fixture['currencyId'],
            'idempotency_key' => $idempotencyKey ?? Str::lower((string) Str::ulid()),
            'bank_transfer_confirmed' => '1',
            'bank_reference' => $bankReference,
        ];
    }

    /**
     * @return array{
     *     admin: User,
     *     supplier: Company,
     *     platform: Company,
     *     batch: SupplierSettlementBatch,
     *     invoice: SupplierSettlementInvoice,
     *     currencyId: int,
     *     marketId: int
     * }
     */
    private function seedLockedPayableFixture(
        bool $withDesignations = false,
        string $marketCode = 'LK',
        string $currencyCode = 'LKR',
        string $batchNumber = 'SSB-LK-20261012-01',
        string $invoiceNumber = 'SSI-LK-20261012-0001',
    ): array {
        $fixture = $this->seedOpenBatchFixture(
            marketCode: $marketCode,
            currencyCode: $currencyCode,
            batchNumber: $batchNumber,
            invoiceNumber: $invoiceNumber,
        );

        $fixture['batch']->forceFill([
            'status' => SupplierSettlementBatch::STATUS_LOCKED,
            'locked_by' => $fixture['admin']->id,
            'locked_at' => now(),
        ])->save();

        if ($withDesignations) {
            $this->seedAccountDesignations($fixture);
        }

        return $fixture;
    }

    /**
     * @return array{
     *     admin: User,
     *     supplier: Company,
     *     platform: Company,
     *     batch: SupplierSettlementBatch,
     *     invoice: SupplierSettlementInvoice,
     *     currencyId: int,
     *     marketId: int
     * }
     */
    private function seedOpenBatchFixture(
        string $marketCode = 'LK',
        string $currencyCode = 'LKR',
        string $batchNumber = 'SSB-LK-20261012-01',
        string $invoiceNumber = 'SSI-LK-20261012-0001',
    ): array {
        $admin = $this->makeAdmin();
        $currencyId = (int) DB::table('currencies')->insertGetId(['code' => $currencyCode]);
        $marketId = (int) DB::table('markets')->insertGetId([
            'code' => $marketCode,
            'currency_id' => $currencyId,
        ]);

        $supplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Alpha Supplies '.$currencyCode.' '.$batchNumber,
        ]);
        $platform = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Platform Origin '.$currencyCode.' '.$batchNumber,
        ]);

        $batch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => $batchNumber,
            'market_id' => $marketId,
            'market_code_snapshot' => $marketCode,
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-12',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
        ]);

        $invoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => $invoiceNumber,
            'batch_id' => $batch->id,
            'supplier_company_id' => $supplier->id,
            'supplier_company_name_snapshot' => $supplier->name,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currencyCode,
            'payable_total' => '12450.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $invoice->id,
            'settlement_date' => '2026-10-12',
            'order_id' => 1001,
            'order_item_id' => 2001,
            'order_number_snapshot' => 'ORD-100100',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $admin->id,
            'shipment_id' => 1,
            'tracking_number_snapshot' => 'TRK-1',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 1,
            'product_id' => 1,
            'product_variant_id' => 1,
            'product_name_snapshot' => 'Smart Watch Band',
            'variant_name_snapshot' => 'Black',
            'quantity' => 2,
            'unit_cost' => '6225.00',
            'line_payable' => '12450.00',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currencyCode,
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        return compact('admin', 'supplier', 'platform', 'batch', 'invoice', 'currencyId', 'marketId');
    }

    /**
     * @param  array{
     *     admin: User,
     *     supplier: Company,
     *     platform: Company,
     *     currencyId: int
     * }  $fixture
     */
    private function seedAccountDesignations(array $fixture): void
    {
        $this->seedSupplierRegisteredBankAccountOnly($fixture);

        $originAccountId = (int) DB::table('company_bank_accounts')->insertGetId([
            'company_id' => $fixture['platform']->id,
            'uuid' => (string) Str::uuid(),
            'account_name' => 'Platform Origin',
            'bank_name' => 'Commercial Bank',
            'branch_name' => 'Head Office',
            'bank_code' => '7056',
            'branch_code' => '001',
            'account_number' => '000123456789012',
        ]);

        SupplierSettlementAccountDesignation::query()->create([
            'uuid' => UuidService::generate(),
            'role' => SupplierSettlementAccountDesignation::ROLE_PLATFORM_ORIGIN,
            'company_id' => $fixture['platform']->id,
            'currency_id' => $fixture['currencyId'],
            'company_bank_account_id' => $originAccountId,
            'designated_by' => $fixture['admin']->id,
            'designated_at' => now(),
        ]);
    }

    /**
     * @param  array{
     *     admin: User,
     *     supplier: Company,
     *     currencyId: int
     * }  $fixture
     */
    private function seedSupplierRegisteredBankAccountOnly(array $fixture): void
    {
        DB::table('company_bank_accounts')->insertGetId([
            'company_id' => $fixture['supplier']->id,
            'uuid' => (string) Str::uuid(),
            'account_name' => 'Supplier Beneficiary',
            'bank_name' => 'Commercial Bank',
            'branch_name' => 'Colombo',
            'bank_code' => '7010',
            'branch_code' => '001',
            'account_number' => '000987654321098',
        ]);
    }
}
