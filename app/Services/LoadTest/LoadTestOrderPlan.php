<?php

namespace App\Services\LoadTest;

use InvalidArgumentException;
use RuntimeException;

/**
 * Deterministic 10,000-order plan for one LOADTEST run.
 *
 * The plan does not read or write the database. Execution binds these rows
 * to existing suppliers, variants, and courier accounts.
 */
final class LoadTestOrderPlan
{
    public const ORDER_COUNT = 10000;

    public const MARKER_PREFIX = 'LOADTEST';

    /** @var list<string> */
    public const LK_COURIERS = ['ROYAL', 'TRANSEXPRESS', 'FARDAR'];

    public const MY_COURIER = 'ROYAL';

    /**
     * @return list<array<string, mixed>>
     */
    public function specs(string $runId): array
    {
        $runId = $this->assertRunId($runId);
        $rows = [];
        $sequence = 1;

        foreach ($this->introducerBlocks() as $block) {
            for ($i = 0; $i < $block['count']; $i++) {
                $rows[] = $this->base($runId, $sequence++, [
                    'status' => 'DELIVERED',
                    'market' => $block['market'],
                    'month' => $block['month'],
                    'reseller_key' => $block['reseller_key'],
                    'payment' => 'cod',
                    'bonus_role' => $block['role'],
                    'quantity' => 1,
                    'lines' => 1,
                ]);
            }
        }

        for ($i = 0; $i < 3207; $i++) {
            $market = $i < 400 ? 'my' : 'lk';
            $payment = 'cod';
            $lines = 1;
            if ($market === 'lk' && $i >= 400 && $i < 480) {
                $payment = 'bank_approved';
            } elseif ($market === 'lk' && $i >= 480 && $i < 520) {
                $payment = 'negative_gross';
            } elseif ($market === 'lk' && $i >= 520 && $i < 620) {
                $lines = 2;
            }

            $rows[] = $this->base($runId, $sequence++, [
                'status' => 'DELIVERED',
                'market' => $market,
                'month' => $this->monthCycle($i),
                'reseller_key' => $market.'_filler',
                'payment' => $payment,
                'bonus_role' => 'filler',
                'quantity' => 1,
                'lines' => $lines,
            ]);
        }

        $this->addSplit($rows, $sequence, $runId, 'PENDING', 420, 200, ['payment' => 'cod']);
        $this->addSplit($rows, $sequence, $runId, 'PENDING', 40, 40, ['payment' => 'bank_pending']);
        $this->addSplit($rows, $sequence, $runId, '1ST_ATTEMPT', 140, 60, []);
        $this->addSplit($rows, $sequence, $runId, '2ND_ATTEMPT', 80, 40, []);
        $this->addSplit($rows, $sequence, $runId, '3RD_ATTEMPT', 50, 30, []);
        $this->addSplit($rows, $sequence, $runId, 'HOLD', 100, 50, []);
        $this->addSplit($rows, $sequence, $runId, 'CONFIRMED', 210, 40, []);
        $this->addSplit($rows, $sequence, $runId, 'PRINT', 130, 20, []);
        $this->addSplit($rows, $sequence, $runId, 'PRINTED', 130, 20, []);
        $this->addSplit($rows, $sequence, $runId, 'PACKING', 130, 20, []);
        $this->addSplit($rows, $sequence, $runId, 'DISPATCHED', 670, 80, ['problem_row' => false]);
        $this->addSplit($rows, $sequence, $runId, 'DISPATCHED', 160, 40, ['problem_row' => true]);
        $this->addSplit($rows, $sequence, $runId, 'RETURNED', 160, 40, []);

        foreach ([
            ['PENDING', 160, 40],
            ['1ST_ATTEMPT', 60, 20],
            ['HOLD', 30, 10],
            ['CONFIRMED', 50, 10],
            ['PRINT', 40, 0],
            ['PRINTED', 40, 0],
            ['PACKING', 40, 0],
        ] as [$from, $lk, $my]) {
            $this->addSplit($rows, $sequence, $runId, 'CANCELLED', $lk, $my, ['cancel_from' => $from]);
        }

        if (count($rows) !== self::ORDER_COUNT || $sequence !== self::ORDER_COUNT + 1) {
            throw new RuntimeException('Load-test plan built '.count($rows).' orders.');
        }

        $this->assignDates($rows);
        $this->assignCouriersAndTracking($rows, $runId);
        $this->assertInvariants($rows);

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return array<string, mixed>
     */
    public function summary(array $specs): array
    {
        $byStatus = [];
        $byMarket = [];
        $byMonth = [];
        $consuming = ['lk' => 0, 'my' => 0];

        foreach ($specs as $spec) {
            $status = (string) $spec['status'];
            $market = (string) $spec['market'];
            $month = (string) $spec['month'];
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            $byMarket[$market] = ($byMarket[$market] ?? 0) + 1;
            $byMonth[$market][$month] = ($byMonth[$market][$month] ?? 0) + 1;
            if ($this->consumesStock($spec)) {
                $consuming[$market] += (int) $spec['quantity'] * (int) $spec['lines'];
            }
        }

        ksort($byStatus);

        return [
            'orders' => count($specs),
            'by_status' => $byStatus,
            'by_market' => $byMarket,
            'by_month' => $byMonth,
            'stock_units' => $consuming,
            'introducer' => $this->introducerSummary($specs),
        ];
    }

    /**
     * @return list<array{reseller_key: string, market: string, month: string, count: int, role: string}>
     */
    public function introducerBlocks(): array
    {
        return [
            ['reseller_key' => 'lk_aug_parent', 'market' => 'lk', 'month' => '2026-08', 'count' => 1000, 'role' => 'own'],
            ['reseller_key' => 'lk_aug_child', 'market' => 'lk', 'month' => '2026-08', 'count' => 8, 'role' => 'child'],
            ['reseller_key' => 'lk_aug_short', 'market' => 'lk', 'month' => '2026-08', 'count' => 999, 'role' => 'own'],
            ['reseller_key' => 'lk_aug_short_child', 'market' => 'lk', 'month' => '2026-08', 'count' => 4, 'role' => 'child'],
            ['reseller_key' => 'lk_aug_parent', 'market' => 'lk', 'month' => '2026-09', 'count' => 30, 'role' => 'own'],
            ['reseller_key' => 'lk_sep_exception', 'market' => 'lk', 'month' => '2026-09', 'count' => 12, 'role' => 'own'],
            ['reseller_key' => 'lk_sep_exception_child', 'market' => 'lk', 'month' => '2026-09', 'count' => 10, 'role' => 'child'],
            ['reseller_key' => 'lk_aug_parent', 'market' => 'lk', 'month' => '2026-10', 'count' => 25, 'role' => 'own'],
            ['reseller_key' => 'lk_aug_child', 'market' => 'lk', 'month' => '2026-10', 'count' => 5, 'role' => 'child'],
            ['reseller_key' => 'my_sep_parent', 'market' => 'my', 'month' => '2026-09', 'count' => 1000, 'role' => 'own'],
            ['reseller_key' => 'my_sep_child', 'market' => 'my', 'month' => '2026-09', 'count' => 8, 'role' => 'child'],
            ['reseller_key' => 'my_aug_short', 'market' => 'my', 'month' => '2026-08', 'count' => 40, 'role' => 'own'],
            ['reseller_key' => 'my_aug_short_child', 'market' => 'my', 'month' => '2026-08', 'count' => 4, 'role' => 'child'],
            ['reseller_key' => 'my_aug_exception', 'market' => 'my', 'month' => '2026-08', 'count' => 15, 'role' => 'own'],
            ['reseller_key' => 'my_aug_exception_child', 'market' => 'my', 'month' => '2026-08', 'count' => 8, 'role' => 'child'],
            ['reseller_key' => 'my_sep_parent', 'market' => 'my', 'month' => '2026-10', 'count' => 20, 'role' => 'own'],
            ['reseller_key' => 'my_sep_child', 'market' => 'my', 'month' => '2026-10', 'count' => 5, 'role' => 'child'],
        ];
    }

    /**
     * @return list<array{key: string, market: string, exception: bool, parent: string|null}>
     */
    public function participants(): array
    {
        return [
            ['key' => 'lk_aug_parent', 'market' => 'lk', 'exception' => false, 'parent' => null],
            ['key' => 'lk_aug_child', 'market' => 'lk', 'exception' => false, 'parent' => 'lk_aug_parent'],
            ['key' => 'lk_aug_short', 'market' => 'lk', 'exception' => false, 'parent' => null],
            ['key' => 'lk_aug_short_child', 'market' => 'lk', 'exception' => false, 'parent' => 'lk_aug_short'],
            ['key' => 'lk_sep_exception', 'market' => 'lk', 'exception' => true, 'parent' => null],
            ['key' => 'lk_sep_exception_child', 'market' => 'lk', 'exception' => false, 'parent' => 'lk_sep_exception'],
            ['key' => 'lk_filler', 'market' => 'lk', 'exception' => false, 'parent' => null],
            ['key' => 'my_sep_parent', 'market' => 'my', 'exception' => false, 'parent' => null],
            ['key' => 'my_sep_child', 'market' => 'my', 'exception' => false, 'parent' => 'my_sep_parent'],
            ['key' => 'my_aug_short', 'market' => 'my', 'exception' => false, 'parent' => null],
            ['key' => 'my_aug_short_child', 'market' => 'my', 'exception' => false, 'parent' => 'my_aug_short'],
            ['key' => 'my_aug_exception', 'market' => 'my', 'exception' => true, 'parent' => null],
            ['key' => 'my_aug_exception_child', 'market' => 'my', 'exception' => false, 'parent' => 'my_aug_exception'],
            ['key' => 'my_filler', 'market' => 'my', 'exception' => false, 'parent' => null],
        ];
    }

    public function assertRunId(string $runId): string
    {
        $runId = trim($runId);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{2,40}$/', $runId) !== 1) {
            throw new InvalidArgumentException(
                'Run id must be 3–41 characters and contain only letters, numbers, hyphens, and underscores.'
            );
        }

        if (preg_match('/SETTLETEST|MANSETTLE|COURIERTEST|LOADTEST|^STL/i', $runId) === 1) {
            throw new InvalidArgumentException('Run id "'.$runId.'" collides with a reserved test marker.');
        }

        return $runId;
    }

