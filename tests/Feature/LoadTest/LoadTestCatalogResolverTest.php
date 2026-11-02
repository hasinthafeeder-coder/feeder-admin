<?php

namespace Tests\Feature\LoadTest;

use App\Services\LoadTest\LoadTestCatalogResolver;
use App\Services\LoadTest\LoadTestOrderPlan;
use RuntimeException;
use Tests\TestCase;

/**
 * In-memory catalog binding. These tests do not open the shared database.
 */
class LoadTestCatalogResolverTest extends TestCase
{
    public function test_shared_fardar_stock_is_reserved_before_sequence_9921_moves_to_royal(): void
    {
        $plan = new LoadTestOrderPlan;
        $specs = $plan->specs('oct2026a');
        $bound = $this->resolver()->bindSpecs($specs, $this->overlapPools(), $this->overlapEntries(), [
            1 => 1500,
            2 => 1500,
            3 => 2140,
            4 => 2140,
            5 => 4000,
        ]);

        $target = $this->sequence($bound['specs'], 9921);
        $this->assertSame('ROYAL', $target['courier']);
        $this->assertSame('LTRA2ACB468009921', $target['tracking_number']);
        $this->assertSame(35, $target['supplier_id']);
        $this->assertContains($target['variant_ids'][0], [1, 2]);
        $this->assertSame(53, $bound['courier_retargets']);

        $firstFardar = null;
        foreach ($specs as $spec) {
            if ($spec['courier'] === 'FARDAR' && $plan->consumesStock($spec)) {
                $firstFardar = $this->sequence($bound['specs'], (int) $spec['sequence']);
                break;
            }
        }
        $this->assertSame('FARDAR', $firstFardar['courier']);
        $this->assertSame(39, $firstFardar['supplier_id']);

        $used = [];
        foreach ($bound['specs'] as $spec) {
            if (! $plan->consumesStock($spec)) {
                continue;
            }
            foreach ($spec['variant_ids'] as $variantId) {
                $used[$variantId] = ($used[$variantId] ?? 0) + (int) $spec['quantity'];
            }
        }

        $this->assertSame(4280, ($used[3] ?? 0) + ($used[4] ?? 0));
        $this->assertSame(2220, ($used[1] ?? 0) + ($used[2] ?? 0));
        $this->assertSame(1720, $used[5] ?? 0);
        $this->assertLessThanOrEqual(1500, $used[1] ?? 0);
        $this->assertLessThanOrEqual(1500, $used[2] ?? 0);
        $this->assertLessThanOrEqual(2140, $used[3] ?? 0);
        $this->assertLessThanOrEqual(2140, $used[4] ?? 0);
    }

    public function test_selection_uses_the_reserved_balance_rather_than_the_initial_stock(): void
    {
        $plan = new LoadTestOrderPlan;
        $specs = [
            $this->order(1, 'FARDAR'),
            $this->order(2, 'TRANSEXPRESS'),
            $this->order(3, 'FARDAR', false),
            $this->order(4, 'FARDAR'),
        ];

        $bound = $this->resolver()->bindSpecs($specs, $this->overlapPools(), $this->overlapEntries(), [
            1 => 5,
            2 => 5,
            3 => 1,
            4 => 1,
            5 => 5,
        ]);

        $this->assertSame('FARDAR', $bound['specs'][0]['courier']);
        $this->assertSame(39, $bound['specs'][0]['supplier_id']);
        $this->assertSame('TRANSEXPRESS', $bound['specs'][1]['courier']);
        $this->assertSame(39, $bound['specs'][1]['supplier_id']);
        $this->assertSame('FARDAR', $bound['specs'][2]['courier']);
        $this->assertSame('ROYAL', $bound['specs'][3]['courier']);
        $this->assertSame('LTRA2ACB468000004', $bound['specs'][3]['tracking_number']);
        $this->assertSame(35, $bound['specs'][3]['supplier_id']);
        $this->assertSame(1, $bound['courier_retargets']);
        $this->assertTrue($plan->consumesStock($specs[3]));
        $this->assertFalse($plan->consumesStock($specs[2]));
    }

