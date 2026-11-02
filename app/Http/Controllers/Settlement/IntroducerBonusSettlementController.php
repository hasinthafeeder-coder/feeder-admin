<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminIntroducerBonusAuthorizationService;
use App\Services\Settlement\AdminIntroducerBonusBatchReadService;
use App\Services\Settlement\AdminIntroducerBonusSettlementReadService;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\User;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin monthly introducer bonus batches.
 *
 * Preview, explicit generation, unpaid rebuild, and one full payment.
 * Does not call supplier or reseller daily settlement processors.
 */
class IntroducerBonusSettlementController extends Controller
{
    public function __construct(
        private readonly AdminIntroducerBonusAuthorizationService $authorization,
        private readonly AdminIntroducerBonusBatchReadService $batchRead,
        private readonly AdminIntroducerBonusSettlementReadService $settlementRead,
        private readonly IntroducerBonusMonthlySettlementService $settlements,
    ) {}

    public function index(Request $request): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanView($actor);

        return view('pages.settlements.introducer-bonus.index', $this->pageData($actor, $request, false));
    }

    public function preview(Request $request): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerate($actor);

        return view('pages.settlements.introducer-bonus.index', $this->pageData($actor, $request, true));
    }

    public function generate(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerate($actor);
        $validated = $this->validatePeriod($request);
        $request->validate([
            'confirm_generate' => ['required', 'accepted'],
        ], [
            'confirm_generate.required' => 'Confirm that you want to generate this introducer bonus batch.',
            'confirm_generate.accepted' => 'Confirm that you want to generate this introducer bonus batch.',
        ]);

        $batch = $this->settlements->generate(
            (string) $validated['market_uuid'],
            (int) $validated['period_year'],
            (int) $validated['period_month'],
            $actor,
        );

        return redirect()
            ->route('settlements.introducer-bonus.batches.show', $batch)
            ->with('success', 'Introducer bonus batch '.$batch->batch_number.' was generated.');
    }

    public function show(Request $request, IntroducerBonusMonthlyBatch $batch): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanView($actor);

        $batch->load([
            'market.currency',
            'payment.recordedBy',
            'generatedBy',
            'rebuiltBy',
            'events.actor',
        ]);

        $lines = $batch->lines()
            ->with('introducer.profile')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return view('pages.settlements.introducer-bonus.show', [
            'batch' => $batch,
            'lines' => $lines,
            'introducers' => $this->settlementRead->batchIntroducers($batch),
            'canGenerate' => $this->authorization->canGenerate($actor),
            'canRecordPayment' => $this->authorization->canRecordPayment($actor),
        ]);
    }

    public function showReseller(Request $request, string $resellerUuid): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanView($actor);

        $reseller = User::withTrashed()->where('uuid', $resellerUuid)->first();

        if ($reseller === null) {
            abort(404);
        }

        return view('pages.settlements.introducer-bonus.reseller', array_merge(
            $this->settlementRead->resellerDetail($reseller),
            [
                'reseller' => $reseller,
                'canGenerate' => $this->authorization->canGenerate($actor),
            ],
        ));
    }

    public function rebuild(Request $request, IntroducerBonusMonthlyBatch $batch): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerate($actor);
        $request->validate([
            'confirm_rebuild' => ['required', 'accepted'],
        ], [
            'confirm_rebuild.required' => 'Confirm that you want to rebuild this unpaid introducer bonus batch.',
            'confirm_rebuild.accepted' => 'Confirm that you want to rebuild this unpaid introducer bonus batch.',
        ]);

        $rebuilt = $this->settlements->rebuild($batch, $actor);

        return redirect()
            ->route('settlements.introducer-bonus.batches.show', $rebuilt)
            ->with('success', 'Unpaid introducer bonus batch '.$rebuilt->batch_number.' was rebuilt.');
    }

    public function recordPayment(Request $request, IntroducerBonusMonthlyBatch $batch): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanRecordPayment($actor);

        $validated = $request->validate([
            'amount' => ['required', 'string', 'max:20'],
            'currency_code' => ['required', 'string', 'size:3'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['required', 'string', 'max:100'],
            'confirm_payment' => ['required', 'accepted'],
        ], [
            'confirm_payment.required' => 'Confirm that this payment is the full batch total.',
            'confirm_payment.accepted' => 'Confirm that this payment is the full batch total.',
        ]);

        $payment = $this->settlements->recordFullPayment(
            $batch,
            $actor,
            $validated['amount'],
            (string) $validated['currency_code'],
            (string) $validated['paid_on'],
            (string) $validated['reference'],
        );

        return redirect()
            ->route('settlements.introducer-bonus.batches.show', $batch)
            ->with('success', 'Full payment '.$payment->reference.' was recorded. This batch is now immutable.');
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(User $actor, Request $request, bool $allowDirectPreview): array
    {
        if ($allowDirectPreview && $this->previewRequested($request)) {
            $validated = $this->validatePreview($request);
            $preview = $this->settlements->preview(
                $validated['market_uuid'],
                $validated['period_year'],
                $validated['period_month'],
            );

            return array_merge(
                $this->indexData($actor, $request, [
                    'market_uuid' => $validated['market_uuid'],
                    'period_year' => (string) $validated['period_year'],
                    'period_month' => (string) $validated['period_month'],
                ], true, $validated['filters']),
                ['preview' => $preview],
            );
        }

        $filters = $this->validatedBatchFilters($request);
        $data = $this->indexData($actor, $request, [], false, $filters);

        if ($this->authorization->canGenerate($actor) && $this->filtersChooseMonth($filters)) {
            $data['preview'] = $this->settlements->preview(
                $filters['market_uuid'],
                (int) $filters['period_year'],
                (int) $filters['period_month'],
            );
            $data['period'] = [
                'market_uuid' => $filters['market_uuid'],
                'period_year' => $filters['period_year'],
                'period_month' => $filters['period_month'],
            ];
        }

        return $data;
    }

    /**
     * @param  array{market_uuid: string, period_year: string, period_month: string, status: string}  $filters
     */
    private function filtersChooseMonth(array $filters): bool
    {
        return $filters['market_uuid'] !== ''
            && $filters['period_year'] !== ''
            && $filters['period_month'] !== '';
    }

    /**
     * Batch history is independent of a direct preview request. That period is
     * appended to pagination only after it was actually submitted.
     *
     * @param  array<string, mixed>  $period
     * @param  array<string, string>|null  $filters
     * @return array<string, mixed>
     */
    private function indexData(
        User $actor,
        Request $request,
        array $period = [],
        bool $previewActive = false,
        ?array $filters = null,
    ): array {
        $filters ??= $this->validatedBatchFilters($request);
        $persist = $previewActive ? [
            'market_uuid' => (string) ($period['market_uuid'] ?? ''),
            'period_year' => (string) ($period['period_year'] ?? ''),
            'period_month' => (string) ($period['period_month'] ?? ''),
        ] : [];

        return [
            'batches' => $this->batchRead->paginate($filters, $persist),
            'markets' => Market::query()
                ->with('currency')
                ->where('is_active', true)
                ->orderBy('code')
                ->get(),
            'canGenerate' => $this->authorization->canGenerate($actor),
            'period' => [
                'market_uuid' => (string) ($period['market_uuid'] ?? old('market_uuid', '')),
                'period_year' => (string) ($period['period_year'] ?? old('period_year', now()->year)),
                'period_month' => (string) ($period['period_month'] ?? old('period_month', now()->month)),
            ],
            'batchFilters' => $filters,
            'batchFiltersActive' => $this->batchRead->hasActiveFilters($filters),
            'resellerSearch' => $this->resellerSearch($request),
            'resellerOverview' => $this->settlementRead->resellerOverview($this->resellerSearch($request)),
        ];
    }

    private function previewRequested(Request $request): bool
    {
        return $request->isMethod('POST') || $request->filled('market_uuid');
    }

    /**
     * @return array{market_uuid: string, period_year: int, period_month: int}
     */
    private function validatePeriod(Request $request): array
    {
        $validated = $request->validate([
            'market_uuid' => ['required', 'string'],
            'period_year' => ['required', 'integer', 'between:2000,2100'],
            'period_month' => ['required', 'integer', 'between:1,12'],
        ]);

        return [
            'market_uuid' => (string) $validated['market_uuid'],
            'period_year' => (int) $validated['period_year'],
            'period_month' => (int) $validated['period_month'],
        ];
    }

    /**
     * @return array{market_uuid: string, period_year: int, period_month: int, filters: array{market_uuid: string, period_year: string, period_month: string, status: string}}
     */
    private function validatePreview(Request $request): array
    {
        $this->prepareBatchFilterInput($request);

        $validated = $request->validate(array_merge([
            'market_uuid' => ['required', 'string'],
            'period_year' => ['required', 'integer', 'between:2000,2100'],
            'period_month' => ['required', 'integer', 'between:1,12'],
        ], $this->batchFilterRules()));

        return [
            'market_uuid' => (string) $validated['market_uuid'],
            'period_year' => (int) $validated['period_year'],
            'period_month' => (int) $validated['period_month'],
            'filters' => $this->filtersFromValidated($validated),
        ];
    }

    /**
     * @return array{market_uuid: string, period_year: string, period_month: string, status: string}
     */
    private function validatedBatchFilters(Request $request): array
    {
        $this->prepareBatchFilterInput($request);

        return $this->filtersFromValidated($request->validate($this->batchFilterRules()));
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function batchFilterRules(): array
    {
        return [
            'batch_market_uuid' => ['nullable', 'string', 'max:64'],
            'batch_period_year' => ['nullable', 'integer', 'between:2000,2100'],
            'batch_period_month' => ['nullable', 'integer', 'between:1,12'],
            'batch_status' => ['nullable', 'string', Rule::in([
                IntroducerBonusMonthlyBatch::STATUS_GENERATED,
                IntroducerBonusMonthlyBatch::STATUS_PAID,
            ])],
        ];
    }

    private function prepareBatchFilterInput(Request $request): void
    {
        $merged = [];

        foreach (['batch_market_uuid', 'batch_period_year', 'batch_period_month', 'batch_status'] as $key) {
            if ($request->input($key) === '') {
                $merged[$key] = null;
            }
        }

        $status = $merged['batch_status'] ?? $request->input('batch_status');

        if (is_string($status) && trim($status) !== '') {
            $merged['batch_status'] = strtoupper(trim($status));
        }

        if ($merged !== []) {
            $request->merge($merged);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{market_uuid: string, period_year: string, period_month: string, status: string}
     */
    private function filtersFromValidated(array $validated): array
    {
        return $this->batchRead->normalize([
            'market_uuid' => $validated['batch_market_uuid'] ?? '',
            'period_year' => $validated['batch_period_year'] ?? '',
            'period_month' => $validated['batch_period_month'] ?? '',
            'status' => $validated['batch_status'] ?? '',
        ]);
    }

    private function resellerSearch(Request $request): string
    {
        $search = $request->query('reseller_search');

        if (! is_string($search)) {
            return '';
        }

        return mb_substr(trim($search), 0, 100);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403, 'Forbidden: You do not have permission to access this resource.');
        }

        return $actor;
    }
}
