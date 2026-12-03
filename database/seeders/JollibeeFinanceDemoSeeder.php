<?php

namespace Database\Seeders;

use App\Events\CustomerUpdated;
use App\Events\OrderUpdated;
use App\Events\PaymentCompleted;
use App\Http\Middleware\RoleBasedAccessControl;
use App\Http\Middleware\UserPermissionCheckMiddleware;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Domain;
use App\Models\ExpenseCategory;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\Product\Product;
use App\Models\ProductInventory;
use App\Models\Finance\Supplier;
use App\Models\Finance\SupplierBill;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\RegisterShift;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserPin;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\Loan;
use App\Support\Wallet\RegisterShiftService;
use App\Support\Wallet\CashControlSnapshot;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication;
use Illuminate\Foundation\Testing\Concerns\InteractsWithTime;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * Connected demo money for jollibee-corp, to check by hand that the money pages agree: 14 past
 * days of shifts, sales (cash, GCash, card, bank, split, utang), cash in and out, expenses,
 * collections into Cash on hand and ended days at both stores; purchases and supplier bills,
 * customers paying their utang, a loan, equipment, an owner investment and other income; and
 * today with shifts still open.
 *
 * Everything goes through the app's own routes (signed in as the person who would do it, the
 * clock set to that day), so each record lands where the screens put it. Permission checks and
 * CSRF are skipped: who may do what is not what this data is for.
 *
 * Each run first clears jollibee-corp's money data (products, users and other organizations
 * stay), so it can be run again and gives the same figures. Local and testing only.
 *
 *   php artisan db:seed --class=JollibeeFinanceDemoSeeder
 */
class JollibeeFinanceDemoSeeder extends Seeder
{
    use InteractsWithTime;

    public const DOMAIN = 'jollibee-corp';

    public const DAYS = 14;

    /** Each cashier starts the day with this much change in their tray. */
    public const FLOAT = 2000;

    /** The admin's PIN for voids, the same default UserPinSeeder gives. */
    private const ADMIN_PIN = '4567';

    /** @var \Illuminate\Foundation\Application */
    protected $app;

    private DemoBrowser $browser;

    private Domain $domain;

    private InventoryLocation $main;

    private InventoryLocation $branch;

    private InventoryLocation $warehouse;

    /** @var array<string, User> admin, manager, branchManager, supervisor, cashier1, cashier2 */
    private array $people = [];

    /** @var array<int, array<string, PaymentCardType>> store id => gcash, bdo, visa */
    private array $channels = [];

    /** @var array<string, FinancialAccount> */
    private array $accounts = [];

    /** @var array<string, Supplier> */
    private array $suppliers = [];

    /** @var list<Product> */
    private array $menu = [];

    /** @var list<Customer> */
    private array $customers = [];

