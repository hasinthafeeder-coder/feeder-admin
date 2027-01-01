<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

/**
 * Isolated introducer-bonus feature-test database.
 *
 * Uses SQLite :memory: when pdo_sqlite is available. Otherwise uses a dedicated
 * MySQL database. Never targets the shared dropshipping database.
 */
trait UsesIsolatedSqliteIntroducerBonusDatabase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_introducer_bonus_test';

    protected function setUpIsolatedSqliteIntroducerBonusDatabase(): void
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
            $this->ensureIsolatedIntroducerBonusMysqlDatabaseExists();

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
            'Introducer bonus tests must not target the shared dropshipping database.'
        );

        Schema::disableForeignKeyConstraints();
        foreach ($this->isolatedIntroducerBonusTableNames() as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        $this->createIsolatedIntroducerBonusSchema();
    }

    private function ensureIsolatedIntroducerBonusMysqlDatabaseExists(): void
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
    private function isolatedIntroducerBonusTableNames(): array
    {
        return [
            'introducer_bonus_events',
            'introducer_bonus_payments',
            'introducer_bonus_lines',
            'introducer_bonus_monthly_batches',
            'reseller_monthly_order_target_receipts',
            'reseller_monthly_order_target_obligations',
            'reseller_earning_obligations',
            'reseller_settlement_batches',
            'supplier_settlement_batches',
            'courier_receipt_import_rows',
            'courier_receipt_imports',
            'shipments',
            'courier_services',
            'orders',
            'referral_relationships',
            'referral_codes',
            'reseller_supplier_assignments',
            'reseller_market_access',
            'company_bank_accounts',
            'company_addresses',
            'settings',
            'user_profiles',
            'companies',
            'countries',
            'markets',
            'currencies',
            'portals',
            'users',
        ];
    }

    private function createIsolatedIntroducerBonusSchema(): void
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
            $table->boolean('is_master_reseller')->default(false);
            $table->boolean('introducer_bonus_target_exception')->default(false);
            $table->unsignedBigInteger('introducer_bonus_target_exception_updated_by')->nullable();
            $table->timestamp('introducer_bonus_target_exception_updated_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('nic')->nullable();
            $table->string('address')->nullable();
            $table->string('profile_photo')->nullable();
            $table->timestamps();
        });

        Schema::create('portals', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('iso_code', 3)->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('markets', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('code', 10)->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->unsignedBigInteger('country_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedTinyInteger('market_number')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('registration_number')->nullable();
            $table->string('logo_uuid')->nullable();
            $table->unsignedBigInteger('portal_id')->nullable();
            $table->unsignedBigInteger('home_country_id')->nullable();
            $table->unsignedBigInteger('operation_market_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('company_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('address')->nullable();
            $table->timestamps();
        });

        Schema::create('company_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 36)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->timestamps();
        });

        Schema::create('reseller_market_access', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 36)->nullable();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('market_id');
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamps();
        });

        Schema::create('reseller_supplier_assignments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 36)->nullable();
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('key');
            $table->unsignedBigInteger('market_id')->nullable();
            $table->string('group')->nullable();
            $table->text('value')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['key', 'market_id']);
        });

        Schema::create('referral_codes', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('code', 20)->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('activated_by_user_id')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->unsignedBigInteger('last_changed_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('referral_relationships', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('parent_user_id');
            $table->unsignedBigInteger('child_user_id')->unique();
            $table->unsignedBigInteger('source_referral_code_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->unsignedBigInteger('market_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('order_number')->nullable();
            $table->string('status', 30)->nullable();
            $table->string('currency_code_snapshot', 3)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('courier_services', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('courier_service_id')->nullable();
            $table->string('tracking_number')->nullable();
        });

        Schema::create('courier_receipt_imports', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('courier_service_id')->nullable();
            $table->string('status', 30)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('courier_receipt_import_rows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('courier_receipt_import_id')->nullable();
            $table->string('normalized_tracking_number')->nullable();
            $table->string('match_result', 40)->nullable();
            $table->unsignedBigInteger('matched_order_id')->nullable();
            $table->unsignedBigInteger('matched_shipment_id')->nullable();
            $table->timestamps();
        });

        Schema::create('introducer_bonus_monthly_batches', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('batch_number', 40)->unique();
            $table->unsignedBigInteger('market_id');
            $table->string('market_code_snapshot', 10);
            $table->string('timezone_snapshot', 64);
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->decimal('bonus_rate_snapshot', 15, 2);
            $table->decimal('payable_total', 15, 2);
            $table->unsignedInteger('line_count');
            $table->string('status', 20);
            $table->string('generation_source', 20);
            $table->unsignedBigInteger('generated_by');
            $table->timestamp('generated_at')->nullable();
            $table->unsignedBigInteger('rebuilt_by')->nullable();
            $table->timestamp('rebuilt_at')->nullable();
            $table->unsignedInteger('rebuild_count')->default(0);
            $table->timestamps();
            $table->unique(['market_id', 'period_year', 'period_month'], 'ibm_batch_market_period_unique');
        });

        Schema::create('introducer_bonus_lines', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('introducer_user_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('referral_relationship_id');
            $table->date('business_date');
            $table->unsignedBigInteger('courier_receipt_import_id');
            $table->unsignedBigInteger('courier_receipt_import_row_id');
            $table->decimal('bonus_rate_snapshot', 15, 2);
            $table->decimal('amount', 15, 2);
            $table->string('currency_code_snapshot', 3);
            $table->string('order_number_snapshot')->nullable();
            $table->timestamps();
            $table->unique('order_id', 'ibl_order_unique');
        });

        Schema::create('introducer_bonus_payments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('batch_id');
            $table->decimal('amount', 15, 2);
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->date('paid_on');
            $table->string('reference', 100);
            $table->unsignedBigInteger('recorded_by');
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();
            $table->unique('batch_id', 'ibp_batch_unique');
        });

        Schema::create('introducer_bonus_events', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('event_type', 40);
            $table->unsignedBigInteger('batch_id')->nullable();
            $table->unsignedBigInteger('subject_user_id')->nullable();
            $table->unsignedBigInteger('actor_user_id');
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_settlement_batches', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('reseller_settlement_batches', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('reseller_earning_obligations', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('reseller_monthly_order_target_obligations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->unsignedBigInteger('reseller_company_id');
            $table->unsignedBigInteger('market_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->unsignedSmallInteger('period_year')->nullable();
            $table->unsignedTinyInteger('period_month')->nullable();
            $table->string('status', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('reseller_monthly_order_target_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('obligation_id');
            $table->timestamps();
        });
    }
}
