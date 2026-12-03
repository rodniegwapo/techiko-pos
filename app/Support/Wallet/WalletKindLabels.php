<?php

namespace App\Support\Wallet;

use App\Models\WalletCashMovement;

/**
 * The plain words a wallet line is shown with (the same as walletLabels.js), shared by the
 * balance breakdown and the facts the AI explains from, so both name a line as the page does.
 */
final class WalletKindLabels
{
    public const KINDS = [
        'cash_sale_topup' => 'Added float',
        'owner_draw' => 'Owner took cash',
        'ewallet_transfer_in' => 'Moved into channel',
        'ewallet_transfer_out' => 'Moved out of channel',
        'adjustment' => 'Correction',
        'expense' => 'Expense paid',
        'supplier_payment' => 'Paid supplier',
        'other_income' => 'Other income',
        'loan_received' => 'Loan received',
        'loan_payment' => 'Loan repayment',
        'asset_purchase' => 'Equipment bought',
        'owner_investment' => 'Owner put in money',
        'sale_payment' => 'Sale',
        'sale_void' => 'Sale voided',
        'credit_payment' => 'Credit payment',
        'owner_transfer_in' => 'Cash from another store',
        'transfer_out' => 'Transferred out',
        'transfer_in' => 'Transferred in',
        'to_cash_on_hand' => 'To Cash on hand',
        'from_cash_on_hand' => 'From Cash on hand',
    ];

    public const AUTO_NOTES = [
        'AUTO_CC_OPENING' => 'Opening cash',
        'AUTO_CC_COUNTED_VARIANCE' => 'Count difference',
        'AUTO_CC_ENDSHIFT_CASHOUT' => 'Cash out to Cash on hand at end of day',
    ];

    public static function kind(string $kind): string
    {
        return self::KINDS[$kind] ?? str_replace('_', ' ', $kind);
    }

    /** What a line is: its automatic note's name, or its kind's. */
    public static function line(WalletCashMovement $m): string
    {
        return self::AUTO_NOTES[trim((string) $m->notes)] ?? self::kind((string) $m->kind);
    }

    /** The note someone typed (automatic notes are named by line() instead). */
    public static function note(WalletCashMovement $m): ?string
    {
        $note = trim((string) $m->notes);

        return $note === '' || str_starts_with($note, 'AUTO_') ? null : $note;
    }

    /** Counting blind: leave out the automatic line that books a count's difference. */
    public static function blind($query, bool $withResult)
    {
        return $query->when(! $withResult, fn ($q) => $q->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', '!=', 'AUTO_CC_COUNTED_VARIANCE')));
    }
}
