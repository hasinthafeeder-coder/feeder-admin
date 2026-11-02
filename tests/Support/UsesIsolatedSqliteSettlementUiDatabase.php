<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

/**
 * Isolated settlement UI feature-test database helper.
 *
 * Prefer SQLite :memory: when pdo_sqlite is available; otherwise use a dedicated
 * MySQL database. Never targets the shared dropshipping database.
 */
trait UsesIsolatedSqliteSettlementUiDatabase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_settlement_ui_test';

    protected function setUpIsolatedSqliteSettlementUiDatabase(): void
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
            'Settlement UI tests must not target the shared dropshipping database.'
        );

        if ($default === 'sqlite') {
            $this->assertSame(':memory:', $database);
        } else {
            $this->assertSame(self::ISOLATED_MYSQL_DATABASE, $database);
        }

        Schema::disableForeignKeyConstraints();
        foreach ($this->isolatedSettlementUiTableNames() as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        $this->createIsolatedSettlementUiSchema();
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
    private function isolatedSettlementUiTableNames(): array
    {
        return [
            'supplier_payments',
            'supplier_settlement_bank_export_exceptions',
            'supplier_settlement_bank_export_lines',
            'supplier_settlement_bank_exports',
            'supplier_settlement_returned_references',
            'supplier_settlement_invoice_lines',
            'supplier_settlement_invoices',
            'supplier_settlement_batches',
            'supplier_settlement_account_designations',
            'company_bank_accounts',
            // Generation-test tables may linger on the shared MySQL isolate.
            'courier_receipt_import_rows',
            'courier_receipt_imports',
            'courier_services',
            'shipments',
            'order_items',
            'orders',
            'product_variants',
            'products',
            'user_profiles',
            'settings',
            'markets',
            'currencies',
            'companies',
            'users',
        ];
    }

    protected function createIsolatedSettlementUiSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('company_id')->nullable();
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
            $table->string('code', 10)->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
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

        Schema::create('supplier_settlement_batches', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('batch_number', 40)->unique();
            $table->unsignedBigInteger('market_id');
            $table->string('market_code_snapshot', 10);
            $table->string('timezone_snapshot', 64);
            $table->date('settlement_date');
            $table->string('kind', 20);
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
        });

        Schema::create('supplier_settlement_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('invoice_number', 40)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('supplier_company_id');
            $table->string('supplier_company_name_snapshot', 200);
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('payable_total', 15, 2);
            $table->decimal('transfer_fee_amount', 15, 2)->default(0);
            $table->string('transfer_fee_currency_code_snapshot', 3)->nullable();
            $table->string('transfer_fee_status', 40)->default('transfer_fee_not_configured');
            $table->decimal('net_payable', 15, 2)->default(0);
            $table->string('payment_status', 20);
            $table->string('instruction_status', 20);
            $table->unsignedBigInteger('effective_payment_id')->nullable();
            $table->timestamp('issued_at');
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_settlement_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('invoice_id');
            $table->date('settlement_date');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id');
            $table->string('order_number_snapshot');
            $table->string('order_status_snapshot', 30);
            $table->unsignedBigInteger('supplier_user_id');
            $table->unsignedBigInteger('shipment_id');
            $table->string('tracking_number_snapshot');
            $table->unsignedBigInteger('courier_service_id');
            $table->unsignedBigInteger('courier_receipt_import_id');
            $table->unsignedBigInteger('courier_receipt_import_row_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('product_name_snapshot');
            $table->string('variant_name_snapshot');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 15, 2);
            $table->decimal('line_payable', 15, 2);
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->string('line_payment_status', 20);
            $table->timestamps();
        });

        Schema::create('supplier_settlement_returned_references', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('supplier_company_id');
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id');
            $table->string('order_number_snapshot');
            $table->string('order_status_snapshot', 30);
            $table->unsignedBigInteger('supplier_user_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('product_name_snapshot');
            $table->string('variant_name_snapshot');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 15, 2);
            $table->decimal('display_payable', 15, 2);
            $table->date('returned_at_business_date');
            $table->string('source', 40);
            $table->unsignedBigInteger('prior_payable_invoice_id')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_settlement_bank_exports', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->string('purpose', 20);
            $table->unsignedInteger('attempt_number');
            $table->unsignedInteger('ready_version')->nullable();
            $table->string('status', 20);
            $table->date('value_date');
            $table->boolean('value_date_overridden')->default(false);
            $table->unsignedBigInteger('value_date_overridden_by')->nullable();
            $table->text('value_date_override_reason')->nullable();
            $table->string('file_uuid', 10)->nullable();
            $table->char('content_sha256', 64)->nullable();
            $table->unsignedBigInteger('byte_size')->nullable();
            $table->string('original_filename', 255)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->unsignedBigInteger('superseded_by_user_id')->nullable();
            $table->text('supersede_reason')->nullable();
            $table->string('previous_file_disposition', 30)->nullable();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('first_downloaded_at')->nullable();
            $table->unsignedBigInteger('first_downloaded_by')->nullable();
            $table->timestamp('last_downloaded_at')->nullable();
            $table->unsignedBigInteger('last_downloaded_by')->nullable();
            $table->unsignedBigInteger('generated_by');
            $table->timestamp('generated_at');
            $table->timestamps();
        });

        Schema::create('supplier_settlement_bank_export_lines', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('bank_export_id');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('supplier_company_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('currency_code_snapshot', 3)->nullable();
            $table->unsignedBigInteger('origin_company_bank_account_id')->nullable();
            $table->unsignedBigInteger('beneficiary_company_bank_account_id')->nullable();
            $table->string('origin_account_number', 15)->nullable();
            $table->string('origin_account_name', 150)->nullable();
            $table->string('value_date_text', 20)->nullable();
            $table->string('beneficiary_bank_code', 30)->nullable();
            $table->string('beneficiary_branch_code', 30)->nullable();
            $table->string('beneficiary_account_number', 40)->nullable();
            $table->string('beneficiary_account_name', 150)->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('particulars', 255)->nullable();
            $table->string('reference_text', 255)->nullable();
            $table->unsignedInteger('row_number')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_settlement_bank_export_exceptions', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->unsignedBigInteger('bank_export_id');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('supplier_company_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('reason_code')->nullable();
            $table->string('reason_detail')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_settlement_account_designations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('role', 40)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->unsignedBigInteger('company_bank_account_id')->nullable();
            $table->unsignedBigInteger('designated_by')->nullable();
            $table->timestamp('designated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('company_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('uuid', 36)->nullable();
            $table->string('account_name', 150)->nullable();
            $table->string('bank_name', 150)->nullable();
            $table->string('branch_name', 150)->nullable();
            $table->string('bank_code', 30)->nullable();
            $table->string('branch_code', 30)->nullable();
            $table->string('account_number')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('payment_number', 40)->nullable()->unique();
            $table->string('entry_type', 20)->nullable();
            $table->unsignedBigInteger('supplier_company_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('currency_code_snapshot', 3)->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('bank_reference')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('reverses_payment_id')->nullable();
            $table->unsignedBigInteger('bank_export_line_id')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();
        });
    }
}
