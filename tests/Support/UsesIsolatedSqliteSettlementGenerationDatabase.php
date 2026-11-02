<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extends the Admin settlement UI isolated schema with order/courier tables
 * required for manual settlement preview and generation feature tests.
 */
trait UsesIsolatedSqliteSettlementGenerationDatabase
{
    use UsesIsolatedSqliteSettlementUiDatabase;

    protected function setUpIsolatedSqliteSettlementGenerationDatabase(): void
    {
        $this->setUpIsolatedSqliteSettlementUiDatabase();

        Schema::disableForeignKeyConstraints();
        foreach ($this->isolatedSettlementGenerationTableNames() as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        $this->extendIsolatedSettlementGenerationSchema();
    }

    /**
     * @return list<string>
     */
    private function isolatedSettlementGenerationTableNames(): array
    {
        return [
            'courier_receipt_import_rows',
            'courier_receipt_imports',
            'courier_services',
            'shipments',
            'order_items',
            'orders',
            'product_variants',
            'products',
        ];
    }

    protected function extendIsolatedSettlementGenerationSchema(): void
    {
        Schema::table('markets', function (Blueprint $table) {
            $table->unsignedTinyInteger('market_number')->nullable();
            $table->boolean('is_active')->default(true);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('market_id')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('name')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('market_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('order_number')->nullable();
            $table->string('status', 30)->nullable();
            $table->string('currency_code_snapshot', 3)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('product_name_snapshot')->nullable();
            $table->string('variant_name_snapshot')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('unit_cost_snapshot', 40)->nullable();
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('courier_service_id')->nullable();
            $table->string('tracking_number')->nullable();
        });

        Schema::create('courier_services', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('courier_receipt_imports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('courier_service_id')->nullable();
            $table->string('status', 30)->nullable();
            $table->timestamp('confirmed_at')->nullable();
        });

        Schema::create('courier_receipt_import_rows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('courier_receipt_import_id')->nullable();
            $table->string('normalized_tracking_number')->nullable();
            $table->string('match_result', 40)->nullable();
            $table->unsignedBigInteger('matched_order_id')->nullable();
            $table->unsignedBigInteger('matched_shipment_id')->nullable();
            $table->unsignedBigInteger('matched_supplier_id')->nullable();
        });

        Schema::table('supplier_settlement_invoice_lines', function (Blueprint $table) {
            $table->unique('order_item_id', 'ssil_order_item_unique');
        });
    }
}
