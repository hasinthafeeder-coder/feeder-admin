<?php

namespace App\Services\Settlement\ManualSettlement;

use App\Services\Reseller\ResellerApprovalService;
use App\Services\Supplier\SupplierApprovalService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierMarketPricing;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\ProductCategory;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\SupplierCourierAccountService;
use Feeder\Core\Services\GoodsReceivedNoteService;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusTargetExceptionService;
use Feeder\Core\Services\ProductService;
use Feeder\Core\Services\Referral\ReferralService;
use Feeder\Core\Services\ResellerSupplierAssignmentService;
use Feeder\Core\Services\SupplierOperationMarketService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Creates the resellers, suppliers, referral tree, products, and stock used by
 * one manual settlement run.
 *
 * Reseller and supplier registration UIs live in other applications and require
 * OTP plus identity-document uploads. This provisioner persists the pending
 * company shape those registrations submit, then calls the Admin approval,
 * referral, product, stock, and courier-account services. It does not update
 * an existing user, product, or referral.
 */
class ManualSettlementParticipantProvisioner
{
    public function __construct(
        private readonly ManualSettlementScenarioCatalog $catalog,
        private readonly ResellerApprovalService $resellerApproval,
        private readonly SupplierApprovalService $supplierApproval,
        private readonly SupplierOperationMarketService $operationMarkets,
        private readonly ReferralService $referrals,
        private readonly IntroducerBonusTargetExceptionService $targetExceptions,
        private readonly ResellerSupplierAssignmentService $assignments,
        private readonly ProductService $products,
        private readonly GoodsReceivedNoteService $goodsReceivedNotes,
        private readonly SupplierCourierAccountService $courierAccounts,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return list<string>
     */
    public function plannedPhones(string $scenario, array $orders): array
    {
        $phones = [$this->participantPhone('LK', 1)];
        foreach ($this->catalog->participants($scenario) as $index => $participant) {
            $phones[] = $this->participantPhone((string) $participant['market'], $index + 10);
        }

        foreach ($orders as $order) {
            $phones[] = $order['market'] === 'MY'
                ? '011940'.str_pad((string) $order['sequence'], 4, '0', STR_PAD_LEFT)
                : '070940'.str_pad((string) $order['sequence'], 4, '0', STR_PAD_LEFT);
        }

        return $phones;
    }

    /**
     * @return list<string>
     */
    public function plannedEmails(string $scenario, string $runId): array
    {
        $emails = [$this->email($runId, 'actor')];
        foreach ($this->catalog->participants($scenario) as $participant) {
            $emails[] = $this->email($runId, (string) $participant['key']);
            if ($participant['role'] === 'supplier') {
                foreach (ManualSettlementScenarioCatalog::COURIER_CODES as $code) {
                    $emails[] = $this->email($runId, $participant['key'].'-'.$code);
                }
            }
        }

        return $emails;
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @param  (callable(array<string, mixed>): void)|null  $checkpoint
     * @return array<string, mixed>
     */
    public function provision(string $scenario, string $runId, array $orders, ?callable $checkpoint = null): array
    {
        $marker = $this->catalog->marker($runId);
        $references = $this->references($scenario);
        $context = $this->emptyContext();
        $context['markets'] = $references['markets'];
        $context['couriers'] = $references['couriers'];
        $context['admin'] = $this->createActor($runId, $marker);
        $this->publish($checkpoint, $context);

        foreach ($this->catalog->participants($scenario) as $index => $participant) {
            $phone = $this->participantPhone((string) $participant['market'], $index + 10);
            $email = $this->email($runId, (string) $participant['key']);
            $remember = function (User $user, Company $company) use (&$context, $participant, $checkpoint): void {
                $context['users'][$participant['key']] = $user;
                $context['companies'][$participant['key']] = $company;
                $this->publish($checkpoint, $context);
            };
            $created = $participant['role'] === 'supplier'
                ? $this->createSupplier($participant, $phone, $email, $marker, $references, $remember)
                : $this->createReseller($participant, $phone, $email, $marker, $references, $context['admin'], $remember);

            $context['users'][$participant['key']] = $created['user'];
            $context['companies'][$participant['key']] = $created['company'];
            $this->publish($checkpoint, $context);
        }

        $this->enableExceptions($scenario, $runId, $context['users'], $context['admin']);
        $this->publish($checkpoint, $context);
        $context['relationships'] = $this->linkReferrals($scenario, $context['users'], $context['admin']);
        $this->publish($checkpoint, $context);
        $context['assignments'] = $this->assignSuppliers($scenario, $context['users'], $context['admin']);
        $this->publish($checkpoint, $context);
        $catalog = $this->createCatalog(
            $scenario,
            $runId,
            $marker,
            $orders,
            $context['users'],
            $references['category_id'],
            $context['admin'],
        );
        $context['products'] = $catalog['products'];
        $context['variants'] = $catalog['variants'];
        $context['goods_received_notes'] = $catalog['goods_received_notes'];
        $this->publish($checkpoint, $context);
        $context['courier_accounts'] = $this->createCourierAccounts($scenario, $runId, $marker, $context['users'], $references, $context['admin']);
        $this->publish($checkpoint, $context);

        return $context;
    }

    /**
     * SupplierOperationMarketService sets operation_market_id on the model and
     * leaves persistence to the caller, matching supplier registration.
     * Approval then reloads the company, so the market must already be stored.
     */
    public function persistSupplierOperationMarket(Company $company, string $operationCountryUuid, int $expectedMarketId): Company
    {
        $this->operationMarkets->assignOnRegistration($company, $operationCountryUuid);
        $company->save();
        $company->refresh();

        if ((int) ($company->operation_market_id ?? 0) !== $expectedMarketId) {
            throw new RuntimeException(
                'Supplier operation market was not stored for company '.$company->id.'. Assignment was not attempted.'
            );
        }

        return $company;
    }

    /**
     * @return array<string, mixed>
     */
    private function references(string $scenario): array
    {
        $markets = [];
        foreach ($this->requiredMarkets($scenario) as $code => $currency) {
            $market = Market::query()
                ->with(['currency', 'country'])
                ->where('is_active', true)
                ->get()
                ->first(static fn (Market $candidate): bool => strtoupper((string) $candidate->code) === $code);

            if ($market === null) {
                throw new RuntimeException('Active '.$code.' market was not found. Existing markets are not modified.');
            }

            $iso = strtoupper((string) ($market->currency->iso_code ?? ''));
            if ($iso !== $currency) {
                throw new RuntimeException('Market '.$code.' currency is "'.$iso.'", expected '.$currency.'.');
            }

            if ($market->country === null || (string) $market->country->uuid === '') {
                throw new RuntimeException('Market '.$code.' has no country uuid for approval.');
            }

            $markets[$code] = $market;
        }

        $portals = [];
        foreach ([PortalCode::RESELLER->value, PortalCode::SUPPLIER->value] as $portalCode) {
            $portal = Portal::query()->where('code', $portalCode)->first();
            if ($portal === null) {
                throw new RuntimeException('Portal "'.$portalCode.'" was not found.');
            }
            $portals[$portalCode] = $portal;
        }

        $category = ProductCategory::query()->where('is_active', true)->orderBy('id')->first();
        if ($category === null) {
            throw new RuntimeException('No active product category exists. A category is not created by this harness.');
        }

        $couriers = [];
        foreach (ManualSettlementScenarioCatalog::COURIER_CODES as $code) {
            $courier = Courier::query()->where('code', $code)->where('is_active', true)->first();
            $service = $courier === null ? null : CourierService::query()
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();
            $city = $courier === null ? null : CourierCity::query()
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($courier === null || $service === null || $city === null) {
                throw new RuntimeException('Active courier, service, and city are required for '.$code.'.');
            }

            foreach ($markets as $marketCode => $market) {
                $priced = CourierMarketPricing::query()
                    ->where('courier_id', $courier->id)
                    ->where('market_id', $market->id)
                    ->where('is_active', true)
                    ->exists();
                if (! $priced) {
                    throw new RuntimeException('No active '.$code.' price for market '.$marketCode.'.');
                }
            }

            $couriers[$code] = [
                'courier' => $courier,
                'service' => $service,
                'city' => $city,
            ];
        }

        return [
            'markets' => $markets,
            'portals' => $portals,
            'category_id' => (string) $category->id,
            'couriers' => $couriers,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function requiredMarkets(string $scenario): array
    {
        $markets = [];
        foreach ($this->catalog->participants($scenario) as $participant) {
            $markets[(string) $participant['market']] = (string) $participant['currency'];
        }

        return $markets;
    }

    private function createActor(string $runId, string $marker): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'phone' => $this->participantPhone('LK', 1),
            'email' => $this->email($runId, 'actor'),
            'password' => Hash::make(Str::random(40)),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $participant
     * @param  array<string, mixed>  $references
     * @param  (callable(User, Company): void)|null  $onCreated
     * @return array{user: User, company: mixed}
     */
    private function createSupplier(array $participant, string $phone, string $email, string $marker, array $references, ?callable $onCreated = null): array
    {
        $market = $references['markets'][$participant['market']];
        $user = $this->pendingOwner($phone, $email, $marker, (string) $participant['key']);
        $company = $this->pendingCompany(
            $user,
            $references['portals'][PortalCode::SUPPLIER->value]->id,
            $marker,
            (string) $participant['key'],
            $phone,
        );
        if ($onCreated !== null) {
            $onCreated($user, $company);
        }

        try {
            $this->persistSupplierOperationMarket($company, (string) $market->country->uuid, (int) $market->id);
            $this->supplierApproval->approve($user->fresh());
        } catch (ValidationException $exception) {
            throw new RuntimeException($this->validationMessage($exception), 0, $exception);
        }

        $approved = $user->fresh('company');
        if ((int) ($approved->company->operation_market_id ?? 0) !== (int) $market->id) {
            throw new RuntimeException('Supplier '.$participant['key'].' lost its operation market during approval.');
        }

        return ['user' => $approved, 'company' => $approved->company];
    }

    /**
     * @param  array<string, mixed>  $participant
     * @param  array<string, mixed>  $references
     * @param  (callable(User, Company): void)|null  $onCreated
     * @return array{user: User, company: mixed}
     */
    private function createReseller(array $participant, string $phone, string $email, string $marker, array $references, User $admin, ?callable $onCreated = null): array
    {
        $market = $references['markets'][$participant['market']];
        $user = $this->pendingOwner($phone, $email, $marker, (string) $participant['key']);
        $company = $this->pendingCompany(
            $user,
            $references['portals'][PortalCode::RESELLER->value]->id,
            $marker,
            (string) $participant['key'],
            $phone,
        );
        if ($onCreated !== null) {
            $onCreated($user, $company);
        }

        try {
            $this->resellerApproval->approve(
                $user->fresh(),
                (string) $market->country->uuid,
                [(string) $market->uuid],
                $admin,
            );
        } catch (ValidationException $exception) {
            throw new RuntimeException($this->validationMessage($exception), 0, $exception);
        }

        return ['user' => $user->fresh('company'), 'company' => $company->fresh()];
    }

    private function pendingOwner(string $phone, string $email, string $marker, string $key): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::PENDING->value,
            'phone_verified_at' => now(),
        ]);
    }

    private function pendingCompany(User $user, int $portalId, string $marker, string $key, string $phone): Company
    {
        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portalId,
            'owner_user_id' => $user->id,
            'status' => CompanyStatus::PENDING->value,
            'name' => $marker.' '.$key,
            'phone' => $phone,
            'customer_care_phone' => $phone,
            'registration_number' => 'MS-'.strtoupper($key),
        ]);

