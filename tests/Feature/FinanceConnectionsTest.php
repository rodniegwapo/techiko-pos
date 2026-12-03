<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleBasedAccessControl;
use App\Http\Middleware\UserPermissionCheckMiddleware;
use App\Models\CashOnHandMovement;
use App\Models\CreditTransaction;
use App\Models\Customer;
use App\Models\Domain;
use App\Models\Expense;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\SupplierBill;
use App\Models\Finance\SupplierPayment;
use App\Models\InventoryLocation;
use App\Models\PaymentCardType;
use App\Models\RegisterShift;
use App\Models\Sale;
use App\Models\User;
use App\Models\WalletCashMovement;
use App\Models\WalletCashReconciliation;
use App\Services\Finance\FinancialReportService;
use App\Support\Wallet\AllStoresMoney;
use App\Support\Wallet\CashControlSnapshot;
use App\Support\Wallet\CashOnHand;
use App\Support\Wallet\ChannelBalances;
use App\Support\Wallet\DrawerByShift;
use App\Support\Wallet\RegisterShiftService;
use App\Support\Wallet\WarehouseFund;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JollibeeFinanceDemoSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The money pages are connected: one sale, expense or payment shows on several pages, and the
 * figures must agree. Runs JollibeeFinanceDemoSeeder (14 days at two stores and a warehouse, the
 * same data as on jollibee-corp after seeding it) and checks every page against the others.
 *
 * Where two pages work the same money out differently by design, the test is marked incomplete
 * with "Open finding" and both figures, to decide on later.
 *
 * Seeds once for the whole class (it takes a while) and only reads afterwards: no RefreshDatabase.
 * Runs on techiko_pos_testing (phpunit.xml; tests/TestCase.php refuses any other database).
 */
class FinanceConnectionsTest extends TestCase
{
    private static bool $seeded = false;

    private static ?string $seedError = null;

    private const SLUG = JollibeeFinanceDemoSeeder::DOMAIN;

    private Domain $domain;

    private User $admin;

    /** @var list<InventoryLocation> */
    private array $stores;

    /**
     * The demo data was written for real (no transaction to roll back): the next test class that
     * uses RefreshDatabase rebuilds the database instead of seeing 14 days of jollibee money.
     */
    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Seeds once; if that fails, every test fails with the same error instead of seeding again.
        if (self::$seedError !== null) {
            $this->fail('Seeding failed: '.self::$seedError);
        }
        if (! self::$seeded) {
            try {
                Artisan::call('migrate:fresh', ['--force' => true]);
                $this->seed(DatabaseSeeder::class);
                $this->seed(JollibeeFinanceDemoSeeder::class);
            } catch (\Throwable $e) {
                self::$seedError = $e->getMessage();
                throw $e;
            }
            self::$seeded = true;
        }
        $this->withoutMiddleware([UserPermissionCheckMiddleware::class, RoleBasedAccessControl::class, ValidateCsrfToken::class]);

