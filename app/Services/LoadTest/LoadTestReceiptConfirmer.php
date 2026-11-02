<?php

namespace App\Services\LoadTest;

use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Confirms matched delivery receipts and records the rejection cases.
 *
 * Unmatched rows, duplicate remittances, and non-delivered rows are previewed
 * through the existing importer and are not confirmed.
 */
final class LoadTestReceiptConfirmer
{
    public function __construct(
        private readonly LoadTestCourierCsv $csv,
        private readonly LoadTestClock $clock,
        private readonly CourierReceiptImportService $imports,
        private readonly MarketBusinessDateResolver $businessDates,
    ) {}

    /**
     * @param  list<array{spec: array<string, mixed>}>  $delivered
     * @param  list<array{spec: array<string, mixed>}>  $problemRows
     * @param  array<string, array{courier: Courier, service: CourierService, city: CourierCity}>  $couriers
     * @param  array<string, Market>  $markets
     * @return list<array<string, mixed>>
     */
    public function confirmRun(
        array $delivered,
        array $problemRows,
        array $couriers,
        array $markets,
        User $admin,
        string $runId,
    ): array {
        $files = [];
        $groups = [];

        foreach ($delivered as $row) {
            $spec = $row['spec'];
            $key = $spec['market'].'|'.$spec['courier'].'|'.$spec['business_date'];
            $groups[$key][] = $row;
        }

        foreach ($groups as $key => $rows) {
            foreach (array_chunk($rows, 200) as $chunkIndex => $chunk) {
                $files[] = $this->confirmChunk($key, $chunkIndex, $chunk, $couriers, $markets, $admin);
            }
        }

        $files[] = $this->previewOnly(
            'unmatched',
            'ROYAL',
            [[
                'tracking' => 'LTUN'.strtoupper(substr(sha1($runId), 0, 8)).'00001',
                'business_date' => '2026-08-01',
                'currency' => 'LKR',
                'gross' => '100.00',
                'charge' => '10.00',
                'delivered' => true,
            ]],
            $couriers,
            $admin,
            '2026-08-01',
            'Asia/Colombo',
            ['unmatched_rows'],
        );

        $sample = $delivered[0] ?? null;
        if ($sample !== null) {
            $spec = $sample['spec'];
            $files[] = $this->previewRejection(
                'duplicate-remittance',
                (string) $spec['courier'],
                [[
                    'tracking' => (string) $spec['tracking_number'],
                    'business_date' => (string) $spec['business_date'],
                    'currency' => strtoupper((string) $markets[$spec['market']]->currency->iso_code),
                    'gross' => '100.00',
                    'charge' => '11.00',
                    'delivered' => true,
                ]],
                $couriers,
                $admin,
                (string) $spec['business_date'],
                $this->businessDates->timezoneFor($markets[$spec['market']]),
            );
        }

        if ($problemRows !== []) {
            $first = $problemRows[0];
            $files[] = $this->previewOnly(
                'non-delivered',
                (string) $first['spec']['courier'],
                [[
                    'tracking' => (string) $first['spec']['tracking_number'],
                    'business_date' => (string) $first['spec']['business_date'],
                    'currency' => strtoupper((string) $markets[$first['spec']['market']]->currency->iso_code),
                    'gross' => '100.00',
                    'charge' => '10.00',
                    'delivered' => false,
                ]],
                $couriers,
                $admin,
                (string) $first['spec']['business_date'],
                $this->businessDates->timezoneFor($markets[$first['spec']['market']]),
                ['no_matched_rows'],
            );
        }

        return $files;
    }

    /**
     * @param  list<array{spec: array<string, mixed>}>  $chunk
     * @param  array<string, array{service: CourierService}>  $couriers
     * @param  array<string, Market>  $markets
     * @return array<string, mixed>
     */
    private function confirmChunk(
        string $key,
        int $chunkIndex,
        array $chunk,
        array $couriers,
        array $markets,
        User $admin,
    ): array {
        [$marketCode, $courierCode, $businessDate] = explode('|', $key, 3);
        $timezone = $this->businessDates->timezoneFor($markets[$marketCode]);
        $currency = strtoupper(trim((string) ($markets[$marketCode]->currency?->iso_code ?? '')));
        if ($currency === '') {
            throw new RuntimeException('Delivered receipt '.$key.' chunk '.$chunkIndex.' has no currency iso_code.');
        }
        $rows = [];
        foreach ($chunk as $row) {
            $rows[] = [
                'tracking' => (string) $row['spec']['tracking_number'],
                'business_date' => $businessDate,
                'currency' => $currency,
                'gross' => '100.00',
                'charge' => '10.00',
                'delivered' => true,
            ];
        }

        $preview = $this->upload(
            $courierCode,
            $rows,
            $couriers[$courierCode]['service'],
            $admin,
            'loadtest-'.$courierCode.'-'.$businessDate.'-'.$chunkIndex.'.csv',
            count($rows),
        );
        $this->assertNotBlocked($preview, 'delivery '.$key.' chunk '.$chunkIndex);

        $import = $this->importFromPreview($preview);
        if ($import->status !== CourierReceiptImportStatus::CONFIRMED) {
            $this->clock->at($timezone, $businessDate, '16:00:00', function () use ($admin, $import): void {
                $this->imports->confirm($admin, $import);
            });
            $import = $import->fresh();
        }

        if ($import->status !== CourierReceiptImportStatus::CONFIRMED) {
            throw new RuntimeException('Delivery receipt '.$key.' chunk '.$chunkIndex.' was not confirmed.');
        }

        return [
            'role' => 'delivered',
            'courier' => $courierCode,
            'business_date' => $businessDate,
            'import_uuid' => (string) $import->uuid,
            'rows' => count($rows),
        ];
    }