    private int $saleNo = 0;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('JollibeeFinanceDemoSeeder may only run in local or testing environments.');
        }

        $this->app = app();
        $this->browser = new DemoBrowser($this->app);
        mt_srand(20261203);

        $this->domain = Domain::query()->where('name_slug', self::DOMAIN)->firstOrFail();
        $this->main = $this->location('JB-MAIN');
        $this->branch = $this->location('JB-BRANCH');
        $this->warehouse = $this->location('JB-WH');

        // The broadcasts a sale sends (order view, customer display) would only pile up as jobs.
        Event::fakeFor(function () {
            $this->clear();
            $this->setUp();

            // Taken once: the clock moves to each day below.
            $realToday = today();
            try {
                for ($daysAgo = self::DAYS; $daysAgo >= 1; $daysAgo--) {
                    $this->pastDay($realToday->copy()->subDays($daysAgo), $daysAgo);
                }
                $this->travelBack();
                $this->today();
            } finally {
                $this->travelBack();
            }
        }, [PaymentCompleted::class, OrderUpdated::class, CustomerUpdated::class]);

        $this->summary();
    }

    // ---------------------------------------------------------------- clear and set up

    /** Jollibee-corp's money data, children first. Products, users, customers and stores stay. */
    private function clear(): void
    {
        $slug = self::DOMAIN;
        $saleIds = DB::table('sales')->where('domain', $slug)->pluck('id');
        $saleItemIds = DB::table('sale_items')->whereIn('sale_id', $saleIds)->pluck('id');
        $poIds = DB::table('purchase_orders')->where('domain', $slug)->pluck('id');
        $accountIds = DB::table('financial_accounts')->where('domain', $slug)->pluck('id');

        DB::transaction(function () use ($slug, $saleIds, $saleItemIds, $poIds, $accountIds) {
            DB::table('void_logs')->whereIn('sale_item_id', $saleItemIds)->delete();
            DB::table('kitchen_tickets')->whereIn('sale_id', $saleIds)->delete();
            DB::table('offline_sale_syncs')->whereIn('sale_id', $saleIds)->delete();
            foreach (['sale_discounts', 'sale_payments', 'sale_items'] as $table) {
                DB::table($table)->whereIn('sale_id', $saleIds)->delete();
            }
            DB::table('credit_transactions')->where('domain', $slug)->delete();
            DB::table('supplier_payments')->where('domain', $slug)->delete();
            DB::table('supplier_bills')->where('domain', $slug)->delete();
            DB::table('purchase_order_lines')->whereIn('purchase_order_id', $poIds)->delete();
            DB::table('purchase_orders')->where('domain', $slug)->delete();
            DB::table('financial_account_balances')->whereIn('financial_account_id', $accountIds)->delete();
            foreach ([
                'cash_on_hand_movements', 'wallet_cash_count_submissions', 'wallet_cash_opening_audits',
                'wallet_shift_reopen_logs', 'wallet_cash_movements', 'wallet_cash_reconciliations',
                'expenses', 'recurring_expenses', 'loan_payments', 'loans', 'fixed_assets', 'owner_investments',
                'other_incomes', 'other_liabilities', 'monthly_reviews', 'financial_snapshots',
            ] as $table) {
                DB::table($table)->where('domain', $slug)->delete();
            }
            DB::table('sales')->where('domain', $slug)->update(['register_shift_id' => null]);
            DB::table('register_shifts')->where('domain', $slug)->delete();
            DB::table('sales')->whereIn('id', $saleIds)->delete();
            DB::table('financial_accounts')->where('domain', $slug)->delete();
            DB::table('suppliers')->where('domain', $slug)->delete();
            DB::table('time_entries')->where('domain', $slug)->delete();
            DB::table('payment_card_types')->where('domain', $slug)->delete();
            DB::table('customers')->where('domain', $slug)->update([
                'credit_balance' => 0, 'loyalty_points' => 0, 'lifetime_spent' => 0, 'total_purchases' => 0,
            ]);
        });
    }

    private function setUp(): void
    {
        $slug = self::DOMAIN;

        // Finance on (it is in the Premium plan too; this keeps it on with plan gating off).
        $settings = $this->domain->settings ?? [];
        $settings['features'] = array_merge($settings['features'] ?? [], ['finance' => true, 'ai' => true]);
        if (! $this->domain->hasChosenBusinessType()) {
            $settings['sales'] = array_merge($settings['sales'] ?? [], ['business_type' => 'food']);
        }
        $this->domain->update(['settings' => $settings]);

        // Both stores may move money to each other.
        InventoryLocation::query()->whereIn('id', [$this->main->id, $this->branch->id])->update(['allows_money_transfer' => true]);

        $user = fn (string $email) => User::query()->where('email', $email)->firstOrFail();
        $this->people = [
            'admin' => $user('admin@jollibee-corp.com'),
            'manager' => $user('manager@jollibee-corp.com'),
            'branchManager' => $user('branch@jollibee-corp.com'),
            'cashier1' => $user('cashier1@jollibee-corp.com'),
            'cashier2' => $user('cashier2@jollibee-corp.com'),
        ];
        $supervisor = User::query()->updateOrCreate(['email' => 'supervisor@jollibee-corp.com'], [
            'name' => 'Jollibee Supervisor - Makati',
            'password' => Hash::make('jollibee123'),
            'is_super_user' => false,
            'domain' => $slug,
            'role_level' => 4,
            'location_id' => $this->main->id,
            'can_switch_locations' => false,
            'email_verified_at' => now(),
        ]);
        $supervisor->syncRoles(['supervisor']);
        $this->people['supervisor'] = $supervisor;
        $this->people['cashier1']->update(['supervisor_id' => $supervisor->id]);

        // Voids need the admin's own PIN: the default one, unless they already set their own.
        $pin = UserPin::query()->firstOrCreate(['user_id' => $this->people['admin']->id], ['pin_code' => Hash::make(self::ADMIN_PIN), 'active' => true]);
        $this->people['adminPinOk'] = Hash::check(self::ADMIN_PIN, (string) $pin->pin_code) ? $this->people['admin'] : null;

        // A small menu sold at both stores, with plenty of stock (the warehouse stocks it too).
        $category = Category::query()->firstOrCreate(['domain' => $slug, 'name' => 'Meals']);
        foreach ([
            ['Fried Chicken 1pc', 99, 45], ['Spaghetti', 70, 28], ['Burger', 45, 18], ['Burger Steak', 89, 38],
            ['Mango Pie', 40, 14], ['Iced Tea', 35, 8], ['Plain Rice', 25, 7],
        ] as $i => [$name, $price, $cost]) {
            $product = Product::query()->where('domain', $slug)->where('SKU', 'JB-MENU-'.($i + 1))->first()
                ?? Product::factory()->create([
                    'domain' => $slug, 'SKU' => 'JB-MENU-'.($i + 1), 'barcode' => sprintf('48000%08d', $i + 1),
                    'category_id' => $category->id, 'representation_type' => 'color', 'representation' => 'e11d48',
                ]);
            $product->update(['name' => $name, 'price' => $price, 'cost' => $cost, 'sold_type' => 'piece', 'track_inventory' => true, 'category_id' => $category->id]);
            foreach ([$this->main, $this->branch, $this->warehouse] as $place) {
                $product->locations()->syncWithoutDetaching([$place->id => ['is_active' => true]]);
                ProductInventory::query()->updateOrCreate(
                    ['product_id' => $product->id, 'location_id' => $place->id],
                    ['quantity_on_hand' => 100000, 'quantity_reserved' => 0, 'quantity_available' => 100000],
                );
            }
            $this->menu[] = $product->fresh();
        }

        // Each store's channels: GCash, a BDO account and a Visa card terminal.
        foreach ([$this->main, $this->branch] as $store) {
            $short = $store->is($this->main) ? 'Makati' : 'SM Mall';
            foreach (['gcash' => ['GCash', 'ewallet'], 'bdo' => ['BDO', 'bank'], 'visa' => ['Visa terminal', 'card']] as $key => [$name, $kind]) {
                $this->channels[$store->id][$key] = PaymentCardType::query()->create([
                    'domain' => $slug, 'location_id' => $store->id, 'name' => "{$name} ({$short})",
                    'kind' => $kind, 'is_active' => true, 'sort_order' => count($this->channels[$store->id] ?? []),
                ]);
            }
        }

        ExpenseCategory::ensureDefaults($slug);

        $this->customers = Customer::query()->where('domain', $slug)->where('credit_enabled', true)->orderBy('id')->get()->all();
        if ($this->customers === []) {
            throw new RuntimeException('jollibee-corp has no customers with credit on: run LoyaltyProgramSeeder first.');
        }
    }

    /** Things set up on the first day, by the admin: bank and e-wallet accounts, suppliers, the owner's money in. */
    private function firstMorning(): void
    {
        $admin = $this->people['admin'];
        $date = today()->toDateString();

        // Each store's channel says which account it pays into, as on the Payment channels form:
        // a new account typed there, or one picked from the list (both stores' BDO and card
        // terminals pay into one BDO Savings).
        $main = $this->channels[$this->main->id];
        $branch = $this->channels[$this->branch->id];
        $this->channelAccount($main['bdo'], ['new_account' => ['name' => 'BDO Savings', 'account_number' => '0012-3456-4421', 'balance' => 250000]]);
        $this->channelAccount($main['gcash'], ['new_account' => ['name' => 'GCash Business', 'account_number' => '0917-555-0142', 'balance' => 15000]]);
        $this->channelAccount($branch['gcash'], ['new_account' => ['name' => 'GCash SM Mall', 'account_number' => '0917-555-0199', 'balance' => 3000]]);
        $bdo = FinancialAccount::query()->where('domain', self::DOMAIN)->where('name', 'BDO Savings')->firstOrFail();
        foreach ([$branch['bdo'], $main['visa'], $branch['visa']] as $channel) {
            $this->channelAccount($channel, ['financial_account_id' => $bdo->id]);
        }

        // Money kept outside any channel, on Finance → Assets & loans only.
        $this->send($admin, 'POST', 'finance.accounts.store', [], [
            'name' => 'Office safe', 'type' => 'other', 'is_active' => true, 'balance' => 5000, 'as_of_date' => $date,
        ]);

        foreach (['bdo' => 'BDO Savings', 'gcash' => 'GCash Business', 'gcashBranch' => 'GCash SM Mall', 'safe' => 'Office safe'] as $key => $name) {
            $this->accounts[$key] = FinancialAccount::query()->where('domain', self::DOMAIN)->where('name', $name)->firstOrFail();
        }

        foreach ([
            'chicken' => ['Bounty Poultry Supply', 15], 'rice' => ['Golden Grain Rice Trading', 30],
            'packaging' => ['PackRight Packaging', 7], 'mall' => ['SM Mall Property Management', 30],
        ] as $key => [$name, $terms]) {
            $this->send($admin, 'POST', 'finance.suppliers.store', [], ['name' => $name, 'payment_terms_days' => $terms, 'is_active' => true]);
            $this->suppliers[$key] = Supplier::query()->where('domain', self::DOMAIN)->where('name', $name)->firstOrFail();
        }

        $this->send($admin, 'POST', 'finance.owner-investments.store', [], [
            'investment_date' => $date, 'amount' => 100000, 'payment_method' => 'bank', 'notes' => 'Owner put money in for the new branch',
        ]);
        // The warehouse's cash fund, to pay suppliers in cash on delivery: from Cash on hand once it has some.
    }

    /** Saves a channel's account through the Payment channels form (update), as its store's manager would. */
    private function channelAccount(PaymentCardType $channel, array $account): void
    {
        $this->send($this->people['admin'], 'PUT', 'payment-card-types.update', ['paymentCardType' => $channel->id], [
            'location_id' => $channel->location_id, 'name' => $channel->name, 'kind' => $channel->kind, ...$account,
        ]);
        $channel->refresh();
    }

    // ---------------------------------------------------------------- one past day

    private function pastDay(Carbon $day, int $daysAgo): void
    {
        $this->at($day, '07:30');
        if ($daysAgo === self::DAYS) {
            $this->firstMorning();
        }

        $open = [];
        foreach ([$this->main, $this->branch] as $store) {
            $open[] = $this->storeDay($store, $day, $daysAgo);
        }

        // Business-wide records in the afternoon, while the stores' days are still open: cash
        // paid into or out of a drawer can't go on a day that was ended.
        $this->businessWide($day, $daysAgo);

        foreach ($open as $state) {
            $this->closeStoreDay($day, $daysAgo, ...$state);
        }
    }

    /**
     * A store's day until mid-afternoon: shifts open, sales, cash in and out.
     *
     * @return array{InventoryLocation, RegisterShift, ?RegisterShift}
     */
    private function storeDay(InventoryLocation $store, Carbon $day, int $daysAgo): array
    {
        $isMain = $store->is($this->main);
        $cashier = $this->people[$isMain ? 'cashier1' : 'cashier2'];
        $manager = $this->people[$isMain ? 'manager' : 'branchManager'];
        $admin = $this->people['admin'];
        $channels = $this->channels[$store->id];

        // The day after Branch's day was cashed out, its drawer starts empty and the admin brings the float.
        $emptyDrawer = ! $isMain && $daysAgo === 5;
        $this->at($day, '08:00');
        $shift = $this->startShift($cashier, $store, $emptyDrawer ? 0 : self::FLOAT);
        if ($emptyDrawer) {
            $this->send($admin, 'POST', 'cash-on-hand.store', [], ['action' => 'to_store', 'location_id' => $store->id, 'amount' => self::FLOAT, 'notes' => 'Float for the day']);
        }

        // Main has a second till on even days: the supervisor's own shift.
        $second = $isMain && $daysAgo % 2 === 0;
        if ($second) {
            $this->at($day, '11:00');
            $supervisorShift = $this->startShift($this->people['supervisor'], $store, 1000);
        }

        // The day's sales, spread from 9am to 7pm.
        $count = $isMain ? 12 : 8;
        $mix = ['cash', 'cash', 'e-wallet', 'cash', 'card', 'cash', 'split', 'cash', 'bank', 'credit', 'cash', 'e-wallet'];
        $sold = [];
        for ($i = 0; $i < $count; $i++) {
            $this->at($day, sprintf('%02d:%02d', 9 + intdiv($i * 10, $count), mt_rand(0, 59)));
            $seller = $second && $i % 3 === 2 && now()->hour >= 11 ? $this->people['supervisor'] : $cashier;
            $sold[] = $this->sell($seller, $store, $mix[($i + $daysAgo) % count($mix)]);
        }

        // Cash in and out during the day, by the manager.
        $this->at($day, '13:30');
        if ($daysAgo % 3 === 0) {
            $this->expense($manager, $store, $day, 'Utilities', 'LPG refill', 950);
        }
        if ($daysAgo % 4 === 1) {
            // Cash moved from the drawer into GCash (paying a supplier by GCash later).
            $this->send($manager, 'POST', 'wallet-cash-ledger.store', [], [
                'kind' => 'transfer', 'amount' => 500, 'movement_date' => $day->toDateString(),
                'to_channel_id' => $channels['gcash']->id, 'notes' => 'Cash into GCash', 'location_id' => $store->id,
            ]);
        }
        if (! $isMain && $daysAgo === 12) {
            $this->send($manager, 'POST', 'wallet-cash-ledger.store', [], [
                'kind' => 'cash_sale_topup', 'direction' => 'in', 'amount' => 500, 'movement_date' => $day->toDateString(),
                'notes' => 'More coins for change', 'location_id' => $store->id,
            ]);
        }
        if ($isMain && $daysAgo === 10) {
            $this->send($admin, 'POST', 'wallet-cash-ledger.store', [], [
                'kind' => 'owner_draw', 'draw_source' => 'cash_register', 'direction' => 'out', 'amount' => 1500,
                'movement_date' => $day->toDateString(), 'notes' => 'Owner took cash', 'location_id' => $store->id,
            ]);
        }
        if ($isMain && $daysAgo === 9) {
            // GCash's app showed ₱35 less than recorded (a fee): "Set actual".
            $this->send($manager, 'POST', 'wallet-cash-ledger.store', [], [
                'kind' => 'adjustment', 'direction' => 'out', 'amount' => 35, 'payment_card_type_id' => $channels['gcash']->id,
                'movement_date' => $day->toDateString(), 'notes' => 'Set to the GCash app balance (fee)', 'location_id' => $store->id,
            ]);
        }
        if ($isMain && $daysAgo === 7 && ($pinUser = $this->people['adminPinOk'])) {
            $toVoid = collect($sold)->filter(fn (?Sale $s) => $s && $s->payment_method === 'cash')->first();
            if ($toVoid) {
                $this->send($pinUser, 'POST', 'sales-history.void', ['sale' => $toVoid->id], ['pin_code' => self::ADMIN_PIN, 'reason' => 'Customer cancelled the order']);
            }
        }

        return [$store, $shift, $second ? $supervisorShift : null];
    }

    /** The store's evening: shifts end and are reviewed and collected, then the manager ends the day. */
    private function closeStoreDay(Carbon $day, int $daysAgo, InventoryLocation $store, RegisterShift $shift, ?RegisterShift $supervisorShift): void
    {
        $isMain = $store->is($this->main);
        $cashier = $this->people[$isMain ? 'cashier1' : 'cashier2'];
        $manager = $this->people[$isMain ? 'manager' : 'branchManager'];
        $admin = $this->people['admin'];
        $second = $supervisorShift !== null;

        // End of the shifts: counted right most days, short or over now and then; drawer expenses on some.
        $this->at($day, '19:30');
        $variance = match (true) {
            $isMain && $daysAgo === 5 => -50.0,
            ! $isMain && $daysAgo === 8 => 20.0,
            default => 0.0,
        };
        $expenses = $daysAgo % 5 === 0 ? [[
            'expense_category_id' => $this->category('Supplies'), 'amount' => 180, 'description' => 'Ice for drinks',
        ]] : [];
        $this->endShift($cashier, $shift, $variance, $expenses);
        if ($second) {
            $this->endShift($this->people['supervisor'], $supervisorShift, 0, []);
        }

        // The manager reviews; the admin collects what's above each tray's float into Cash on hand.
        $this->at($day, '20:00');
        foreach (array_filter([$shift, $supervisorShift]) as $s) {
            $this->send($manager, 'POST', 'register-shifts.approve', ['registerShift' => $s->id], ['note' => $variance ? 'Checked' : null]);
            $s->refresh();
            $collect = round((float) $s->counted_cash - (float) $s->opening_cash, 2);
            if ($collect > 0) {
                $this->send($admin, 'POST', 'cash-on-hand.collect', ['registerShift' => $s->id], ['amount' => $collect]);
            }
        }

        // The manager ends the store's day: the float stays for tomorrow (Branch cashes all out once).
        $this->at($day, '21:00');
        $expected = (float) CashControlSnapshot::build($this->domain, $store, $day->toDateString(), (int) $manager->id)['expected_cash'];
        $this->send($manager, 'POST', 'wallet-cash-ledger.close-shift', [], [
            'business_date' => $day->toDateString(), 'counted_cash' => $expected,
            'end_shift_action' => ! $isMain && $daysAgo === 6 ? 'cashout_now' : 'save_as_opening_cash',
            'location_id' => $store->id,
        ]);
        $this->at($day, '21:01');
    }

    /** Purchases, bills, utang payments and the owner's records, on their days. */
    private function businessWide(Carbon $day, int $daysAgo): void
    {
        $admin = $this->people['admin'];
        $date = $day->toDateString();
        $this->at($day, '14:00');

        match ($daysAgo) {
            13 => $this->send($admin, 'POST', 'finance.loans.store', [], [
                'lender' => 'BDO SME Loan', 'received_date' => $date, 'principal' => 200000, 'interest_rate' => 8,
                'due_date' => $day->copy()->addYear()->toDateString(), 'payment_method' => 'bank', 'notes' => 'Branch fit-out loan',
            ]),
            // The warehouse gets a cash fund from Cash on hand, to pay suppliers on delivery.
            12 => $this->send($admin, 'POST', 'cash-on-hand.store', [], ['action' => 'to_store', 'location_id' => $this->warehouse->id, 'amount' => 5000, 'notes' => 'Cash fund for deliveries']),
            11 => $this->purchase('chicken', $this->warehouse, [[0, 80, 45], [3, 20, 38]], 'cash fund'),
            10 => [
                $this->send($admin, 'POST', 'finance.assets.store', [], [
                    'name' => 'Deep fryer', 'category' => 'equipment', 'purchase_date' => $date, 'cost' => 45000,
                    'useful_life_months' => 60, 'payment_method' => 'bank', 'location_id' => $this->branch->id,
                ]),
                $this->send($admin, 'POST', 'finance.bills.store', [], [
                    'supplier_id' => $this->suppliers['mall']->id, 'bill_number' => 'RENT-'.$day->format('Ym'), 'bill_date' => $date,
                    'due_date' => $day->copy()->addDays(10)->toDateString(), 'bill_type' => 'expense',
                    'expense_category_id' => $this->category('Rent'), 'amount' => 25000, 'location_id' => $this->branch->id,
                    'notes' => 'SM Mall stall rent',
                ]),
            ],
            9 => $this->send($admin, 'POST', 'finance.other-income.store', [], [
                'income_date' => $date, 'amount' => 800, 'description' => 'Sold used cooking oil',
                'payment_method' => 'cash_register', 'location_id' => $this->main->id,
            ]),
            8 => $this->purchase('rice', $this->main, [[6, 400, 7]], null),
            7 => $this->creditPayment(0, 'cash', $this->main),
            5 => [
                $this->payBill(SupplierBill::query()->where('domain', self::DOMAIN)->where('bill_type', 'expense')->firstOrFail(), 25000, 'bank'),
                $this->expense($admin, $this->branch, $day, 'Bank & Card Fees', 'Card terminal fees', 320, 'bank'),
            ],
            4 => [
                $this->payBill(SupplierBill::query()->where('domain', self::DOMAIN)->where('supplier_id', $this->suppliers['rice']->id)->firstOrFail(), 1500, 'bank'),
                $this->send($admin, 'POST', 'cash-on-hand.store', [], ['action' => 'owner_use', 'amount' => 3000, 'notes' => 'Owner\'s personal use']),
            ],
            3 => [
                $this->creditPayment(1, 'e-wallet', $this->main),
                $this->purchase('packaging', $this->branch, [[4, 500, 14]], null),
                $this->send($admin, 'POST', 'finance.other-liabilities.store', [], [
                    'name' => 'VAT payable', 'category' => 'tax', 'amount' => 12000, 'incurred_date' => $date,
                    'due_date' => $day->copy()->addDays(20)->toDateString(),
                ]),
            ],
            2 => $this->send($admin, 'POST', 'finance.loan-payments.store', ['loan' => Loan::query()->where('domain', self::DOMAIN)->value('id')], [
                'payment_date' => $date, 'principal' => 10000, 'interest' => 1333.33, 'payment_method' => 'bank',
            ]),
            1 => $this->creditPayment(2, 'cash', $this->branch),
            default => null,
        };
    }

    // ---------------------------------------------------------------- today

    /** Today: shifts open at both stores with some sales, nothing ended. Uses the real clock. */
    private function today(): void
    {
        $this->startShift($this->people['cashier1'], $this->main, self::FLOAT);
        $this->startShift($this->people['cashier2'], $this->branch, self::FLOAT);
        $this->startShift($this->people['supervisor'], $this->main, 1000);

        foreach (['cash', 'e-wallet', 'cash', 'card', 'split', 'cash', 'credit', 'bank'] as $i => $method) {
            $this->sell($this->people['cashier1'], $this->main, $method);
            if ($i < 5) {
                $this->sell($this->people['cashier2'], $this->branch, $method);
            }
            if ($i < 3) {
                $this->sell($this->people['supervisor'], $this->main, $method === 'credit' ? 'cash' : $method);
            }
        }
        $this->expense($this->people['manager'], $this->main, today(), 'Supplies', 'Ice for drinks', 120);
    }

    // ---------------------------------------------------------------- actions

    private function startShift(User $who, InventoryLocation $store, float $opening): RegisterShift
    {
        $this->send($who, 'POST', 'register-shifts.start', [], ['opening_cash' => $opening, 'location_id' => $store->id]);

        return RegisterShift::openFor(self::DOMAIN, (int) $store->id, (int) $who->id)
            ?? throw new RuntimeException("{$who->email}'s shift didn't open at {$store->name}.");
    }

    /** @param  list<array<string, mixed>>  $expenses */
    private function endShift(User $who, RegisterShift $shift, float $variance, array $expenses): void
    {
        $expenseTotal = array_sum(array_column($expenses, 'amount'));
        $expected = (float) app(RegisterShiftService::class)->figures($shift->fresh())['expected_cash'] - $expenseTotal;
        $this->send($who, 'POST', 'register-shifts.end', ['registerShift' => $shift->id], [
            'counted_cash' => round($expected + $variance, 2),
            'notes' => $variance < 0 ? 'Short, can\'t find it' : ($variance > 0 ? 'A customer left their change' : null),
            'expenses' => $expenses,
        ]);
    }

    /** One sale rung up and paid at the till, the way the POS does it: draft, cart, payment. */
    private function sell(User $cashier, InventoryLocation $store, string $method): ?Sale
    {
        $saleId = (int) $this->send($cashier, 'POST', 'sales.drafts.store', [], ['location_id' => $store->id])->json('order.id');
        $lines = mt_rand(1, 3);
        $picked = array_rand($this->menu, $lines);
        foreach ((array) $picked as $index) {
            $this->send($cashier, 'POST', 'sales.cart.add', ['sale' => $saleId], [
                'product_id' => $this->menu[$index]->id, 'quantity' => mt_rand(1, 4),
            ]);
        }
        $total = (float) Sale::query()->findOrFail($saleId)->grand_total;
        $channels = $this->channels[$store->id];
        $ref = fn () => strtoupper(Str::random(10));

        $payload = match ($method) {
            'cash' => ['payment_method' => 'cash'],
            'e-wallet' => ['payment_method' => 'e-wallet', 'payment_card_type_id' => $channels['gcash']->id, 'payment_reference' => $ref()],
            'card' => ['payment_method' => 'card', 'payment_card_type_id' => $channels['visa']->id],
            'bank' => ['payment_method' => 'bank', 'payment_card_type_id' => $channels['bdo']->id, 'payment_reference' => $ref()],
            'credit' => ['payment_method' => 'credit', 'customer_id' => $this->customers[$this->saleNo % count($this->customers)]->id],
            'split' => ['payment_method' => 'split', 'payments' => [
                ['method' => 'cash', 'amount' => round(floor($total / 2), 2)],
                ['method' => 'card', 'amount' => round($total - floor($total / 2), 2), 'payment_card_type_id' => $channels['visa']->id],
            ]],
        };
        $this->saleNo++;
        $this->send($cashier, 'POST', 'sales.payment.store', ['sale' => $saleId], $payload);

        return Sale::query()->find($saleId);
    }

    private function expense(User $who, InventoryLocation $store, Carbon $day, string $category, string $description, float $amount, string $method = 'cash_register'): void
    {
        $this->send($who, 'POST', 'expenses.store', [], [
            'expense_category_id' => $this->category($category), 'amount' => $amount, 'expense_date' => $day->toDateString(),
            'description' => $description, 'payment_method' => $method, 'location_id' => $store->id,
            'financial_account_id' => $method === 'bank' ? $this->accounts['bdo']->id : null,
        ]);
    }

    /**
     * A purchase order sent to a supplier and delivered four hours later (the bill comes with the delivery).
     *
     * @param  list<array{int, float, float}>  $lines  [menu index, quantity, unit cost]
     */
    private function purchase(string $supplier, InventoryLocation $to, array $lines, ?string $payNow): void
    {
        $admin = $this->people['admin'];
        $this->send($admin, 'POST', 'purchase-orders.store', [], [
            'supplier_id' => $this->suppliers[$supplier]->id, 'location_id' => $to->id, 'send' => true,
            'lines' => array_map(fn ($l) => ['product_id' => $this->menu[$l[0]]->id, 'quantity_ordered' => $l[1], 'unit_cost' => $l[2]], $lines),
        ]);
        $order = PurchaseOrder::query()->where('domain', self::DOMAIN)->latest('id')->firstOrFail();

        $this->travel(4)->hours();
        $total = array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines));
        $this->send($admin, 'POST', 'purchase-orders.receive', ['purchaseOrder' => $order->id], [
            'lines' => $order->lines()->get()->map(fn ($l) => ['id' => $l->id, 'quantity' => (float) $l->quantity_ordered])->all(),
            ...($payNow ? ['pay_now' => ['amount' => $total, 'payment_method' => 'cash_register', 'location_id' => $to->id, 'notes' => 'Paid on delivery from the '.$payNow]] : []),
        ]);
        $this->travel(-4)->hours();
    }

    private function payBill(SupplierBill $bill, float $amount, string $method): void
    {
        $this->send($this->people['admin'], 'POST', 'finance.bill-payments.store', ['bill' => $bill->id], [
            'payment_date' => today()->toDateString(), 'amount' => $amount, 'payment_method' => $method,
            'financial_account_id' => $method === 'bank' ? $this->accounts['bdo']->id : null,
            'location_id' => $method === 'cash_register' ? $this->main->id : null,
        ]);
    }

    /** A customer pays part of their utang at the store: cash goes in the drawer; GCash is the known gap. */
    private function creditPayment(int $customerIndex, string $method, InventoryLocation $store): void
    {
        $customer = $this->customers[$customerIndex % count($this->customers)]->fresh();
        $amount = min(300.0, round((float) $customer->credit_balance, 2));
        if ($amount <= 0) {
            return;
        }
        $manager = $this->people[$store->is($this->main) ? 'manager' : 'branchManager'];
        $this->send($manager, 'POST', 'credits.transactions.store', ['customer' => $customer->id], [
            'transaction_type' => 'payment', 'amount' => $amount, 'payment_method' => $method,
            'reference_number' => $method === 'cash' ? null : strtoupper(Str::random(10)),
            'notes' => 'Paid part of the utang', 'location_id' => $store->id,
            // Paid by GCash: into the store's GCash, as picked on the Record payment form.
            ...($method === 'e-wallet' ? ['payment_card_type_id' => $this->channels[$store->id]['gcash']->id] : []),
        ]);
    }

    // ---------------------------------------------------------------- helpers

    /** Signed in as $as, calls a domain route the way the browser does, and stops on any error. */
    private function send(User $as, string $method, string $route, array $params = [], array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $response = $this->browser->actingAs($as->fresh())->json($method, route('domains.'.$route, ['domain' => self::DOMAIN, ...$params]), $data);

        $errors = $response->status() < 400 ? ($this->app['session.store']->get('errors')?->all() ?? []) : [];
        $flashError = $response->status() < 400 ? $this->app['session.store']->get('error') : null;
        if ($response->status() >= 400 || $errors || $flashError) {
            throw new RuntimeException(sprintf(
                "%s %s as %s on %s failed (%d): %s",
                $method, $route, $as->email, now()->toDateTimeString(), $response->status(),
                Str::limit(($errors ? implode(' ', $errors) : ($flashError ?: $response->getContent())), 600),
            ));
        }
        $this->app['session.store']->flush();

        return $response;
    }

    private function at(Carbon $day, string $time): void
    {
        [$h, $m] = array_map('intval', explode(':', $time));
        $this->travelTo($day->copy()->setTime($h, $m, mt_rand(0, 59)));
    }

    private function location(string $code): InventoryLocation
    {
        return InventoryLocation::query()->where('domain', self::DOMAIN)->where('code', $code)->firstOrFail();
    }

    private function category(string $name): int
    {
        return (int) ExpenseCategory::query()->where('domain', self::DOMAIN)->where('name', $name)->value('id');
    }

    /** What each page should show now, from the same code the pages use, to compare by hand. */
    private function summary(): void
    {
        if (! $this->command) {
            return;
        }
        $admin = $this->people['admin'];
        $money = fn ($v) => '₱'.number_format((float) $v, 2);
        $all = \App\Support\Wallet\AllStoresMoney::build($this->domain, (int) $admin->id);

        $this->command->newLine();
        $this->command->info('jollibee-corp demo money is in. Sign in as admin@jollibee-corp.com and compare:');
        $rows = [];
        foreach ([$this->main, $this->branch] as $store) {
            $rows[] = ["Where money is / Today's drawer — {$store->name}", 'Cash drawer (Expected)', $money(CashControlSnapshot::build($this->domain, $store, today()->toDateString(), (int) $admin->id)['expected_cash'])];
            foreach (\App\Support\Wallet\ChannelBalances::forLocation(self::DOMAIN, (int) $store->id) as $c) {
                $rows[] = ["Where money is — {$store->name}", $c['name'], $money($c['balance'])];
            }
        }
        $rows[] = ['Cash on hand', 'Balance', $money(\App\Support\Wallet\CashOnHand::balance(self::DOMAIN))];
        $rows[] = ['Where money is → All stores', 'Total (drawers + channels + Cash on hand + warehouse funds)', $money($all['total'])];
        // Each account: its starting balance plus what moved through its channels at both stores.
        foreach (FinancialAccount::query()->where('domain', self::DOMAIN)->with('channels')->orderBy('name')->get() as $account) {
            $usedBy = $account->channels->pluck('name')->implode(', ');
            $rows[] = ['Assets & loans → Bank & e-wallet accounts', $account->name.($usedBy ? " (used by {$usedBy})" : ''), $money($account->positionOn(today()->toDateString())['balance'] ?? 0)];
        }
        $this->command->table(['Page', 'Figure', 'Should show'], $rows);
    }
}

/**
 * Calls the app's routes as a signed-in user, the way the feature tests do, without the
 * permission and CSRF checks. Kept apart from the seeder: both have a call() of their own.
 */
final class DemoBrowser
{
    use InteractsWithAuthentication;
    use MakesHttpRequests;

    public function __construct(protected $app)
    {
        $this->withoutMiddleware([UserPermissionCheckMiddleware::class, RoleBasedAccessControl::class, ValidateCsrfToken::class]);
    }
}