        $user->company_id = $company->id;
        $user->save();

        return $company;
    }

    /**
     * @param  array<string, User>  $users
     */
    private function enableExceptions(string $scenario, string $runId, array $users, User $admin): void
    {
        foreach ($this->catalog->participants($scenario) as $participant) {
            if (($participant['target_exception'] ?? false) !== true) {
                continue;
            }

            $user = $users[$participant['key']]->fresh();
            if (! str_contains((string) $user->email, $this->emailToken($runId))) {
                throw new RuntimeException('Refusing to change the target exception on a user outside this run.');
            }

            if ($user->childResellers()->count() > 0) {
                throw new RuntimeException(
                    'Refusing to enable the introducer target exception for '.$participant['key'].' because that reseller already has children.'
                );
            }

            try {
                $this->targetExceptions->update($user, true, $admin);
            } catch (ValidationException $exception) {
                throw new RuntimeException($this->validationMessage($exception), 0, $exception);
            }
        }
    }

    /**
     * @param  array<string, User>  $users
     * @return list<array<string, int|string>>
     */
    private function linkReferrals(string $scenario, array $users, User $admin): array
    {
        $linked = [];
        foreach ($this->catalog->referralEdges($scenario) as $edge) {
            $parent = $users[$edge['parent']]->fresh('referralCode');
            $child = $users[$edge['child']]->fresh();
            $code = (string) ($parent->referralCode->code ?? '');
            if ($code === '') {
                throw new RuntimeException('Approved reseller '.$edge['parent'].' has no referral code.');
            }

            $ownerId = (int) ($parent->referralCode->user_id ?? 0);
            if ($ownerId !== (int) $parent->id) {
                throw new RuntimeException('Referral code '.$code.' does not belong to the reseller created for this run.');
            }

            try {
                $relationship = $this->referrals->createPermanentRelationship($child, $code, $admin);
            } catch (ValidationException $exception) {
                throw new RuntimeException($this->validationMessage($exception), 0, $exception);
            }

            $linked[] = [
                'id' => (int) $relationship->id,
                'parent_user_id' => (int) $parent->id,
                'child_user_id' => (int) $child->id,
                'parent_key' => $edge['parent'],
                'child_key' => $edge['child'],
            ];
        }

        return $linked;
    }

    /**
     * @param  array<string, User>  $users
     * @return list<array<string, int|string>>
     */
    private function assignSuppliers(string $scenario, array $users, User $admin): array
    {
        $rows = [];
        $participants = $this->catalog->participants($scenario);
        foreach ($participants as $reseller) {
            if ($reseller['role'] !== 'reseller') {
                continue;
            }

            foreach ($participants as $supplier) {
                if ($supplier['role'] !== 'supplier' || $supplier['market'] !== $reseller['market']) {
                    continue;
                }

                $resellerUser = $users[$reseller['key']]->fresh();
                $supplierUser = $users[$supplier['key']]->fresh();
                try {
                    $this->assignments->assign($resellerUser, (string) $supplierUser->uuid, $admin);
                } catch (ValidationException $exception) {
                    throw new RuntimeException($this->validationMessage($exception), 0, $exception);
                }

                $rows[] = [
                    'reseller_key' => $reseller['key'],
                    'supplier_key' => $supplier['key'],
                    'reseller_id' => (int) $resellerUser->id,
                    'supplier_id' => (int) $supplierUser->id,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @param  array<string, User>  $users
     * @return array{products: list<array<string, mixed>>, variants: array<string, array<int, ProductVariant>>, goods_received_notes: list<array<string, mixed>>}
     */
    private function createCatalog(string $scenario, string $runId, string $marker, array $orders, array $users, string $categoryId, User $admin): array
    {
        $demand = [];
        foreach ($orders as $order) {
            if (! in_array($order['outcome'], ['deliver', 'return_candidate', 'non_delivered'], true)) {
                continue;
            }
            $supplier = (string) $order['supplier_key'];
            $slot = (int) $order['variant_slot'];
            $demand[$supplier][$slot] = ($demand[$supplier][$slot] ?? 0) + 1;
        }

        $products = [];
        $variants = [];
        $notes = [];
        $suppliers = array_filter(
            $this->catalog->participants($scenario),
            static fn (array $participant): bool => $participant['role'] === 'supplier'
        );

        foreach ($suppliers as $supplier) {
            $key = (string) $supplier['key'];
            $supplierUser = $users[$key];
            $slots = [0, 1];
            $grnItems = [];

            foreach ($slots as $slot) {
                $market = (string) $supplier['market'];
                $cost = $market === 'MY' ? (20 + ($slot * 5)) : (200 + ($slot * 40));
                $selling = $market === 'MY' ? '2000.00' : '5000.00';
                try {
                    $product = $this->products->createProduct(
                        [
                            'supplier_id' => (int) $supplierUser->id,
                            'category_id' => $categoryId,
                            'name' => $marker.' '.$key.' product '.$slot,
                            'status' => ProductStatus::ACTIVE,
                            'system_visible' => true,
                            'created_by' => (int) $supplierUser->id,
                        ],
                        [],
                        [[
                            'name' => 'Variant '.$slot,
                            'cost' => $cost,
                            'selling_price' => $selling,
                            'weight' => 0.5,
                            'is_active' => true,
                        ]],
                    );
                } catch (ValidationException $exception) {
                    throw new RuntimeException($this->validationMessage($exception), 0, $exception);
                }

                $variant = $product->variants->first();
                if (! $variant instanceof ProductVariant) {
                    throw new RuntimeException('Product '.$product->id.' was created without a variant.');
                }

                $products[] = [
                    'id' => (int) $product->id,
                    'supplier_user_id' => (int) $supplierUser->id,
                    'supplier_key' => $key,
                    'name' => (string) $product->name,
                    'slot' => $slot,
                ];
                $variants[$key][$slot] = $variant;
                $quantity = ($demand[$key][$slot] ?? 0) + 5;
                $grnItems[] = [
                    'product_id' => (int) $product->id,
                    'product_variant_id' => (int) $variant->id,
                    'received_quantity' => $quantity,
                    'damaged_quantity' => 0,
                    'unit_cost' => $cost,
                    'notes' => $marker,
                ];
            }

            try {
                $grn = $this->goodsReceivedNotes->createGrn(
                    (int) $supplierUser->id,
                    [
                        'invoice_number' => 'MS-'.$key.'-'.$runId,
                        'received_date' => now()->toDateString(),
                        'notes' => $marker,
                        'created_by' => (int) $admin->id,
                    ],
                    $grnItems,
                );
            } catch (ValidationException $exception) {
                throw new RuntimeException($this->validationMessage($exception), 0, $exception);
            }

            $notes[] = [
                'id' => (int) $grn->id,
                'supplier_user_id' => (int) $supplierUser->id,
                'supplier_key' => $key,
                'notes' => $marker,
            ];
        }

        return [
            'products' => $products,
            'variants' => $variants,
            'goods_received_notes' => $notes,
        ];
    }

    /**
     * @param  array<string, User>  $users
     * @param  array<string, mixed>  $references
     * @return list<array<string, mixed>>
     */
    private function createCourierAccounts(string $scenario, string $runId, string $marker, array $users, array $references, User $admin): array
    {
        $accounts = [];
        foreach ($this->catalog->participants($scenario) as $participant) {
            if ($participant['role'] !== 'supplier') {
                continue;
            }

            $supplier = $users[$participant['key']];
            foreach (ManualSettlementScenarioCatalog::COURIER_CODES as $index => $code) {
                $courier = $references['couriers'][$code]['courier'];
                $credentials = $code === 'FARDAR'
                    ? ['client_id' => 'MS'.$participant['key'], 'api_key' => 'local-not-sent']
                    : ['email' => $this->email($runId, $participant['key'].'-'.$code), 'password' => 'local-not-sent'];

                try {
                    $account = $this->courierAccounts->create($supplier, [
                        'courier_id' => (int) $courier->id,
                        'account_label' => substr($marker.' '.$code, 0, 120),
                        'credentials' => $credentials,
                        'meta_json' => ['merchant_business_id' => 'MS'.$participant['key']],
                        'is_default' => $index === 0,
                        'is_active' => true,
                    ], (int) $admin->id);
                } catch (ValidationException $exception) {
                    throw new RuntimeException($this->validationMessage($exception), 0, $exception);
                }

                $accounts[] = [
                    'id' => (int) $account->id,
                    'supplier_user_id' => (int) $supplier->id,
                    'courier' => $code,
                ];
            }
        }

        return $accounts;
    }

    private function participantPhone(string $market, int $slot): string
    {
        $suffix = str_pad((string) $slot, 4, '0', STR_PAD_LEFT);

        return $market === 'MY' ? '011930'.$suffix : '070930'.$suffix;
    }

    private function email(string $runId, string $key): string
    {
        return $this->emailToken($runId).'.'.strtolower($key).'@example.invalid';
    }

    private function emailToken(string $runId): string
    {
        $token = strtolower(preg_replace('/[^a-z0-9]+/i', '', $runId) ?? '');

        return 'mansettle.'.$token;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyContext(): array
    {
        return [
            'admin' => null,
            'users' => [],
            'companies' => [],
            'relationships' => [],
            'assignments' => [],
            'products' => [],
            'variants' => [],
            'goods_received_notes' => [],
            'courier_accounts' => [],
            'markets' => [],
            'couriers' => [],
        ];
    }

    /**
     * @param  (callable(array<string, mixed>): void)|null  $checkpoint
     * @param  array<string, mixed>  $context
     */
    private function publish(?callable $checkpoint, array $context): void
    {
        if ($checkpoint !== null) {
            $checkpoint($context);
        }
    }

    private function validationMessage(ValidationException $exception): string
    {
        $messages = [];
        foreach ($exception->errors() as $errors) {
            foreach ($errors as $error) {
                $messages[] = (string) $error;
            }
        }

        return $messages === [] ? $exception->getMessage() : implode(' ', $messages);
    }
}
