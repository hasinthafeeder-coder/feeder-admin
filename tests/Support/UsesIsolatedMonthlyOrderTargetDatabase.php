<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

/**
 * Isolated monthly order-target feature-test database.
 *
 * Uses SQLite :memory: when pdo_sqlite is available. Otherwise uses a dedicated
 * MySQL database. Never targets the shared dropshipping database.
 */
trait UsesIsolatedMonthlyOrderTargetDatabase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_monthly_order_target_test';

    protected function setUpIsolatedMonthlyOrderTargetDatabase(): void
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
            $this->ensureIsolatedMonthlyOrderTargetMysqlDatabaseExists();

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
            'Monthly order-target tests must not target the shared dropshipping database.'
        );

        config([
            'feeder.markets.timezones' => [
                'lk' => 'Asia/Colombo',
                'my' => 'Asia/Kuala_Lumpur',
            ],
        ]);

        Schema::disableForeignKeyConstraints();
        foreach ($this->isolatedMonthlyOrderTargetTableNames() as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        $this->createIsolatedMonthlyOrderTargetSchema();
    }

    private function ensureIsolatedMonthlyOrderTargetMysqlDatabaseExists(): void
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
    private function isolatedMonthlyOrderTargetTableNames(): array
    {
        return [
            'reseller_monthly_order_target_receipts',
            'reseller_monthly_order_target_obligations',
            'courier_receipt_import_rows',
            'courier_receipt_imports',
            'shipments',
            'orders',
            'reseller_market_access',
            'settings',
            'companies',
            'markets',
            'countries',
            'currencies',
            'portals',
            'users',
            'notifications',
            'notification_recipients',
            'notification_deliveries',
            'files',
        ];
    }

    private function createIsolatedMonthlyOrderTargetSchema(): void
    {
        Schema::create('portals', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable()->unique();
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable()->unique();
            $table->string('iso_code', 3);
            $table->string('name')->nullable();
            $table->string('symbol')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable()->unique();
            $table->string('name');
            $table->string('iso2', 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('markets', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable()->unique();
            $table->string('code');
            $table->string('name');
            $table->unsignedBigInteger('country_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedTinyInteger('market_number')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('status')->nullable();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('portal_id');
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('status');
            $table->string('suspension_reason', 64)->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->unsignedBigInteger('suspended_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('reseller_market_access', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('market_id');
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 36)->unique();
            $table->string('key');
            $table->unsignedBigInteger('market_id')->nullable();
            $table->string('group')->nullable();
            $table->text('description')->nullable();
            $table->text('value')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->unsignedBigInteger('reseller_company_id')->nullable();
            $table->unsignedBigInteger('market_id')->nullable();
            $table->string('status');
            $table->string('order_number')->nullable();
            $table->timestamps();
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('courier_service_id');
            $table->string('tracking_number')->nullable();
            $table->timestamps();
        });

        Schema::create('courier_receipt_imports', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('courier_service_id');
            $table->string('status');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('courier_receipt_import_rows', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable()->unique();
            $table->unsignedBigInteger('courier_receipt_import_id');
            $table->unsignedBigInteger('matched_order_id')->nullable();
            $table->unsignedBigInteger('matched_shipment_id')->nullable();
            $table->string('normalized_tracking_number')->nullable();
            $table->string('match_result')->nullable();
            $table->timestamps();
        });

        Schema::create('reseller_monthly_order_target_obligations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('reseller_company_id');
            $table->unsignedBigInteger('reseller_owner_user_id')->nullable();
            $table->unsignedBigInteger('market_id');
            $table->string('market_code_snapshot', 10);
            $table->string('timezone_snapshot', 64);
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->unsignedInteger('target_count_snapshot');
            $table->unsignedInteger('eligible_order_count')->default(0);
            $table->decimal('fine_amount_snapshot', 15, 2);
            $table->unsignedBigInteger('currency_id');
            $table->string('currency_code_snapshot', 3);
            $table->boolean('enforcement_enabled_snapshot')->default(true);
            $table->string('status', 30);
            $table->boolean('target_met')->default(false);
            $table->boolean('suspension_applied')->default(false);
            $table->timestamp('suspension_applied_at')->nullable();
            $table->timestamp('auto_suspend_suppressed_at')->nullable();
            $table->unsignedBigInteger('auto_suspend_suppressed_by')->nullable();
            $table->string('auto_suspend_suppressed_reason', 255)->nullable();
            $table->timestamp('evaluated_at')->nullable();
            $table->timestamp('notification_sent_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->timestamps();
            $table->unique(['reseller_company_id', 'market_id', 'period_year', 'period_month'], 'rmoto_unique');
        });

        Schema::create('reseller_monthly_order_target_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('obligation_id');
            $table->string('file_uuid', 10);
            $table->string('original_name', 255)->nullable();
            $table->string('review_status', 30);
            $table->unsignedBigInteger('submitted_by');
            $table->timestamp('submitted_at');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_remark')->nullable();
            $table->unsignedBigInteger('replaces_receipt_id')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('type')->nullable();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->string('source_event_key')->nullable()->unique();
            $table->timestamps();
        });
    }
}
