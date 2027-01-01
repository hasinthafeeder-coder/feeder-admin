<?php

namespace Tests\Feature\Integration;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class IntegrationWebhookScheduleTest extends TestCase
{
    public function test_webhook_dispatch_and_nonce_purge_commands_are_registered(): void
    {
        $this->assertArrayHasKey('integration:dispatch-webhooks', Artisan::all());
        $this->assertArrayHasKey('integration:purge-nonces', Artisan::all());
        $this->assertArrayHasKey('integration:create-client', Artisan::all());

        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            static fn ($scheduled): bool => str_contains((string) ($scheduled->command ?? ''), 'integration:dispatch-webhooks')
        ));
        $this->assertTrue($events->contains(
            static fn ($scheduled): bool => str_contains((string) ($scheduled->command ?? ''), 'integration:purge-nonces')
        ));
    }
}