        $this->domain = Domain::query()->where('name_slug', self::SLUG)->firstOrFail();
        $this->admin = User::query()->where('email', 'admin@jollibee-corp.com')->firstOrFail();
        $this->stores = InventoryLocation::query()->where('domain', self::SLUG)->whereIn('code', ['JB-MAIN', 'JB-BRANCH'])->orderBy('code')->get()->all();
    }

    private function start(): Carbon
    {
        return today()->subDays(JollibeeFinanceDemoSeeder::DAYS)->startOfDay();
    }

    private function drawer(InventoryLocation $store): float
    {
        return (float) CashControlSnapshot::build($this->domain, $store, today()->toDateString(), (int) $this->admin->id)['expected_cash'];
    }

    private function url(string $name, array $params = []): string
    {
        return route('domains.'.$name, ['domain' => self::SLUG, ...$params]);
    }

    private function reports(): FinancialReportService
    {
        return app(FinancialReportService::class);
    }

    public function test_the_demo_has_data_on_every_page(): void
    {
        $this->assertGreaterThan(250, Sale::query()->where('domain', self::SLUG)->where('payment_status', 'paid')->count());
        $this->assertSame(1, Sale::query()->where('domain', self::SLUG)->where('payment_status', 'voided')->count());
        foreach (['cash', 'e-wallet', 'card', 'bank', 'split', 'credit'] as $method) {
            $this->assertTrue(Sale::query()->where('domain', self::SLUG)->where('payment_method', $method)->exists(), "a {$method} sale");
        }
        $this->assertSame(RegisterShift::query()->where('domain', self::SLUG)->whereDate('business_date', '<', today())->count(),
            RegisterShift::query()->where('domain', self::SLUG)->whereDate('business_date', '<', today())->where('status', RegisterShift::APPROVED)->count(),
            'every past shift is approved');
        $this->assertSame(3, RegisterShift::query()->where('domain', self::SLUG)->where('status', RegisterShift::OPEN)->count(), 'today has three open shifts');
        $this->assertTrue(Expense::query()->where('domain', self::SLUG)->exists());
        $this->assertSame(3, SupplierBill::query()->where('domain', self::SLUG)->where('bill_type', 'inventory')->count());
        $this->assertGreaterThan(0, CashOnHand::balance(self::SLUG));
    }

    public function test_each_stores_drawer_is_the_same_on_every_page_and_adds_up_from_its_shifts(): void
    {
        foreach ($this->stores as $store) {
            $expected = $this->drawer($store);

            // Where money is and Today's drawer show the same figure.
            $this->actingAs($this->admin)->get($this->url('wallet.balances', ['location_id' => $store->id]))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('drawerExpected', fn ($v) => abs((float) $v - $expected) < 0.01));
            $this->actingAs($this->admin)->get($this->url('wallet.drawer', ['location_id' => $store->id]))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('cashControl.expected_cash', fn ($v) => abs((float) $v - $expected) < 0.01));

            // "Where does this come from?" ends at the same figure, and its parts add up to it.
            $breakdown = $this->actingAs($this->admin)->getJson($this->url('wallet.balances.breakdown', ['place' => 'drawer', 'location_id' => $store->id]))->assertOk()->json();
            $this->assertEqualsWithDelta($expected, $breakdown['balance'], 0.01, "{$store->name}: breakdown");
            $this->assertEqualsWithDelta($expected, collect($breakdown['steps'])->sum(fn ($s) => $s['sign'] * $s['amount']), 0.01, "{$store->name}: breakdown parts");

            // Each open shift's tray plus the store's cash outside any shift is the store's Expected.
            $byShift = DrawerByShift::build(self::SLUG, (int) $store->id, today()->toDateString(), $expected);
            $inTrays = collect($byShift['rows'])->sum(fn ($r) => (float) ($r['in_tray'] ?? 0));
            $this->assertEqualsWithDelta($expected, $inTrays + (float) $byShift['store_rest'], 0.01, "{$store->name}: trays + store");
        }
    }

    public function test_each_channel_is_the_same_on_where_money_is_and_its_breakdown(): void
    {
        foreach ($this->stores as $store) {
            foreach (ChannelBalances::forLocation(self::SLUG, (int) $store->id) as $channel) {
                $breakdown = $this->actingAs($this->admin)
                    ->getJson($this->url('wallet.balances.breakdown', ['place' => 'channel:'.$channel['id'], 'location_id' => $store->id]))->assertOk()->json();
                $this->assertEqualsWithDelta($channel['balance'], $breakdown['balance'], 0.01, $channel['name']);
                $this->assertNotEquals(0.0, (float) $channel['balance'], "{$channel['name']} has money in it");
            }
        }
    }

    public function test_all_stores_total_is_every_drawer_channel_cash_on_hand_and_warehouse_fund(): void
    {
        $sum = CashOnHand::balance(self::SLUG) + WarehouseFund::total(self::SLUG);
        foreach ($this->stores as $store) {
            $sum += $this->drawer($store) + ChannelBalances::forLocation(self::SLUG, (int) $store->id)->sum('balance');
        }

        $this->assertEqualsWithDelta(round($sum, 2), AllStoresMoney::build($this->domain, (int) $this->admin->id)['total'], 0.01);
    }

    public function test_cash_on_hand_is_what_was_collected_from_the_drawers_less_what_went_out(): void
    {
        $in = (float) CashOnHandMovement::query()->where('domain', self::SLUG)->where('direction', 'in')->sum('amount');
        $out = (float) CashOnHandMovement::query()->where('domain', self::SLUG)->where('direction', 'out')->sum('amount');
        $this->assertEqualsWithDelta($in - $out, CashOnHand::balance(self::SLUG), 0.01);

        // Every collected shift left its drawer by the same amount, in one move with two sides.
        $collected = RegisterShift::query()->where('domain', self::SLUG)->whereNotNull('collected_at')->get();
        $this->assertNotEmpty($collected);
        foreach ($collected as $shift) {
            $coh = CashOnHandMovement::query()->where('register_shift_id', $shift->id)->firstOrFail();
            $line = WalletCashMovement::query()->where('transfer_group', $coh->transfer_group)->where('kind', WalletCashMovement::KIND_TO_CASH_ON_HAND)->firstOrFail();
            $this->assertEqualsWithDelta((float) $shift->collected_amount, (float) $coh->amount, 0.01);
            $this->assertEqualsWithDelta((float) $shift->collected_amount, (float) $line->amount, 0.01);
            $this->assertSame((int) $shift->location_id, (int) $line->location_id);
        }
    }

    public function test_every_expense_is_in_cash_flow_and_drawer_expenses_are_in_their_drawer(): void
    {
        $start = $this->start();
        $end = today()->endOfDay();
        $recorded = (float) Expense::query()->where('domain', self::SLUG)->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])->sum('amount');
        $billsPaid = (float) SupplierPayment::query()->where('supplier_payments.domain', self::SLUG)
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_payments.supplier_bill_id')->where('supplier_bills.bill_type', 'expense')
            ->sum('supplier_payments.amount');

        $flow = $this->reports()->cashFlow(self::SLUG, null, $start, $end);
        $this->assertEqualsWithDelta($recorded + $billsPaid, $flow['out']['operating_expenses'], 0.01, 'cash flow operating expenses');

        // Paid from a drawer: one expense line in that drawer, same amount and day.
        $fromDrawer = Expense::query()->where('domain', self::SLUG)->where('payment_method', 'cash_register')->get();
        $this->assertNotEmpty($fromDrawer);
        foreach ($fromDrawer as $expense) {
            $line = WalletCashMovement::query()->find($expense->wallet_cash_movement_id);
            $this->assertNotNull($line, "expense {$expense->id} has its drawer line");
            $this->assertSame('out', $line->direction);
            $this->assertEqualsWithDelta((float) $expense->amount, (float) $line->amount, 0.01);
            $this->assertSame((int) $expense->location_id, (int) $line->location_id);
            $this->assertSame($expense->expense_date->toDateString(), $line->movement_date->toDateString());
        }
    }

    public function test_payables_are_bills_less_payments_and_cash_payments_leave_their_drawer(): void
    {
        $billed = (float) SupplierBill::query()->where('domain', self::SLUG)->sum('amount');
        $paid = (float) SupplierPayment::query()->where('domain', self::SLUG)->sum('amount');
        $payables = $this->reports()->payables(self::SLUG, $this->start(), today()->endOfDay(), $this->start()->subMonth(), $this->start()->subDay());

        $this->assertGreaterThan(0, $payables['outstanding'], 'one bill is still unpaid');
        $this->assertEqualsWithDelta($billed - $paid, $payables['outstanding'], 0.01);

        foreach (SupplierPayment::query()->where('domain', self::SLUG)->where('payment_method', 'cash_register')->get() as $payment) {
            $line = WalletCashMovement::query()->find($payment->wallet_cash_movement_id);
            $this->assertNotNull($line);
            $this->assertSame((int) $payment->location_id, (int) $line->location_id);
            $this->assertEqualsWithDelta((float) $payment->amount, (float) $line->amount, 0.01);
        }
    }

    public function test_receivables_are_credit_sold_less_paid_and_cash_payments_are_in_the_drawer(): void
    {
        $charged = (float) CreditTransaction::query()->where('domain', self::SLUG)->where('transaction_type', 'credit')->sum('amount');
        $paid = (float) CreditTransaction::query()->where('domain', self::SLUG)->where('transaction_type', 'payment')->sum('amount');
        $balances = (float) Customer::query()->where('domain', self::SLUG)->sum('credit_balance');
        $receivables = $this->reports()->receivables(self::SLUG, $this->start(), today()->endOfDay(), $this->start()->subMonth(), $this->start()->subDay());

        $this->assertGreaterThan(0, $balances);
        $this->assertEqualsWithDelta($charged - $paid, $balances, 0.01);
        $this->assertEqualsWithDelta($balances, $receivables['outstanding'], 0.01);

        $cashPayments = CreditTransaction::query()->where('domain', self::SLUG)->where('transaction_type', 'payment')->where('payment_method', 'cash')->get();
        $this->assertNotEmpty($cashPayments);
        foreach ($cashPayments as $payment) {
            $this->assertTrue(WalletCashMovement::query()->where('domain', self::SLUG)->where('kind', 'credit_payment')
                ->where('amount', $payment->amount)->whereDate('movement_date', $payment->created_at->toDateString())->exists(),
                "cash utang payment {$payment->id} is a line in the drawer");
        }
    }

    public function test_sales_add_up_the_same_in_profit_and_loss_and_cash_flow(): void
    {
        $start = $this->start();
        $end = today()->endOfDay();
        $paid = (float) Sale::query()->where('domain', self::SLUG)->where('payment_status', 'paid')
            ->whereBetween('transaction_date', [$start, $end])->sum('grand_total');

        $pl = $this->reports()->profitAndLoss(self::SLUG, null, $start, $end);
        $this->assertEqualsWithDelta($paid, $pl['total_paid'], 0.01, 'P&L total paid');

        // Every peso sold is paid one way: cash, card, e-wallet, bank or on credit.
        $in = $this->reports()->moneyIn(self::SLUG, null, $start, $end);
        $this->assertEqualsWithDelta($paid, $in['cash'] + $in['card'] + $in['e-wallet'] + $in['bank'] + $in['sold_on_credit'], 0.01, 'by method');

        $flow = $this->reports()->cashFlow(self::SLUG, null, $start, $end);
        $this->assertEqualsWithDelta($paid - $in['sold_on_credit'], $flow['in']['customer_payments'], 0.01, 'cash flow customer payments');
    }

    public function test_past_days_are_ended_and_each_shift_was_counted_against_its_own_figures(): void
    {
        foreach ($this->stores as $store) {
            for ($d = 1; $d <= JollibeeFinanceDemoSeeder::DAYS; $d++) {
                $this->assertTrue((bool) WalletCashReconciliation::query()->forWalletContext(self::SLUG, (int) $store->id)
                    ->whereDate('business_date', today()->subDays($d))->value('is_closed'), "{$store->name}, {$d} days ago, is ended");
            }
        }

        $service = app(RegisterShiftService::class);
        foreach (RegisterShift::query()->where('domain', self::SLUG)->where('status', '!=', RegisterShift::OPEN)->get() as $shift) {
            $this->assertEqualsWithDelta((float) $shift->expected_cash, $service->figures($shift)['expected_cash'], 0.01, "shift {$shift->id}");
            $this->assertEqualsWithDelta((float) $shift->counted_cash - (float) $shift->expected_cash, (float) $shift->variance, 0.01);
        }
        $this->assertSame(2, RegisterShift::query()->where('domain', self::SLUG)->where('variance', '!=', 0)->count(), 'one short, one over');
    }

    public function test_the_balance_sheets_cash_is_the_drawers_cash_on_hand_and_warehouse_funds(): void
    {
        $assets = collect($this->reports()->balanceSheet(self::SLUG)['assets'])->pluck('amount', 'key');
        $drawers = array_sum(array_map(fn ($s) => $this->drawer($s), $this->stores));

        $this->assertEqualsWithDelta($drawers, (float) $assets['cash_in_drawer'], 0.01, 'drawers');
        $this->assertEqualsWithDelta(CashOnHand::balance(self::SLUG), (float) $assets['cash_on_hand'], 0.01, 'cash on hand');
        $this->assertEqualsWithDelta(WarehouseFund::total(self::SLUG), (float) ($assets['warehouse_funds'] ?? 0), 0.01, 'warehouse funds');
    }

    public function test_each_accounts_balance_follows_its_channels_at_every_store(): void
    {
        $accounts = FinancialAccount::query()->where('domain', self::SLUG)->has('channels')->with('channels')->get();
        $this->assertGreaterThanOrEqual(3, $accounts->count(), 'BDO Savings and both GCash accounts have channels');
        $this->assertGreaterThanOrEqual(4, $accounts->firstWhere('name', 'BDO Savings')->channels->count(), 'both stores\' BDO and card terminals');

        foreach ($accounts as $account) {
            $first = $account->balances()->reorder()->orderBy('as_of_date')->orderBy('id')->first();
            $asOf = $first->as_of_date->toDateString();
            $accountChange = (float) $account->positionOn(today()->toDateString())['balance'] - (float) $first->balance;

            // Each channel's balance on Where money is, less what it had by the day the starting balance was read.
            $channels = 0.0;
            foreach ($account->channels as $channel) {
                $channels += (float) ChannelBalances::forLocation(self::SLUG, (int) $channel->location_id)->firstWhere('id', $channel->id)['balance'];
            }
            $channels -= ChannelBalances::changeBetween(self::SLUG, $account->channels, null, $asOf);
            $paidElsewhere = $account->paidOutSince($asOf, today()->toDateString());

            $this->assertEqualsWithDelta(round($channels - $paidElsewhere, 2), round($accountChange, 2), 0.01, $account->name);
        }
    }

    public function test_the_balance_sheets_bank_and_e_wallet_are_the_accounts_and_the_channels_with_no_account(): void
    {
        $assets = collect($this->reports()->balanceSheet(self::SLUG)['assets'])->pluck('amount', 'key');

        $accounts = FinancialAccount::query()->where('domain', self::SLUG)->where('is_active', true)->get()
            ->sum(fn (FinancialAccount $a) => (float) ($a->positionOn(today()->toDateString())['balance'] ?? 0));
        $unlinked = 0.0;
        foreach ($this->stores as $store) {
            $unlinked += ChannelBalances::forLocation(self::SLUG, (int) $store->id)->whereNull('account')->sum('balance');
        }

        $this->assertEqualsWithDelta(round($accounts + $unlinked, 2), (float) $assets['bank'] + (float) $assets['ewallet'], 0.01);
    }

    public function test_an_utang_payment_by_gcash_is_on_the_stores_gcash_channel(): void
    {
        $payment = CreditTransaction::query()->where('domain', self::SLUG)->where('transaction_type', 'payment')->where('payment_method', 'e-wallet')->first();
        $this->assertNotNull($payment, 'the demo has a GCash utang payment');

        $line = WalletCashMovement::query()->find($payment->wallet_cash_movement_id);
        $this->assertNotNull($line, 'its line on the wallet ledger');
        $channel = PaymentCardType::query()->findOrFail($line->payment_card_type_id);
        $this->assertSame(['in', 'credit_payment', 'ewallet', (int) $payment->location_id], [$line->direction, $line->kind, $channel->kind, (int) $channel->location_id]);
        $this->assertEqualsWithDelta(abs((float) $payment->amount), (float) $line->amount, 0.01);

        // And it is one of the lines the channel's balance on Where money is adds up.
        $this->assertTrue(ChannelBalances::ledgerQuery(self::SLUG, (int) $channel->location_id, [(int) $channel->id])->whereKey($line->id)->exists());
    }
}