    public function marker(string $runId, int $sequence): string
    {
        return self::MARKER_PREFIX.':'.$this->assertRunId($runId).':'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    public function customerPhone(string $market, int $sequence): string
    {
        $suffix = str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);

        return $market === 'my' ? '01192'.$suffix : '07092'.$suffix;
    }

    public function participantPhone(string $market, int $index): string
    {
        $suffix = str_pad((string) $index, 4, '0', STR_PAD_LEFT);

        return $market === 'my' ? '011919'.$suffix : '070919'.$suffix;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public function consumesStock(array $spec): bool
    {
        $status = (string) $spec['status'];
        $cancelFrom = (string) ($spec['cancel_from'] ?? '');

        return in_array($status, ['PRINT', 'PRINTED', 'PACKING', 'DISPATCHED', 'DELIVERED', 'RETURNED'], true)
            || in_array($cancelFrom, ['PRINT', 'PRINTED', 'PACKING'], true);
    }

    /**
     * Legal workflow steps for one planned order, excluding receipt confirmation.
     *
     * Delivered orders stop at dispatch. Receipt confirmation is a separate batch.
     *
     * @param  array<string, mixed>  $spec
     * @return list<string>
     */
    public function stepsFor(array $spec): array
    {
        $payment = (string) ($spec['payment'] ?? 'cod');
        $status = (string) $spec['status'];

        if ($payment === 'bank_pending') {
            return ['bank_submit'];
        }

        if ($status === 'CANCELLED') {
            return match ((string) $spec['cancel_from']) {
                'PENDING' => ['cancel'],
                '1ST_ATTEMPT', '2ND_ATTEMPT', '3RD_ATTEMPT', 'HOLD' => ['status:'.(string) $spec['cancel_from'], 'cancel'],
                'CONFIRMED' => ['book_confirm', 'cancel'],
                'PRINT' => ['book_confirm', 'print', 'cancel'],
                'PRINTED' => ['book_confirm', 'print', 'printed', 'cancel'],
                'PACKING' => ['book_confirm', 'print', 'printed', 'packing', 'cancel'],
                default => throw new RuntimeException('Unsupported cancellation point '.$spec['cancel_from'].'.'),
            };
        }

        if (in_array($status, ['1ST_ATTEMPT', '2ND_ATTEMPT', '3RD_ATTEMPT', 'HOLD'], true)) {
            return ['status:'.$status];
        }

        if ($status === 'PENDING') {
            return [];
        }

        $steps = $payment === 'bank_approved'
            ? ['bank_submit', 'bank_approve']
            : ['book_confirm'];

        foreach (['PRINT', 'PRINTED', 'PACKING', 'DISPATCHED', 'DELIVERED', 'RETURNED'] as $milestone) {
            $rank = [
                'PRINT' => 1,
                'PRINTED' => 2,
                'PACKING' => 3,
                'DISPATCHED' => 4,
                'DELIVERED' => 5,
                'RETURNED' => 5,
            ];
            $reached = ($rank[$status] ?? 0) >= ($rank[$milestone] ?? 99);
            if (! $reached) {
                continue;
            }

            $steps[] = match ($milestone) {
                'PRINT' => 'print',
                'PRINTED' => 'printed',
                'PACKING' => 'packing',
                'DISPATCHED', 'DELIVERED' => 'dispatch',
                'RETURNED' => 'return',
            };

            if ($milestone === $status || ($status === 'DELIVERED' && $milestone === 'DISPATCHED')) {
                break;
            }
        }

        return array_values(array_unique($steps));
    }

    public function trackingPrefix(string $courier): string
    {
        return match ($courier) {
            'ROYAL' => 'LTRA',
            'TRANSEXPRESS' => 'LTBG',
            'FARDAR' => 'LTAPI',
            default => throw new RuntimeException('Unsupported courier '.$courier.'.'),
        };
    }

    /**
     * Point one planned order at a courier that still has reserved stock.
     *
     * The tracking suffix stays on the same sequence. Only the courier prefix changes.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    public function retargetCourier(array $spec, string $courier): array
    {
        $current = $spec['courier'] ?? null;
        if ($current === $courier) {
            return $spec;
        }

        $tracking = $spec['tracking_number'] ?? null;
        if (is_string($current) && $current !== '' && is_string($tracking) && $tracking !== '') {
            $prefix = $this->trackingPrefix($current);
            if (! str_starts_with($tracking, $prefix)) {
                throw new RuntimeException('Tracking '.$tracking.' does not use the '.$current.' prefix.');
            }
            $spec['tracking_number'] = $this->trackingPrefix($courier).substr($tracking, strlen($prefix));
        }

        $spec['courier'] = $courier;

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public function needsBooking(array $spec): bool
    {
        if (($spec['payment'] ?? '') === 'bank_pending') {
            return false;
        }

        $status = (string) $spec['status'];
        $cancelFrom = (string) ($spec['cancel_from'] ?? '');

        return in_array($status, ['CONFIRMED', 'PRINT', 'PRINTED', 'PACKING', 'DISPATCHED', 'DELIVERED', 'RETURNED'], true)
            || in_array($cancelFrom, ['CONFIRMED', 'PRINT', 'PRINTED', 'PACKING'], true)
            || ($spec['payment'] ?? '') === 'bank_approved';
    }

    /**
     * @return list<string>
     */
    public function days(string $month, string $market, string $status): array
    {
        $last = (int) (new \DateTimeImmutable($month.'-01'))->format('t');
        if ($month === '2026-10') {
            $last = 23;
        }

        $days = [];
        for ($day = 1; $day <= $last; $day++) {
            if ($market === 'lk' && $month === '2026-10' && $day === 14
                && in_array($status, ['DELIVERED', 'RETURNED'], true)
            ) {
                continue;
            }

            $days[] = sprintf('%s-%02d', $month, $day);
        }

        return $days;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $fields
     */
    private function addSplit(array &$rows, int &$sequence, string $runId, string $status, int $lk, int $my, array $fields): void
    {
        for ($i = 0; $i < $lk + $my; $i++) {
            $market = $i < $lk ? 'lk' : 'my';
            $rows[] = $this->base($runId, $sequence++, array_merge($fields, [
                'status' => $status,
                'market' => $market,
                'month' => $this->monthCycle($i),
                'reseller_key' => $market.'_filler',
                'payment' => $fields['payment'] ?? 'cod',
                'bonus_role' => 'filler',
                'quantity' => 1,
                'lines' => 1,
            ]));
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function base(string $runId, int $sequence, array $fields): array
    {
        return array_merge([
            'sequence' => $sequence,
            'marker' => $this->marker($runId, $sequence),
            'cancel_from' => null,
            'problem_row' => false,
            'courier' => null,
            'tracking_number' => null,
            'business_date' => null,
        ], $fields);
    }

    private function monthCycle(int $index): string
    {
        return ['2026-08', '2026-09', '2026-10'][$index % 3];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function assignDates(array &$rows): void
    {
        $cursors = [];

        foreach ($rows as $index => $row) {
            $key = $row['market'].'|'.$row['month'].'|'.$row['status'];
            $days = $this->days((string) $row['month'], (string) $row['market'], (string) $row['status']);
            $cursor = $cursors[$key] ?? 0;
            $rows[$index]['business_date'] = $days[$cursor % count($days)];
            $cursors[$key] = $cursor + 1;
        }

        $groups = [];
        foreach ($rows as $index => $row) {
            if (($row['bonus_role'] ?? '') !== 'child') {
                continue;
            }
            $groups[$row['reseller_key'].'|'.$row['month']][] = $index;
        }

        foreach ($groups as $indexes) {
            $first = $rows[$indexes[0]];
            $days = $this->days((string) $first['month'], (string) $first['market'], (string) $first['status']);
            $rows[$indexes[0]]['business_date'] = $days[0];
            $rows[$indexes[array_key_last($indexes)]]['business_date'] = $days[array_key_last($days)];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function assignCouriersAndTracking(array &$rows, string $runId): void
    {
        $slug = strtoupper(substr(sha1($runId), 0, 8));
        $lkCursor = 0;

        foreach ($rows as $index => $row) {
            $needsDraft = $this->needsBooking($row) || ($row['payment'] ?? '') === 'bank_pending';
            if (! $needsDraft) {
                continue;
            }

            if ($row['market'] === 'my') {
                $courier = self::MY_COURIER;
            } else {
                $courier = self::LK_COURIERS[$lkCursor % count(self::LK_COURIERS)];
                $lkCursor++;
            }

            $rows[$index]['courier'] = $courier;
            if ($this->needsBooking($row)) {
                $rows[$index]['tracking_number'] = $this->trackingPrefix($courier)
                    .$slug
                    .str_pad((string) $row['sequence'], 5, '0', STR_PAD_LEFT);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function assertInvariants(array $rows): void
    {
        $expected = [
            'PENDING' => 700,
            '1ST_ATTEMPT' => 200,
            '2ND_ATTEMPT' => 120,
            '3RD_ATTEMPT' => 80,
            'HOLD' => 150,
            'CONFIRMED' => 250,
            'PRINT' => 150,
            'PRINTED' => 150,
            'PACKING' => 150,
            'DISPATCHED' => 950,
            'DELIVERED' => 6400,
            'RETURNED' => 200,
            'CANCELLED' => 500,
        ];

        $summary = $this->summary($rows);
        foreach ($expected as $status => $count) {
            if (($summary['by_status'][$status] ?? 0) !== $count) {
                throw new RuntimeException($status.' count is '.($summary['by_status'][$status] ?? 0).', expected '.$count.'.');
            }
        }

        $trackings = [];
        foreach ($rows as $row) {
            $date = (string) $row['business_date'];
            if ($date < '2026-08-01' || $date > '2026-10-23') {
                throw new RuntimeException('Business date '.$date.' is outside August–23 October 2026.');
            }
            if ($row['market'] === 'lk' && $date === '2026-10-14'
                && in_array($row['status'], ['DELIVERED', 'RETURNED'], true)
            ) {
                throw new RuntimeException('Sri Lankan delivery or return landed on 2026-10-14.');
            }
            if ($row['market'] === 'my' && $row['courier'] !== null && $row['courier'] !== self::MY_COURIER) {
                throw new RuntimeException('Malaysia order uses '.$row['courier'].'.');
            }
            if (is_string($row['tracking_number']) && $row['tracking_number'] !== '') {
                $key = $row['courier'].'|'.$row['tracking_number'];
                if (isset($trackings[$key])) {
                    throw new RuntimeException('Duplicate tracking '.$key.'.');
                }
                $trackings[$key] = true;
            }
        }

        foreach (['lk', 'my'] as $market) {
            foreach (['2026-08', '2026-09', '2026-10'] as $month) {
                if (($summary['by_month'][$market][$month] ?? 0) < 1) {
                    throw new RuntimeException($market.' has no orders in '.$month.'.');
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return array<string, array<string, int>>
     */
    private function introducerSummary(array $specs): array
    {
        $counts = [];
        foreach ($specs as $spec) {
            if (($spec['bonus_role'] ?? '') === 'filler' || $spec['status'] !== 'DELIVERED') {
                continue;
            }
            $key = $spec['reseller_key'].'|'.$spec['month'].'|'.$spec['bonus_role'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }
}