    /**
     * @param  list<array{tracking: string, business_date: string, currency: string, gross: string, charge: string, delivered: bool}>  $rows
     * @param  array<string, array{service: CourierService}>  $couriers
     * @param  list<string>  $requiredBlocks
     * @return array<string, mixed>
     */
    private function previewOnly(
        string $role,
        string $courierCode,
        array $rows,
        array $couriers,
        User $admin,
        string $businessDate,
        string $timezone,
        array $requiredBlocks,
    ): array {
        $preview = $this->clock->at($timezone, $businessDate, '16:10:00', fn (): array => $this->upload(
            $courierCode,
            $rows,
            $couriers[$courierCode]['service'],
            $admin,
            'loadtest-'.$role.'.csv',
            0,
        ));

        $blocked = $preview['import']['reconciliation']['confirmation_blocked_reasons'] ?? [];
        foreach ($requiredBlocks as $reason) {
            if (! in_array($reason, $blocked, true)) {
                throw new RuntimeException($role.' preview was not blocked by '.$reason.'.');
            }
        }

        return [
            'role' => $role,
            'courier' => $courierCode,
            'business_date' => $businessDate,
            'import_uuid' => (string) ($preview['import']['id'] ?? ''),
            'confirmed' => false,
        ];
    }

    /**
     * @param  list<array{tracking: string, business_date: string, currency: string, gross: string, charge: string, delivered: bool}>  $rows
     * @param  array<string, array{service: CourierService}>  $couriers
     * @return array<string, mixed>
     */
    private function previewRejection(
        string $role,
        string $courierCode,
        array $rows,
        array $couriers,
        User $admin,
        string $businessDate,
        string $timezone,
    ): array {
        $preview = $this->clock->at($timezone, $businessDate, '16:20:00', fn (): array => $this->upload(
            $courierCode,
            $rows,
            $couriers[$courierCode]['service'],
            $admin,
            'loadtest-'.$role.'.csv',
            count($rows),
        ));

        $blocked = $preview['import']['reconciliation']['confirmation_blocked_reasons'] ?? [];
        if (! in_array('already_applied_rows', $blocked, true)) {
            throw new RuntimeException('Duplicate remittance preview was not blocked by already_applied_rows.');
        }

        $import = $this->importFromPreview($preview);
        try {
            $this->imports->confirm($admin, $import);
        } catch (ValidationException $exception) {
            $message = $exception->getMessage().' '.json_encode($exception->errors());
            if (! str_contains($message, 'already_applied_rows') && ! str_contains($message, 'Confirmation is blocked')) {
                throw new RuntimeException('Duplicate remittance confirmation failed for an unexpected reason: '.$message, 0, $exception);
            }

            return [
                'role' => $role,
                'courier' => $courierCode,
                'business_date' => $businessDate,
                'import_uuid' => (string) $import->uuid,
                'confirmed' => false,
                'rejected' => true,
            ];
        }

        throw new RuntimeException('Duplicate remittance confirmation was accepted.');
    }

    /**
     * @param  list<array{tracking: string, business_date: string, currency: string, gross: string, charge: string, delivered: bool}>  $rows
     * @return array<string, mixed>
     */
    private function upload(
        string $courierCode,
        array $rows,
        CourierService $service,
        User $admin,
        string $filename,
        int $orderCount,
    ): array {
        $file = UploadedFile::fake()->createWithContent($filename, $this->csv->render($courierCode, $rows));

        return $this->imports->uploadAndPreview($admin, $service, $file, $orderCount, '0.00', '0.00', '0.00');
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function assertNotBlocked(array $preview, string $label): void
    {
        $blocked = $preview['import']['reconciliation']['confirmation_blocked_reasons'] ?? [];
        if ($blocked !== []) {
            throw new RuntimeException($label.' is blocked: '.implode(', ', $blocked).'.');
        }
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function importFromPreview(array $preview): CourierReceiptImport
    {
        $uuid = (string) ($preview['import']['id'] ?? '');
        $import = CourierReceiptImport::query()->where('uuid', $uuid)->first();
        if (! $import instanceof CourierReceiptImport) {
            throw new RuntimeException('Courier receipt import '.$uuid.' was not stored.');
        }

        return $import;
    }
}
