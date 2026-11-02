<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

/**
 * Isolated reseller settlement feature-test database helper.
 *
 * Prefer SQLite :memory:; never targets the shared dropshipping database.
 */
trait UsesIsolatedSqliteResellerSettlementDatabase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_reseller_settlement_test';

    protected function setUpIsolatedSqliteResellerSettlementDatabase(): void
    {
        if (extension_loaded('pdo_sqlite')) {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'database.connections.sqlite.prefix' => '',
            ]);
            DB::purge('sqlite');
            DB::reconnect('sqlite');
        } else {
            $this->ensureIsolatedMysqlDatabaseExists();

            config([
                'database.default' => 'mysql',
                'database.connections.mysql.url' => null,
                'database.connections.mysql.host' => env('DB_HOST', '127.0.0.1'),
                'database.connections.mysql.port' => env('DB_PORT', '3306'),
                'database.connections.mysql.database' => self::ISOLATED_MYSQL_DATABASE,
                'database.connections.mysql.username' => env('DB_USERNAME', 'root'),
                'database.connections.mysql.password' => env('DB_PASSWORD', 'admin'),
            ]);
            DB::purge('mysql');
            DB::reconnect('mysql');
        }

        $default = (string) config('database.default');
        $database = (string) config("database.connections.{$default}.database");

        $this->assertNotSame(
            'dropshipping',
            $database,
            'Reseller settlement tests must not target the shared dropshipping database.'
        );

        Schema::disableForeignKeyConstraints();
        foreach ($this->isolatedResellerSettlementTableNames() as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        $this->createIsolatedResellerSettlementSchema();
    }

    private function ensureIsolatedMysqlDatabaseExists(): void
    {
        $host = (string) env('DB_HOST', '127.0.0.1');
        $port = (string) env('DB_PORT', '3306');
        $username = (string) env('DB_USERNAME', 'root');
        $password = (string) env('DB_PASSWORD', 'admin');

        $pdo = new PDO(
            "mysql:host={$host};port={$port}",
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $database = self::ISOLATED_MYSQL_DATABASE;
        $pdo->exec(
            "CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    /**
     * @return list<string>
     */
    private function isolatedResellerSettlementTableNames(): array
    {
        return [
            'reseller_settlement_deduction_lines',
            'reseller_settlement_invoice_offsets',
            'reseller_payments',
            'reseller_settlement_review_items',
            'reseller_settlement_debt_allocations',
            'reseller_settlement_invoice_lines',
            'reseller_settlement_invoices',
            'reseller_settlement_batches',
            'reseller_earning_obligations',
            'reseller_debt_obligations',
            'orders',
            'user_profiles',
            'settings',
            'markets',
            'currencies',
            'companies',
            'users',
        ];
    }

    protected function createIsolatedResellerSettlementSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('name', 200)->nullable();
            $table->unsignedBigInteger('portal_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 3)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('markets', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 36)->nullable();
            $table->string('code', 10)->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('key');
            $table->unsignedBigInteger('market_id')->nullable();
            $table->string('group')->default('system');
            $table->text('value')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['key', 'market_id']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('order_number')->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->unsignedBigInteger('market_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('status')->nullable();
            $table->string('order_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('reseller_earning_obligations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('obligation_number', 40)->unique();
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('reseller_company_id')->nullable();
            $table->unsignedBigInteger('order_id')->unique();
            $table->unsignedBigInteger('market_id');
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->date('business_date');
            $table->decimal('cod_amount_snapshot', 15, 2);
            $table->decimal('supplier_cost_snapshot', 15, 2)->nullable();
            $table->decimal('service_charge_snapshot', 15, 2);
            $table->decimal('courier_charge_snapshot', 15, 2);
            $table->decimal('company_commission_snapshot', 15, 2);
            $table->decimal('gross_reseller_profit', 15, 2);
            $table->unsignedBigInteger('courier_receipt_import_id')->nullable();
            $table->unsignedBigInteger('courier_receipt_import_row_id')->nullable();
            $table->string('source_type', 40);
            $table->string('source_idempotency_key', 80)->unique();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
        });

        Schema::create('reseller_debt_obligations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('obligation_number', 40)->unique();
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('reseller_company_id')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('market_id');
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->string('obligation_type', 30);
            $table->string('return_reason', 30)->nullable();
            $table->string('fine_condition', 30)->nullable();
            $table->decimal('original_amount', 15, 2);
            $table->decimal('outstanding_amount', 15, 2);
            $table->date('effective_date');
            $table->string('source_type', 40);
            $table->string('source_idempotency_key', 80)->unique();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();

            $table->unique(['obligation_type', 'order_id'], 'rdo_type_order_unique');
        });

        Schema::create('reseller_settlement_batches', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('batch_number', 40)->unique();
            $table->unsignedBigInteger('market_id');
            $table->string('market_code_snapshot', 10);
            $table->string('timezone_snapshot', 64);
            $table->date('settlement_date');
            $table->string('kind', 20);
            $table->string('report_type', 20)->default('COMBINED');
            $table->unsignedSmallInteger('sequence');
            $table->string('status', 20);
            $table->string('generation_source', 20);
            $table->unsignedBigInteger('generated_by');
            $table->timestamp('generated_at');
            $table->unsignedBigInteger('locked_by')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('close_reason')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unique(
                ['market_id', 'settlement_date', 'kind', 'sequence', 'report_type'],
                'rsb_market_date_kind_seq_type_unique'
            );
        });

        Schema::create('reseller_settlement_deduction_lines', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('debt_obligation_id')->unique();
            $table->string('debt_obligation_number_snapshot', 40);
            $table->string('obligation_type_snapshot', 30);
            $table->string('return_reason_snapshot', 30)->nullable();
            $table->string('fine_condition_snapshot', 30)->nullable();
            $table->unsignedBigInteger('reseller_id');
            $table->string('reseller_name_snapshot', 200);
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('order_number_snapshot')->nullable();
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('original_amount_snapshot', 15, 2);
            $table->decimal('outstanding_amount_snapshot', 15, 2);
            $table->date('effective_date_snapshot');
            $table->timestamps();
        });

        Schema::create('reseller_settlement_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('invoice_number', 40)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('reseller_company_id')->nullable();
            $table->string('reseller_name_snapshot', 200);
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('gross_earnings_total', 15, 2);
            $table->decimal('debt_deduction_total', 15, 2);
            $table->decimal('adjustment_total', 15, 2)->default(0);
            $table->decimal('transfer_fee_amount', 15, 2)->default(0);
            $table->string('transfer_fee_currency_code_snapshot', 3)->nullable();
            $table->string('transfer_fee_status', 40)->default('transfer_fee_not_configured');
            $table->decimal('previous_invoice_offset_total', 15, 2)->default(0);
            $table->decimal('net_payable', 15, 2);
            $table->decimal('amount_paid', 15, 2)->default(0);
            $table->decimal('offset_applied_total', 15, 2)->default(0);
            $table->decimal('outstanding_balance', 15, 2);
            $table->string('payment_status', 20);
            $table->string('instruction_status', 20);
            $table->unsignedBigInteger('effective_payment_id')->nullable();
            $table->timestamp('issued_at');
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unique(
                ['batch_id', 'reseller_id', 'currency_id'],
                'rsi_batch_reseller_currency_unique'
            );
        });

        Schema::create('reseller_settlement_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('earning_obligation_id')->unique();
            $table->date('settlement_date');
            $table->unsignedBigInteger('order_id');
            $table->string('order_number_snapshot');
            $table->string('obligation_number_snapshot', 40);
            $table->date('business_date_snapshot');
            $table->decimal('cod_amount_snapshot', 15, 2);
            $table->decimal('service_charge_snapshot', 15, 2);
            $table->decimal('courier_charge_snapshot', 15, 2);
            $table->decimal('company_commission_snapshot', 15, 2);
            $table->decimal('gross_reseller_profit', 15, 2);
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->string('line_payment_status', 20);
            $table->timestamps();
        });

        Schema::create('reseller_settlement_debt_allocations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('debt_obligation_id');
            $table->string('debt_obligation_number_snapshot', 40);
            $table->string('obligation_type_snapshot', 30);
            $table->string('return_reason_snapshot', 30)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('order_number_snapshot')->nullable();
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('allocated_amount', 15, 2);
            $table->decimal('debt_outstanding_before', 15, 2);
            $table->decimal('debt_outstanding_after', 15, 2);
            $table->unsignedInteger('allocation_sequence');
            $table->timestamps();
        });

        Schema::create('reseller_settlement_review_items', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('earning_obligation_id');
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('order_id');
            $table->string('order_number_snapshot');
            $table->string('obligation_number_snapshot', 40);
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('gross_reseller_profit', 15, 2);
            $table->string('review_reason', 40);
            $table->string('status', 20);
            $table->timestamps();

            $table->unique(
                ['batch_id', 'earning_obligation_id'],
                'rsri_batch_earning_unique'
            );
        });

        Schema::create('reseller_settlement_invoice_offsets', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('source_invoice_id');
            $table->unsignedBigInteger('source_batch_id');
            $table->unsignedBigInteger('target_invoice_id');
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('market_id');
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('allocated_amount', 15, 2);
            $table->decimal('target_outstanding_before', 15, 2);
            $table->decimal('target_outstanding_after', 15, 2);
            $table->decimal('target_offset_applied_before', 15, 2);
            $table->decimal('target_offset_applied_after', 15, 2);
            $table->unsignedInteger('allocation_sequence');
            $table->timestamps();

            $table->unique(['source_invoice_id', 'target_invoice_id'], 'rsio_source_target_unique');
            $table->unique(['source_batch_id', 'target_invoice_id'], 'rsio_batch_target_unique');
        });

        Schema::create('reseller_payments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('payment_number', 40)->unique();
            $table->string('entry_type', 20);
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('reseller_company_id')->nullable();
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('amount', 15, 2);
            $table->string('payment_reference', 100)->nullable();
            $table->unsignedBigInteger('confirmed_by');
            $table->timestamp('confirmed_at');
            $table->unsignedBigInteger('reverses_payment_id')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();
        });
    }
}
