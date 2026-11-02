<?php

namespace App\Console\Commands;

use App\Services\Settlement\AdminIntroducerBonusMonthlyGenerationService;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\User;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Monthly introducer bonus generation for each eligible market.
 *
 * Calls AdminIntroducerBonusMonthlyGenerationService, which calls
 * IntroducerBonusMonthlySettlementService for the previous completed month in
 * each market timezone. It does not record payments or touch supplier or
 * reseller settlements. An existing batch is left unchanged.
 */
class ProcessMonthlyIntroducerBonusCommand extends Command
{
    protected $signature = 'settlement:process-monthly-introducer-bonus
                            {--actor= : User id recorded as generated_by (defaults to feeder.settlement.scheduled_actor_user_id)}';

    protected $description = 'Generate introducer bonus batches for the previous completed month in each market timezone';

    public function handle(AdminIntroducerBonusMonthlyGenerationService $generation): int
    {
        try {
            $actor = $this->resolveActor();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Starting monthly introducer bonus generation.');
        $this->line('Actor user id: '.$actor->id);
        $this->line('Generation source: '.IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED);

        try {
            $result = $generation->generate($actor, IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED);
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($result['markets'] ?? [] as $marketResult) {
            $status = (string) ($marketResult['status'] ?? 'unknown');
            $label = strtoupper((string) ($marketResult['market_code'] ?? '?'));
            $period = (string) ($marketResult['period'] ?? 'n/a');

            if ($status === 'success') {
                $this->info(sprintf(
                    '[%s] success period=%s %s',
                    $label,
                    $period,
                    (string) ($marketResult['detail'] ?? ''),
                ));

                continue;
            }

            if ($status === 'skipped') {
                $this->warn(sprintf(
                    '[%s] skipped period=%s — %s',
                    $label,
                    $period,
                    (string) ($marketResult['detail'] ?? 'skipped'),
                ));

                continue;
            }

            $this->error(sprintf(
                '[%s] FAILED period=%s code=%s — %s',
                $label,
                $period,
                (string) ($marketResult['error_code'] ?? 'UNKNOWN'),
                (string) ($marketResult['error_message'] ?? $marketResult['detail'] ?? 'unknown failure'),
            ));
        }

        $this->newLine();
        $this->line((string) ($result['message'] ?? 'Monthly introducer bonus generation finished.'));

        $outcome = (string) ($result['outcome'] ?? 'failed');
        $failed = (int) ($result['failed_market_count'] ?? 0);

        if ($failed > 0 || in_array($outcome, ['failed', 'partial', 'busy'], true)) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function resolveActor(): User
    {
        $actorOption = $this->option('actor');
        $actorId = $actorOption !== null && $actorOption !== ''
            ? (int) $actorOption
            : (int) config('feeder.settlement.scheduled_actor_user_id');

        if ($actorId < 1) {
            throw new RuntimeException(
                'A settlement actor user id is required via --actor or FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID.',
            );
        }

        $actor = User::query()->find($actorId);

        if ($actor === null) {
            throw new RuntimeException('Settlement actor user ['.$actorId.'] was not found.');
        }

        return $actor;
    }
}
