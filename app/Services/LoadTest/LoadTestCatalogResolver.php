<?php

namespace App\Services\LoadTest;

use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\SupplierCourierAccount;
use Feeder\Core\Models\User;
use Feeder\Core\Services\ResellerSupplierAssignmentService;
use Feeder\Core\Services\StockService;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Binds the deterministic plan to existing markets, couriers, suppliers, and stock.
 *
 * Malaysia bookings stay on Royal Express because that is the only courier
 * account present for Malaysian suppliers. The binder does not create stock.
 *
 * Sri Lankan FARDAR and TransExpress accounts can belong to one supplier, so
 * their variants share one stock balance. Selection reserves each consuming
 * order against that balance. An order whose planned courier is already
 * reserved out moves to another Sri Lankan courier that still has stock.
 */
final class LoadTestCatalogResolver
{
    public function __construct(
        private readonly StockService $stock,
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly LoadTestOrderPlan $plan,
        private readonly ResellerSupplierAssignmentService $assignments,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return array{
     *     admin: User,
     *     markets: array<string, Market>,
     *     couriers: array<string, array{courier: Courier, service: CourierService, city: CourierCity}>,
     *     specs: list<array<string, mixed>>,
     *     courier_retargets: int
     * }
     */
    public function bind(array $specs): array
    {
        $context = $this->bindingContext();
        $bound = $this->bindSpecs(
            $specs,
            $context['pools'],
            $context['entries'],
            $context['remaining'],
            $context['active_supplier_ids'],
        );

        return [
            'admin' => $context['admin'],
            'markets' => $context['markets'],
            'couriers' => $context['couriers'],
            'specs' => $bound['specs'],
            'courier_retargets' => $bound['courier_retargets'],
        ];
    }

    /**
     * Catalog pools and current available stock. This does not reserve or write stock.
     *
     * @return array{
     *     admin: User,
     *     markets: array<string, Market>,
     *     couriers: array<string, array{courier: Courier, service: CourierService, city: CourierCity}>,
     *     pools: array<string, array<string, list<int>>>,
     *     entries: array<int, array{supplier_id: int, cost: float, selling_price: float}>,
     *     remaining: array<int, int>,
     *     active_supplier_ids: list<int>
     * }
     */
    public function bindingContext(): array
    {
        $markets = $this->markets();
        $admin = $this->admin();
        $couriers = $this->couriers();
        [$pools, $entries, $remaining, $activeSupplierIds] = $this->pools($markets, $couriers);

        return [
            'admin' => $admin,
            'markets' => $markets,
            'couriers' => $couriers,
            'pools' => $pools,
            'entries' => $entries,
            'remaining' => $remaining,
            'active_supplier_ids' => $activeSupplierIds,
        ];
    }

    /**
     * Keep a saved binding when its supplier, courier account, and stock still fit.
     *
     * Persisted markers are not reserved again. Their stock is already reflected
     * in the available balance. An unpersisted binding that no longer fits is
     * rebound against the same ledger, or the existing stock error is raised.
     *
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, true>  $persistedMarkers
     * @param  array<string, array<string, list<int>>>  $pools
     * @param  array<int, array{supplier_id: int, cost: float, selling_price: float}>  $entries
     * @param  array<int, int>  $remaining
     * @param  list<int>  $activeSupplierIds
     * @return list<array<string, mixed>>
     */
    public function applyCheckpointBindings(
        array $specs,
        array $persistedMarkers,
        array $pools,
        array $entries,
        array $remaining,
        array $activeSupplierIds,
    ): array {
        $ledger = new LoadTestStockLedger($remaining);
        $activeLookup = [];
        foreach ($activeSupplierIds as $supplierId) {
            $activeLookup[(int) $supplierId] = true;
        }

        foreach ($specs as $index => $spec) {
            if (isset($persistedMarkers[$spec['marker']])) {
                continue;
            }

            if ($this->savedBindingFits($spec, $pools, $entries, $ledger, $activeLookup)) {
                $this->takeSavedBinding($spec, $ledger);
                $specs[$index]['selling_price'] = ($spec['payment'] ?? null) === 'negative_gross' ? 1.0 : null;

                continue;
            }

            $rebound = $this->bindSpecs([$spec], $pools, $entries, [], $activeSupplierIds, $ledger);
            $specs[$index] = $rebound['specs'][0];
        }

        return $specs;
    }

    /**
     * Reserve catalog stock for an already-built plan.
     *
     * The ledger starts at the current available quantity and shrinks as each
     * earlier consuming order is bound. Later orders never see the initial stock.
     *
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, array<string, list<int>>>  $pools
     * @param  array<int, array{supplier_id: int, cost: float, selling_price: float}>  $entries
     * @param  array<int, int>  $remaining
     * @param  list<int>|null  $activeSupplierIds  Null keeps every supplier already present in the pools.
     * @return array{specs: list<array<string, mixed>>, courier_retargets: int}
     */
    public function bindSpecs(
        array $specs,
        array $pools,
        array $entries,
        array $remaining,
        ?array $activeSupplierIds = null,
        ?LoadTestStockLedger $ledger = null,
    ): array {
        $ledger ??= new LoadTestStockLedger($remaining);
        $retargets = 0;
        $activeLookup = null;
        if ($activeSupplierIds !== null) {
            $activeLookup = [];
            foreach ($activeSupplierIds as $supplierId) {
                $activeLookup[(int) $supplierId] = true;
            }
        }

        foreach ($specs as $index => $spec) {
            $market = (string) $spec['market'];
            $courier = $spec['courier'];
            $poolKey = is_string($courier) && $courier !== '' ? $courier : '*';
            $picked = null;
            $chosenPool = $poolKey;
            $poolHadEligibleAccount = $activeLookup === null;

            foreach ($this->poolCandidates($market, $poolKey) as $candidate) {
                $candidateIds = $pools[$market][$candidate] ?? [];
                if ($activeLookup !== null && $this->poolHasActiveSupplier($candidateIds, $entries, $activeLookup)) {
                    $poolHadEligibleAccount = true;
                }
                $picked = $this->pick(
                    $candidateIds,
                    $entries,
                    $ledger,
                    (int) $spec['lines'],
                    (int) $spec['quantity'],
                    $this->plan->consumesStock($spec),
                    (string) $spec['payment'],
                    $activeLookup,
                );
                if ($picked !== null) {
                    $chosenPool = $candidate;
                    break;
                }
            }

            if ($picked === null) {
                if (! $poolHadEligibleAccount) {
                    throw new RuntimeException(
                        'No active supplier account is eligible for '.$market.' order sequence '.$spec['sequence'].'. Refusing to create the order.'
                    );
                }

                throw new RuntimeException(
                    'No '.$market.' variant with enough stock and a '
                    .($poolKey === '*' ? 'catalog product' : $poolKey.' courier account')
                    .' for order sequence '.$spec['sequence'].'.'
                );
            }

            if ($chosenPool !== $poolKey) {
                $specs[$index] = $this->plan->retargetCourier($specs[$index], $chosenPool);
                $retargets++;
            }

            $specs[$index]['supplier_id'] = $picked['supplier_id'];
            $specs[$index]['variant_ids'] = $picked['variant_ids'];
            $specs[$index]['selling_price'] = $spec['payment'] === 'negative_gross' ? 1.0 : null;
        }

        return [
            'specs' => $specs,
            'courier_retargets' => $retargets,
        ];
    }

    /**
     * @return array<string, Market>
     */
    private function markets(): array
    {
        $markets = Market::query()
            ->with(['currency', 'country'])
            ->whereIn('code', ['lk', 'my'])
            ->get()
            ->keyBy(fn (Market $market): string => strtolower((string) $market->code));

        foreach (['lk' => 'Asia/Colombo', 'my' => 'Asia/Kuala_Lumpur'] as $code => $timezone) {
            $market = $markets->get($code);
            if (! $market instanceof Market || ! $market->is_active) {
                throw new RuntimeException('Active '.$code.' market is required for the load test.');
            }
            if ($market->currency === null || ! $market->currency->is_active) {
                throw new RuntimeException('Market '.$code.' does not have an active currency.');
            }
            $resolved = $this->businessDates->timezoneFor($market);
            if ($resolved !== $timezone) {
                throw new RuntimeException('Market '.$code.' timezone is '.$resolved.', expected '.$timezone.'.');
            }
        }

        return [
            'lk' => $markets->get('lk'),
            'my' => $markets->get('my'),
        ];
    }

    private function admin(): User
    {
        $admin = User::query()
            ->where('user_type', UserType::SUPER_ADMIN->value)
            ->orderBy('id')
            ->first();

        if (! $admin instanceof User) {
            throw new RuntimeException('A super admin user is required to approve load-test resellers and confirm receipts.');
        }

        return $admin;
    }

    /**
     * @return array<string, array{courier: Courier, service: CourierService, city: CourierCity}>
     */
    private function couriers(): array
    {
        $resolved = [];
        foreach (LoadTestOrderPlan::LK_COURIERS as $code) {
            $courier = Courier::query()->where('code', $code)->first();
            $service = $courier === null
                ? null
                : CourierService::query()
                    ->where('courier_id', $courier->id)
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->first();
            $city = $courier === null
                ? null
                : CourierCity::query()
                    ->where('courier_id', $courier->id)
                    ->orderBy('id')
                    ->first();

            if (! $courier instanceof Courier || ! $service instanceof CourierService || ! $city instanceof CourierCity) {
                throw new RuntimeException('Courier '.$code.' is missing an active service or city.');
            }

            $resolved[$code] = [
                'courier' => $courier,
                'service' => $service,
                'city' => $city,
            ];
        }

        return $resolved;
    }

    /**
     * @param  array<string, Market>  $markets
     * @param  array<string, array{courier: Courier, service: CourierService, city: CourierCity}>  $couriers
     * @return array{
     *     0: array<string, array<string, list<int>>>,
     *     1: array<int, array{supplier_id: int, cost: float, selling_price: float}>,
     *     2: array<int, int>,
     *     3: list<int>
     * }
     */
    private function pools(array $markets, array $couriers): array
    {
        $marketIds = [
            'lk' => (int) $markets['lk']->id,
            'my' => (int) $markets['my']->id,
        ];

        /** @var Collection<int, ProductVariant> $variants */
        $variants = ProductVariant::query()
            ->with('product')
            ->whereHas('product', function ($query) use ($marketIds): void {
                $query->whereIn('market_id', array_values($marketIds))
                    ->where('status', ProductStatus::ACTIVE->value);
            })
            ->whereNotNull('barcode')
            ->where('barcode', '!=', '')
            ->where('cost', '>', 0)
            ->whereNotNull('company_commission')
            ->orderBy('id')
            ->get();

        $available = [];
        foreach (array_chunk($variants->pluck('id')->map(fn ($id): int => (int) $id)->all(), 400) as $chunk) {
            $available += $this->stock->availableQuantitiesForVariants($chunk);
        }

        $supplierIds = $variants
            ->map(fn (ProductVariant $variant): int => (int) $variant->product->supplier_id)
            ->unique()
            ->values()
            ->all();
        $activeSupplierIds = $this->assignments->activeSupplierIds($supplierIds);
        $activeLookup = array_fill_keys($activeSupplierIds, true);

        $accounts = SupplierCourierAccount::query()
            ->with('courier')
            ->where('is_active', true)
            ->whereIn('supplier_id', $supplierIds)
            ->get();

        $courierBySupplier = [];
        foreach ($accounts as $account) {
            $code = strtoupper((string) ($account->courier?->code ?? ''));
            if ($code !== '') {
                $courierBySupplier[(int) $account->supplier_id][$code] = true;
            }
        }

        $pools = ['lk' => ['*' => []], 'my' => ['*' => []]];
        foreach (array_keys($couriers) as $code) {
            $pools['lk'][$code] = [];
            $pools['my'][$code] = [];
        }

        $entries = [];
        $remaining = [];

        foreach ($variants as $variant) {
            $marketCode = array_search((int) $variant->product->market_id, $marketIds, true);
            if (! is_string($marketCode)) {
                continue;
            }

            $variantId = (int) $variant->id;
            $supplierId = (int) $variant->product->supplier_id;
            if (! isset($activeLookup[$supplierId])) {
                continue;
            }
            $entries[$variantId] = [
                'supplier_id' => $supplierId,
                'cost' => (float) $variant->cost,
                'selling_price' => (float) $variant->selling_price,
            ];
            $remaining[$variantId] = (int) ($available[$variantId] ?? 0);
            $pools[$marketCode]['*'][] = $variantId;
            foreach (array_keys($courierBySupplier[$supplierId] ?? []) as $code) {
                if (isset($pools[$marketCode][$code])) {
                    $pools[$marketCode][$code][] = $variantId;
                }
            }
        }

        return [$pools, $entries, $remaining, $activeSupplierIds];
    }

    /**
     * @return list<string>
     */
    private function poolCandidates(string $market, string $poolKey): array
    {
        if ($poolKey === '*' || $market !== 'lk') {
            return [$poolKey];
        }

        return array_values(array_unique(array_merge([$poolKey], LoadTestOrderPlan::LK_COURIERS)));
    }

    /**
     * @param  list<int>  $variantIds
     * @param  array<int, array{supplier_id: int, cost: float, selling_price: float}>  $entries
     * @param  array<int, true>|null  $activeLookup
     * @return array{supplier_id: int, variant_ids: list<int>}|null
     */
    private function pick(
        array $variantIds,
        array $entries,
        LoadTestStockLedger $ledger,
        int $lines,
        int $quantity,
        bool $consumes,
        string $payment,
        ?array $activeLookup = null,
    ): ?array {
        $bySupplier = [];
        foreach ($variantIds as $variantId) {
            if (! isset($entries[$variantId])) {
                continue;
            }
            $supplierId = (int) $entries[$variantId]['supplier_id'];
            if ($activeLookup !== null && ! isset($activeLookup[$supplierId])) {
                continue;
            }
            $bySupplier[$supplierId][] = $variantId;
        }

        foreach ($bySupplier as $supplierId => $ids) {
            $chosen = [];
            foreach ($ids as $variantId) {
                if (! $this->variantFitsPayment($entries[$variantId], $payment)) {
                    continue;
                }
                if (! $ledger->accepts($variantId, $quantity, $consumes)) {
                    continue;
                }
                $chosen[] = $variantId;
                if (count($chosen) === $lines) {
                    break;
                }
            }

            if (count($chosen) !== $lines) {
                continue;
            }

            foreach ($chosen as $variantId) {
                $ledger->take($variantId, $quantity, $consumes);
            }

            return [
                'supplier_id' => (int) $supplierId,
                'variant_ids' => $chosen,
            ];
        }

        return null;
    }

    /**
     * @param  list<int>  $variantIds
     * @param  array<int, array{supplier_id: int, cost: float, selling_price: float}>  $entries
     * @param  array<int, true>  $activeLookup
     */
    private function poolHasActiveSupplier(array $variantIds, array $entries, array $activeLookup): bool
    {
        foreach ($variantIds as $variantId) {
            if (! isset($entries[$variantId])) {
                continue;
            }
            if (isset($activeLookup[(int) $entries[$variantId]['supplier_id']])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{supplier_id: int, cost: float, selling_price?: float}  $entry
     */
    private function variantFitsPayment(array $entry, string $payment): bool
    {
        if ($payment === 'negative_gross') {
            return (float) $entry['cost'] >= 10;
        }

        // Non-negative_gross specs copy live catalog selling_price; zero-price
        // variants create invalid load-test financial outcomes.
        return (float) ($entry['selling_price'] ?? 0) > 0;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, array<string, list<int>>>  $pools
     * @param  array<int, array{supplier_id: int, cost: float, selling_price: float}>  $entries
     * @param  array<int, true>  $activeLookup
     */
    private function savedBindingFits(
        array $spec,
        array $pools,
        array $entries,
        LoadTestStockLedger $ledger,
        array $activeLookup,
    ): bool {
        if (! isset($spec['supplier_id'], $spec['variant_ids']) || ! is_array($spec['variant_ids'])) {
            return false;
        }

        $supplierId = (int) $spec['supplier_id'];
        if (! isset($activeLookup[$supplierId])) {
            return false;
        }

        $variantIds = array_map(static fn (mixed $id): int => (int) $id, $spec['variant_ids']);
        if ($variantIds === [] || count($variantIds) !== (int) $spec['lines']) {
            return false;
        }

        $market = (string) $spec['market'];
        $courier = $spec['courier'] ?? null;
        $poolKey = is_string($courier) && $courier !== '' ? $courier : '*';
        $pool = array_fill_keys($pools[$market][$poolKey] ?? [], true);
        $quantity = (int) $spec['quantity'];
        $consumes = $this->plan->consumesStock($spec);
        $payment = (string) ($spec['payment'] ?? '');

        foreach ($variantIds as $variantId) {
            if (! isset($pool[$variantId], $entries[$variantId])) {
                return false;
            }
            if ((int) $entries[$variantId]['supplier_id'] !== $supplierId) {
                return false;
            }
            if (! $this->variantFitsPayment($entries[$variantId], $payment)) {
                return false;
            }
            if (! $ledger->accepts($variantId, $quantity, $consumes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function takeSavedBinding(array $spec, LoadTestStockLedger $ledger): void
    {
        $quantity = (int) $spec['quantity'];
        $consumes = $this->plan->consumesStock($spec);
        foreach ($spec['variant_ids'] as $variantId) {
            $ledger->take((int) $variantId, $quantity, $consumes);
        }
    }
}
