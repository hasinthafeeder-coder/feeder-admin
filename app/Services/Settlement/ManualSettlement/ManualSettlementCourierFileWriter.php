<?php

namespace App\Services\Settlement\ManualSettlement;

use App\Support\SimpleXlsxWriter;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Writes native courier invoice files and checks them with the registered parsers.
 *
 * Success files contain only DELIVERED rows for shipments that are intended to
 * be confirmed. Problem rows live in a separate file per courier because one
 * invalid row blocks confirmation of the whole import.
 *
 * Financial columns are present only because the native templates include them.
 * The parsers discard those values. This writer does not claim remittance coverage.
 */
class ManualSettlementCourierFileWriter
{
    public function __construct(
        private readonly SimpleXlsxWriter $xlsxWriter,
        private readonly RoyalExpressInvoiceParser $royalParser,
        private readonly TransExpressInvoiceParser $transExpressParser,
        private readonly FardarInvoiceParser $fardarParser,
        private readonly ManualSettlementWaybillFactory $waybills,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $orders
     * @param  array<string, string>  $unknownByCourier
     * @return array{orders: list<array<string, mixed>>, files: list<array<string, mixed>>, problem_rows: list<array<string, mixed>>}
     */
    public function write(string $outputDir, string $runId, array $orders, array $unknownByCourier): array
    {
        if (! is_dir($outputDir) && ! mkdir($outputDir, 0755, true) && ! is_dir($outputDir)) {
            throw new RuntimeException('Unable to create output directory: '.$outputDir);
        }

        $successGroups = [];
        foreach (ManualSettlementScenarioCatalog::COURIER_CODES as $courier) {
            foreach (['LK', 'MY'] as $market) {
                $successGroups[$courier][$market] = [];
            }
        }

        foreach ($orders as $index => $order) {
            $orders[$index]['filename'] = null;
            $orders[$index]['row_number'] = null;
            $orders[$index]['file_role'] = 'none';
            $orders[$index]['file_status'] = null;

            if (($order['outcome'] ?? '') !== 'deliver') {
                continue;
            }

            $courier = (string) ($order['courier'] ?? '');
            $market = (string) ($order['market'] ?? '');
            $tracking = (string) ($order['tracking_number'] ?? '');
            if ($tracking === '' || ! isset($successGroups[$courier][$market])) {
                throw new RuntimeException('Deliverable order '.$order['key'].' has no courier waybill.');
            }

            $successGroups[$courier][$market][] = $index;
        }

        $files = [];
        foreach ($successGroups as $courier => $markets) {
            foreach ($markets as $market => $indexes) {
                if ($indexes === []) {
                    continue;
                }

                $matrix = [$this->headers($courier)];
                $rowNumber = 1;
                foreach ($indexes as $index) {
                    $rowNumber++;
                    $matrix[] = $this->dataRow(
                        $courier,
                        (string) $orders[$index]['tracking_number'],
                        (string) ($orders[$index]['order_number'] ?? ''),
                        $this->deliveredStatus($courier),
                        $rowNumber,
                    );
                    $orders[$index]['row_number'] = $rowNumber;
                    $orders[$index]['file_role'] = 'success';
                    $orders[$index]['file_status'] = $this->deliveredStatus($courier);
                }

                $basename = $this->basename($runId, $courier, $market, 'success');
                $csvPath = $this->writeCsv($outputDir, $basename.'.csv', $matrix);
                $xlsxPath = $this->writeXlsx($outputDir, $basename.'.xlsx', $matrix);
                foreach ($indexes as $index) {
                    $orders[$index]['filename'] = $csvPath;
                }

                $parsed = $this->assertParsed($courier, $csvPath, count($indexes), true);
                $this->assertParsed($courier, $xlsxPath, count($indexes), true);
                $files[] = [
                    'role' => 'success',
                    'courier' => $courier,
                    'market' => $market,
                    'format_id' => $parsed['format_id'],
                    'csv_path' => $csvPath,
                    'xlsx_path' => $xlsxPath,
                    'row_count' => count($indexes),
                    'currencies' => array_values(array_unique(array_map(
                        static fn (int $index): string => (string) $orders[$index]['currency'],
                        $indexes
                    ))),
                    'financial_columns_persisted_by_parser' => false,
                ];
            }
        }

        $problemRows = [];
        foreach (ManualSettlementScenarioCatalog::COURIER_CODES as $courier) {
            $built = $this->buildProblemFile($outputDir, $runId, $courier, $orders, $unknownByCourier[$courier] ?? '');
            $files[] = $built['file'];
            $problemRows = array_merge($problemRows, $built['rows']);
            foreach ($built['order_placements'] as $placement) {
                $index = $placement['index'];
                if ($orders[$index]['file_role'] === 'none') {
                    $orders[$index]['filename'] = $placement['filename'];
                    $orders[$index]['row_number'] = $placement['row_number'];
                    $orders[$index]['file_role'] = 'problem';
                    $orders[$index]['file_status'] = $placement['file_status'];
                }
            }
        }

        $this->assertSuccessFilesExcludeProblemRows($files, $orders, $problemRows);

        return [
            'orders' => $orders,
            'files' => $files,
            'problem_rows' => $problemRows,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return array{file: array<string, mixed>, rows: list<array<string, mixed>>, order_placements: list<array<string, mixed>>}
     */
    private function buildProblemFile(
        string $outputDir,
        string $runId,
        string $courier,
        array $orders,
        string $unknownTracking,
    ): array {
        $successTracking = $this->firstTracking($orders, $courier, 'deliver');
        $otherTracking = $this->firstTracking($orders, null, 'deliver', $courier);
        $nonDelivered = $this->firstOrderIndex($orders, $courier, 'non_delivered')
            ?? $this->firstOrderIndex($orders, $courier, 'return_candidate');

        if ($successTracking === null || $otherTracking === null || $nonDelivered === null || $unknownTracking === '') {
            throw new RuntimeException(
                'Cannot build a '.$courier.' problem file. A success waybill, another service waybill, an unknown waybill, and a non-delivered waybill are all required.'
            );
        }

        $this->waybills->assertAllowed($unknownTracking);
        $nonDeliveredTracking = (string) $orders[$nonDelivered]['tracking_number'];
        $nonDeliveredStatus = $this->nonDeliveredStatus($courier);

        $entries = [
            ['kind' => 'duplicate', 'tracking' => $successTracking, 'status' => $this->deliveredStatus($courier), 'order_index' => null],
            ['kind' => 'unmatched', 'tracking' => $unknownTracking, 'status' => $this->deliveredStatus($courier), 'order_index' => null],
            ['kind' => 'non_delivered', 'tracking' => $nonDeliveredTracking, 'status' => $nonDeliveredStatus, 'order_index' => $nonDelivered],
            ['kind' => 'service_mismatch', 'tracking' => $otherTracking, 'status' => $this->deliveredStatus($courier), 'order_index' => null],
        ];

        $matrix = [$this->headers($courier)];
        $rows = [];
        $placements = [];
        foreach ($entries as $entry) {
            $rowNumber = count($matrix) + 1;
            $matrix[] = $this->dataRow($courier, $entry['tracking'], '', $entry['status'], $rowNumber);
            $rows[] = [
                'kind' => $entry['kind'],
                'courier' => $courier,
                'tracking_number' => $entry['tracking'],
                'file_status' => $entry['status'],
                'row_number' => $rowNumber,
                'eligible_for_matching' => $this->statusIsDelivered($entry['status']),
            ];
            if ($entry['order_index'] !== null) {
                $placements[] = [
                    'index' => $entry['order_index'],
                    'row_number' => $rowNumber,
                    'file_status' => $entry['status'],
                ];
            }
        }

        $basename = $this->basename($runId, $courier, null, 'problems');
        $csvPath = $this->writeCsv($outputDir, $basename.'.csv', $matrix);
        $xlsxPath = $this->writeXlsx($outputDir, $basename.'.xlsx', $matrix);
        foreach ($placements as &$placement) {
            $placement['filename'] = $csvPath;
        }
        unset($placement);

        foreach ($rows as &$row) {
            $row['filename'] = $csvPath;
        }
        unset($row);

        $parsed = $this->assertParsed($courier, $csvPath, 4, false);
        $this->assertParsed($courier, $xlsxPath, 4, false);

        return [
            'file' => [
                'role' => 'problem',
                'courier' => $courier,
                'market' => null,
                'format_id' => $parsed['format_id'],
                'csv_path' => $csvPath,
                'xlsx_path' => $xlsxPath,
                'row_count' => 4,
                'financial_columns_persisted_by_parser' => false,
            ],
            'rows' => $rows,
            'order_placements' => $placements,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @param  list<array<string, mixed>>  $orders
     * @param  list<array<string, mixed>>  $problemRows
     */
    private function assertSuccessFilesExcludeProblemRows(array $files, array $orders, array $problemRows): void
    {
        foreach ($files as $file) {
            if (($file['role'] ?? '') !== 'success') {
                continue;
            }

            $currencies = $file['currencies'] ?? [];
            if (count($currencies) !== 1) {
                throw new RuntimeException('Success file '.$file['csv_path'].' mixes currencies.');
            }
        }

        $successTrackings = [];
        foreach ($orders as $order) {
            if (($order['file_role'] ?? '') !== 'success') {
                continue;
            }
            $successTrackings[(string) $order['tracking_number']] = (string) $order['filename'];
        }

        foreach ($problemRows as $row) {
            if (($row['kind'] ?? '') === 'duplicate') {
                continue;
            }
            $tracking = (string) $row['tracking_number'];
            if (isset($successTrackings[$tracking]) && ($row['kind'] ?? '') !== 'service_mismatch') {
                throw new RuntimeException(
                    'Problem row '.$tracking.' was also placed in success file '.$successTrackings[$tracking].'.'
                );
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     */
    private function firstTracking(array $orders, ?string $courier, string $outcome, ?string $exceptCourier = null): ?string
    {
        foreach ($orders as $order) {
            if (($order['outcome'] ?? '') !== $outcome) {
                continue;
            }
            if ($courier !== null && ($order['courier'] ?? '') !== $courier) {
                continue;
            }
            if ($exceptCourier !== null && ($order['courier'] ?? '') === $exceptCourier) {
                continue;
            }
            $tracking = (string) ($order['tracking_number'] ?? '');
            if ($tracking !== '') {
                return $tracking;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     */
    private function firstOrderIndex(array $orders, string $courier, string $outcome): ?int
    {
        foreach ($orders as $index => $order) {
            if (($order['courier'] ?? '') === $courier && ($order['outcome'] ?? '') === $outcome) {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function headers(string $courier): array
    {
        $template = match ($courier) {
            'ROYAL' => $this->royalParser->templateCsv(),
            'TRANSEXPRESS' => $this->transExpressParser->templateCsv(),
            'FARDAR' => $this->fardarParser->templateCsv(),
            default => throw new RuntimeException('Unsupported courier "'.$courier.'".'),
        };

        $line = strtok($template, "\n");
        if (! is_string($line) || trim($line) === '') {
            throw new RuntimeException('Parser template for '.$courier.' has no header.');
        }

        return str_getcsv($line);
    }

    /**
     * @return list<string>
     */
    private function dataRow(string $courier, string $waybill, string $orderNumber, string $status, int $seed): array
    {
        return match ($courier) {
            'ROYAL' => [
                $waybill,
                $orderNumber,
                'MANSETTLE Business',
                'MANSETTLE Name',
                'mansettle@example.invalid',
                '0.00',
                '0.00',
                '0.00',
                '0.5',
                'Colombo',
                'MANSETTLE parcel '.$seed,
                $status,
            ],
            'TRANSEXPRESS' => [
                now()->format('Y-m-d H:i:s'),
                $waybill,
                $orderNumber,
                'TRA-MS-'.$seed,
                '0',
                '0',
                '0.00',
                '0.00',
                '0',
                '0.00',
                '0.5',
                $status,
            ],
            'FARDAR' => [
                $waybill,
                $orderNumber,
                '1',
                'MANSETTLE Client (0)',
                ' '.now()->format('Y-m-d H:i:s'),
                ' '.now()->format('Y-m-d H:i:s'),
                'MANSETTLE parcel '.$seed,
                'MANSETTLE Agent (0)',
                $status,
                '0.00',
                '0.00',
                '0',
                '0.00',
            ],
            default => throw new RuntimeException('Unsupported courier "'.$courier.'".'),
        };
    }

    private function deliveredStatus(string $courier): string
    {
        return $courier === 'ROYAL' ? 'DELIVERED' : 'Delivered';
    }

    private function nonDeliveredStatus(string $courier): string
    {
        return $courier === 'ROYAL' ? 'RETURNED TO MERCHANT' : 'Returned';
    }

    private function statusIsDelivered(string $status): bool
    {
        $normalized = strtoupper(trim(preg_replace('/\s+/', ' ', $status) ?? $status));

        return $normalized === 'DELIVERED';
    }

    private function basename(string $runId, string $courier, ?string $market, string $role): string
    {
        $safeRun = preg_replace('/[^A-Za-z0-9_-]/', '', $runId) ?? 'run';
        $courierSlug = strtolower($courier);

        if ($market === null) {
            return 'mansettle_'.$safeRun.'_'.$courierSlug.'_'.$role;
        }

        return 'mansettle_'.$safeRun.'_'.$courierSlug.'_'.strtolower($market).'_'.$role;
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeCsv(string $directory, string $filename, array $matrix): string
    {
        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write CSV at '.$path);
        }

        try {
            foreach ($matrix as $row) {
                fputcsv($handle, $row);
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeXlsx(string $directory, string $filename, array $matrix): string
    {
        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $this->xlsxWriter->write($path, ['Invoice' => $matrix]);

        return $path;
    }

    /**
     * @return array{format_id: string, rows: list<array<string, mixed>>}
     */
    private function assertParsed(string $courier, string $path, int $expectedRows, bool $successFile): array
    {
        $parser = match ($courier) {
            'ROYAL' => $this->royalParser,
            'TRANSEXPRESS' => $this->transExpressParser,
            'FARDAR' => $this->fardarParser,
            default => throw new RuntimeException('Unsupported courier "'.$courier.'".'),
        };

        $parsed = $parser->parse(new UploadedFile($path, basename($path), null, null, true));
        $rows = $parsed['rows'] ?? [];
        if (count($rows) !== $expectedRows) {
            throw new RuntimeException($courier.' file '.basename($path).' parsed '.count($rows).' rows, expected '.$expectedRows.'.');
        }

        if (($parsed['file_has_cod_amounts'] ?? true) !== false || ($parsed['file_has_delivery_charges'] ?? true) !== false) {
            throw new RuntimeException($courier.' parser unexpectedly kept financial columns for '.basename($path).'.');
        }

        foreach ($rows as $row) {
            if (($row['collected_cod'] ?? null) !== null || ($row['delivery_charge'] ?? null) !== null) {
                throw new RuntimeException($courier.' parser persisted a financial amount for '.basename($path).'.');
            }
        }

        if ($successFile) {
            foreach ($rows as $row) {
                if (($row['eligible_for_matching'] ?? false) !== true) {
                    throw new RuntimeException('Success file '.basename($path).' contains a non-eligible row.');
                }
            }
        }

        return [
            'format_id' => $parser->formatId(),
            'rows' => $rows,
        ];
    }
}
