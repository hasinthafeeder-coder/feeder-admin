<?php

namespace App\Services\LoadTest;

use RuntimeException;

/**
 * Native courier invoice rows for the existing receipt parsers.
 *
 * Amounts are the values the file itself supplies. They are not copied
 * from order snapshots.
 */
final class LoadTestCourierCsv
{
    /**
     * @param  list<array{tracking: string, business_date: string, currency: string, gross: string, charge: string, delivered: bool}>  $rows
     */
    public function render(string $courierCode, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException('Unable to build a courier CSV.');
        }

        fputcsv($handle, $this->headers($courierCode));
        foreach ($rows as $row) {
            $status = $row['delivered'] ? 'DELIVERED' : 'FAILED';
            fputcsv($handle, match (strtoupper($courierCode)) {
                'ROYAL' => [$row['tracking'], $status, $row['gross'], $row['charge'], $row['currency'], $row['business_date']],
                'TRANSEXPRESS' => [$row['tracking'], $status, $row['gross'], $row['charge'], $row['currency'], $row['business_date']],
                'FARDAR' => [$row['tracking'], $status, $row['gross'], $row['charge'], $row['currency'], $row['business_date']],
                default => throw new RuntimeException('Unsupported courier CSV '.$courierCode.'.'),
            });
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        if (! is_string($csv) || $csv === '') {
            throw new RuntimeException('Courier CSV '.$courierCode.' was empty.');
        }

        return $csv;
    }

    /**
     * @return list<string>
     */
    private function headers(string $courierCode): array
    {
        return match (strtoupper($courierCode)) {
            'ROYAL' => ['Waybill Number', 'Status', 'Collected COD', 'Delivery Charge', 'Currency', 'Business Date'],
            'TRANSEXPRESS' => ['Waybill ID', 'Order Status', 'Collected COD', 'Delivery Charge', 'Currency', 'Business Date'],
            'FARDAR' => ['Waybill ID', 'Delivery Status', 'Amount', 'Delivery Fee', 'Currency', 'Business Date'],
            default => throw new RuntimeException('Unsupported courier CSV '.$courierCode.'.'),
        };
    }
}