    public function test_two_line_order_reserves_each_variant_before_the_next_order(): void
    {
        $specs = [
            $this->order(10, 'FARDAR', true, 2),
            $this->order(11, 'FARDAR'),
        ];

        $bound = $this->resolver()->bindSpecs($specs, $this->overlapPools(), $this->overlapEntries(), [
            1 => 5,
            2 => 5,
            3 => 1,
            4 => 1,
            5 => 5,
        ]);

        $this->assertSame([3, 4], $bound['specs'][0]['variant_ids']);
        $this->assertSame('ROYAL', $bound['specs'][1]['courier']);
        $this->assertSame(35, $bound['specs'][1]['supplier_id']);
    }

    public function test_fallback_still_refuses_a_low_cost_variant_for_negative_gross(): void
    {
        $specs = [
            $this->order(20, 'FARDAR', true, 1, 'negative_gross'),
        ];
        $entries = $this->overlapEntries();
        $entries[1]['cost'] = 5.0;
        $entries[2]['cost'] = 5.0;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('order sequence 20');

        $this->resolver()->bindSpecs($specs, $this->overlapPools(), $entries, [
            1 => 10,
            2 => 10,
            3 => 0,
            4 => 0,
            5 => 10,
        ]);
    }

    public function test_non_negative_gross_never_binds_a_zero_selling_price_variant(): void
    {
        $entries = $this->overlapEntries();
        foreach (array_keys($entries) as $variantId) {
            $entries[$variantId]['selling_price'] = 0.0;
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No lk variant with enough stock and a FARDAR courier account for order sequence 40.');

        $this->resolver()->bindSpecs(
            [$this->order(40, 'FARDAR')],
            $this->overlapPools(),
            $entries,
            [1 => 10, 2 => 10, 3 => 10, 4 => 10, 5 => 10],
        );
    }

    public function test_non_negative_gross_skips_zero_price_and_uses_positive_price_fallback(): void
    {
        $entries = $this->overlapEntries();
        $entries[3]['selling_price'] = 0.0;
        $entries[4]['selling_price'] = 0.0;

        $bound = $this->resolver()->bindSpecs(
            [$this->order(42, 'FARDAR')],
            $this->overlapPools(),
            $entries,
            [1 => 10, 2 => 10, 3 => 10, 4 => 10, 5 => 10],
        );

        $this->assertSame('ROYAL', $bound['specs'][0]['courier']);
        $this->assertSame(35, $bound['specs'][0]['supplier_id']);
        $this->assertContains($bound['specs'][0]['variant_ids'][0], [1, 2]);
        $this->assertNull($bound['specs'][0]['selling_price']);
        $this->assertSame(1, $bound['courier_retargets']);
    }

    public function test_negative_gross_keeps_low_selling_price_override_and_allows_zero_catalog_price(): void
    {
        $entries = $this->overlapEntries();
        $entries[3]['selling_price'] = 0.0;
        $entries[4]['selling_price'] = 0.0;

        $bound = $this->resolver()->bindSpecs(
            [$this->order(41, 'FARDAR', true, 1, 'negative_gross')],
            $this->overlapPools(),
            $entries,
            [1 => 10, 2 => 10, 3 => 10, 4 => 10, 5 => 10],
        );

        $this->assertSame(39, $bound['specs'][0]['supplier_id']);
        $this->assertSame([3], $bound['specs'][0]['variant_ids']);
        $this->assertSame(1.0, $bound['specs'][0]['selling_price']);
    }

    public function test_exhausted_catalog_still_fails_instead_of_inventing_stock(): void
    {
        $specs = [
            $this->order(9921, 'FARDAR'),
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No lk variant with enough stock and a FARDAR courier account for order sequence 9921.');

        $this->resolver()->bindSpecs($specs, $this->overlapPools(), $this->overlapEntries(), [
            1 => 0,
            2 => 0,
            3 => 0,
            4 => 0,
            5 => 10,
        ]);
    }

    public function test_inactive_supplier_in_the_planned_pool_is_excluded(): void
    {
        $entries = $this->overlapEntries();
        $entries[4]['supplier_id'] = 35;

        $bound = $this->resolver()->bindSpecs(
            [$this->order(4, 'FARDAR')],
            $this->overlapPools(),
            $entries,
            [1 => 5, 2 => 5, 3 => 5, 4 => 5, 5 => 5],
            [35],
        );

        $this->assertSame(35, $bound['specs'][0]['supplier_id']);
        $this->assertSame([4], $bound['specs'][0]['variant_ids']);
        $this->assertSame('FARDAR', $bound['specs'][0]['courier']);
        $this->assertNotSame(3, $bound['specs'][0]['variant_ids'][0]);
    }

    public function test_no_active_supplier_fails_before_an_order_exists(): void
    {
        try {
            $this->resolver()->bindSpecs(
                [$this->order(7, 'FARDAR')],
                $this->overlapPools(),
                $this->overlapEntries(),
                [1 => 5, 2 => 5, 3 => 5, 4 => 5, 5 => 5],
                [999],
            );
            $this->fail('An order sequence was bound without an active supplier account.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'No active supplier account is eligible for lk order sequence 7. Refusing to create the order.',
                $exception->getMessage()
            );
        }
    }

    public function test_active_supplier_without_stock_keeps_the_stock_failure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No lk variant with enough stock and a FARDAR courier account for order sequence 9921.');

        $this->resolver()->bindSpecs(
            [$this->order(9921, 'FARDAR')],
            $this->overlapPools(),
            $this->overlapEntries(),
            [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 10],
            [35, 39, 718],
        );
    }

    public function test_sequence_5560_keeps_its_checkpoint_when_persisted_orders_are_not_reserved_again(): void
    {
        $specs = [];
        for ($sequence = 1; $sequence <= 5560; $sequence++) {
            $specs[] = $this->order($sequence, 'ROYAL');
        }

        try {
            $this->resolver()->bindSpecs($specs, $this->royalPools(), $this->royalEntries(), [358 => 5559], [35]);
            $this->fail('Replaying every order against the remaining Royal stock reached sequence 5560.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'No lk variant with enough stock and a ROYAL courier account for order sequence 5560.',
                $exception->getMessage()
            );
        }

        $persisted = [];
        foreach ($specs as $index => $spec) {
            if ((int) $spec['sequence'] <= 3950) {
                $persisted[$spec['marker']] = true;
            }
            $specs[$index]['supplier_id'] = 35;
            $specs[$index]['variant_ids'] = [358];
        }

        $applied = $this->resolver()->applyCheckpointBindings(
            $specs,
            $persisted,
            $this->royalPools(),
            $this->royalEntries(),
            [358 => 5559],
            [35],
        );
        $target = $this->sequence($applied, 5560);
        $kept = $this->sequence($applied, 1);

        $this->assertSame(35, $target['supplier_id']);
        $this->assertSame([358], $target['variant_ids']);
        $this->assertSame('ROYAL', $target['courier']);
        $this->assertSame('LTRA2ACB468005560', $target['tracking_number']);
        $this->assertSame(35, $kept['supplier_id']);
        $this->assertSame([358], $kept['variant_ids']);
    }

    public function test_persisted_binding_is_kept_when_its_stock_is_already_consumed(): void
    {
        $persisted = $this->order(12, 'ROYAL');
        $persisted['supplier_id'] = 35;
        $persisted['variant_ids'] = [358];
        $persisted['tracking_number'] = 'LTRAKEEP00012';

        $unpersisted = $this->order(13, 'ROYAL');
        $unpersisted['supplier_id'] = 35;
        $unpersisted['variant_ids'] = [358];

        $applied = $this->resolver()->applyCheckpointBindings(
            [$persisted, $unpersisted],
            [$persisted['marker'] => true],
            $this->royalPools(),
            [
                358 => ['supplier_id' => 35, 'cost' => 20.0, 'selling_price' => 50.0],
                8 => ['supplier_id' => 39, 'cost' => 20.0, 'selling_price' => 50.0],
            ],
            [358 => 0, 8 => 5],
            [35, 39],
        );

        $this->assertSame(35, $applied[0]['supplier_id']);
        $this->assertSame([358], $applied[0]['variant_ids']);
        $this->assertSame('ROYAL', $applied[0]['courier']);
        $this->assertSame('LTRAKEEP00012', $applied[0]['tracking_number']);
        $this->assertSame(39, $applied[1]['supplier_id']);
        $this->assertSame([8], $applied[1]['variant_ids']);
        $this->assertNotSame(358, $applied[1]['variant_ids'][0]);
    }

    public function test_malaysia_orders_stay_on_royal_when_another_pool_has_stock(): void
    {
        $spec = $this->order(30, 'ROYAL');
        $spec['market'] = 'my';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No my variant with enough stock and a ROYAL courier account for order sequence 30.');

        $this->resolver()->bindSpecs([$spec], $this->overlapPools(), $this->overlapEntries(), [
            1 => 0,
            2 => 0,
            3 => 10,
            4 => 10,
            5 => 0,
        ]);
    }

    private function resolver(): LoadTestCatalogResolver
    {
        return app(LoadTestCatalogResolver::class);
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return array<string, mixed>
     */
    private function sequence(array $specs, int $sequence): array
    {
        foreach ($specs as $spec) {
            if ((int) $spec['sequence'] === $sequence) {
                return $spec;
            }
        }

        $this->fail('Sequence '.$sequence.' was not bound.');
    }

    /**
     * @return array<string, mixed>
     */
    private function order(int $sequence, string $courier, bool $consumes = true, int $lines = 1, string $payment = 'cod'): array
    {
        $plan = new LoadTestOrderPlan;
        $padded = str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);

        return [
            'sequence' => $sequence,
            'marker' => 'LOADTEST:oct2026a:'.$padded,
            'cancel_from' => $consumes ? 'PRINTED' : null,
            'problem_row' => false,
            'courier' => $courier,
            'tracking_number' => $plan->trackingPrefix($courier).'2ACB4680'.$padded,
            'business_date' => '2026-08-23',
            'status' => $consumes ? 'CANCELLED' : 'PENDING',
            'market' => 'lk',
            'month' => '2026-08',
            'reseller_key' => 'lk_filler',
            'payment' => $payment,
            'bonus_role' => 'filler',
            'quantity' => 1,
            'lines' => $lines,
        ];
    }

    /**
     * @return array<string, array<string, list<int>>>
     */
    private function royalPools(): array
    {
        return [
            'lk' => [
                '*' => [358, 8],
                'ROYAL' => [358, 8],
                'TRANSEXPRESS' => [],
                'FARDAR' => [],
            ],
            'my' => [
                '*' => [],
                'ROYAL' => [],
                'TRANSEXPRESS' => [],
                'FARDAR' => [],
            ],
        ];
    }

    /**
     * @return array<int, array{supplier_id: int, cost: float, selling_price: float}>
     */
    private function royalEntries(): array
    {
        return [
            358 => ['supplier_id' => 35, 'cost' => 20.0, 'selling_price' => 50.0],
        ];
    }

    /**
     * @return array<string, array<string, list<int>>>
     */
    private function overlapPools(): array
    {
        return [
            'lk' => [
                '*' => [1, 2, 3, 4],
                'ROYAL' => [1, 2, 3, 4],
                'TRANSEXPRESS' => [3, 4],
                'FARDAR' => [3, 4],
            ],
            'my' => [
                '*' => [5],
                'ROYAL' => [5],
                'TRANSEXPRESS' => [],
                'FARDAR' => [],
            ],
        ];
    }

    /**
     * @return array<int, array{supplier_id: int, cost: float, selling_price: float}>
     */
    private function overlapEntries(): array
    {
        return [
            1 => ['supplier_id' => 35, 'cost' => 20.0, 'selling_price' => 50.0],
            2 => ['supplier_id' => 35, 'cost' => 20.0, 'selling_price' => 50.0],
            3 => ['supplier_id' => 39, 'cost' => 20.0, 'selling_price' => 50.0],
            4 => ['supplier_id' => 39, 'cost' => 20.0, 'selling_price' => 50.0],
            5 => ['supplier_id' => 718, 'cost' => 20.0, 'selling_price' => 50.0],
        ];
    }
}
