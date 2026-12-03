<?php

namespace App\Models\Finance;

use App\Models\Expense;
use App\Models\PaymentCardType;
use App\Support\Wallet\ChannelBalances;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A bank or e-wallet account the business keeps money in. Its balance is what the owner reads
 * off the account on a given day (no bank feed), plus what moved since through the payment channels
 * that pay into it (each store's GCash or BDO channel says which account it is), plus or minus
 * expenses and supplier bills paid from it that moved through no channel.
 */
class FinancialAccount extends Model
{
    public const TYPES = ['bank', 'ewallet', 'other'];

    /** The account types a channel of each kind can pay into: a card terminal settles into a bank. */
    public const TYPES_FOR_CHANNEL_KIND = [
        'ewallet' => ['ewallet'],
        'bank' => ['bank', 'other'],
        'card' => ['bank', 'other'],
    ];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function scopeForDomain($query, string $domain)
    {
        return $query->where('domain', $domain);
    }

    public function balances(): HasMany
    {
        return $this->hasMany(FinancialAccountBalance::class)->orderByDesc('as_of_date')->orderByDesc('id');
    }

    public function latestBalance(): HasOne
    {
        return $this->hasOne(FinancialAccountBalance::class)->ofMany(['as_of_date' => 'max', 'id' => 'max']);
    }

    /** The payment channels (one per store) that pay into this account. */
    public function channels(): HasMany
    {
        return $this->hasMany(PaymentCardType::class);
    }

    /**
     * A new account and, when a balance is given, its first entry ("Starting balance").
     *
     * @param  array{name: string, type: string, account_number?: ?string, is_active?: bool}  $attributes
     */
    public static function createWithBalance(string $domain, array $attributes, ?float $balance, ?string $asOfDate, int $userId): self
    {
        return DB::transaction(function () use ($domain, $attributes, $balance, $asOfDate, $userId) {
            $account = self::query()->create([
                'domain' => $domain,
                'name' => $attributes['name'],
                'type' => $attributes['type'],
                'account_number' => $attributes['account_number'] ?? null,
                'is_active' => $attributes['is_active'] ?? true,
            ]);
            if ($balance !== null) {
                $account->balances()->create([
                    'as_of_date' => $asOfDate ?: now()->toDateString(),
                    'balance' => round($balance, 2),
                    'note' => 'Starting balance',
                    'user_id' => $userId,
                ]);
            }

            return $account;
        });
    }

    /**
     * The account's balance at the end of a day: the last balance entered on or before it, plus
     * what its channels took in or paid out since (sales, transfers, corrections, expenses posted
     * to a channel: the same lines as their balances on Where money is), minus expenses and
     * supplier bills paid from the account since that moved through no channel.
     *
     * @return array{balance: float|null, as_of: string|null, received: float, paid_out: float}
     */
    public function positionOn(string $date): array
    {
        $entry = $this->balances()->where('as_of_date', '<=', $date)->first();
        if ($entry === null) {
            return ['balance' => null, 'as_of' => null, 'received' => 0.0, 'paid_out' => 0.0];
        }
        $asOf = $entry->as_of_date->toDateString();

        $channels = $this->relationLoaded('channels')
            ? $this->channels
            : $this->channels()->get(['id', 'location_id']);
        $received = $channels->isEmpty() ? 0.0 : ChannelBalances::changeBetween($this->domain, $channels, $asOf, $date);
        $paidOut = $this->paidOutSince($asOf, $date);

        return [
            'balance' => round((float) $entry->balance + $received - $paidOut, 2),
            'as_of' => $asOf,
            'received' => $received,
            'paid_out' => $paidOut,
        ];
    }

    /**
     * Expenses and supplier bills paid from this account after one day up to another that moved
     * through no channel (one that did is already in the channel's change). Netted into the
     * balance `positionOn()` returns.
     */
    public function paidOutSince(string $afterDate, string $toDate): float
    {
        $expenses = Expense::query()
            ->where('financial_account_id', $this->id)
            ->whereNull('wallet_cash_movement_id')
            ->where('expense_date', '>', $afterDate)
            ->where('expense_date', '<=', $toDate)
            ->sum('amount');
        $supplierPayments = SupplierPayment::query()
            ->where('financial_account_id', $this->id)
            ->whereNull('wallet_cash_movement_id')
            ->where('payment_date', '>', $afterDate)
            ->where('payment_date', '<=', $toDate)
            ->sum('amount');

        return round((float) $expenses + (float) $supplierPayments, 2);
    }

    /** The balance at the end of a day (null when none was entered by then). */
    public function balanceOn(string $date): ?float
    {
        return $this->positionOn($date)['balance'];
    }
}
