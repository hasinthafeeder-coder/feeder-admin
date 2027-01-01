<?php

namespace Tests\Unit\Payment;

use Feeder\Core\Services\Courier\ReceiptImport\CourierReportOutcomeClassifier;
use PHPUnit\Framework\TestCase;

class CourierReportOutcomeClassifierTest extends TestCase
{
    public function test_unknown_courier_statuses_are_ambiguous_and_are_not_returned(): void
    {
        $classifier = new CourierReportOutcomeClassifier;

        foreach (['In Transit', 'UNDELIVERED', 'DELIVERED TO CUSTOMER', 'OUT FOR DELIVERY', 'PENDING'] as $status) {
            $result = $classifier->classify($status);

            $this->assertTrue($result['ambiguous'], $status);
            $this->assertNull($result['outcome'], $status);
        }
    }

    public function test_known_delivered_and_return_tokens_keep_their_outcomes(): void
    {
        $classifier = new CourierReportOutcomeClassifier;

        $this->assertSame(
            CourierReportOutcomeClassifier::DELIVERED,
            $classifier->classify('  delivered  ')['outcome']
        );
        $this->assertSame(
            CourierReportOutcomeClassifier::RETURNED,
            $classifier->classify('RETURNED TO MERCHANT')['outcome']
        );
        $this->assertSame(
            CourierReportOutcomeClassifier::RETURNED,
            $classifier->classify('Returned')['outcome']
        );
    }
}
