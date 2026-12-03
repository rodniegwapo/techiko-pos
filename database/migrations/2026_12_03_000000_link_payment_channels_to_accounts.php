<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment channels and bank/e-wallet accounts are the same money: the link moves from the account
 * (one channel per account) to the channel (each store's channel says which account it pays into,
 * so BDO at two stores can both feed "BDO Savings"). Existing links are carried over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_card_types', function (Blueprint $table) {
            $table->foreignId('financial_account_id')->nullable()->after('kind')
                ->constrained('financial_accounts')->nullOnDelete();
        });

        // Oldest account first: when two accounts pointed at one channel, the first keeps it.
        DB::table('financial_accounts')
            ->whereNotNull('payment_card_type_id')
            ->orderBy('id')
            ->get(['id', 'payment_card_type_id'])
            ->each(function ($account) {
                DB::table('payment_card_types')
                    ->where('id', $account->payment_card_type_id)
                    ->whereNull('financial_account_id')
                    ->update(['financial_account_id' => $account->id]);
            });

        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_card_type_id');
        });
    }

    public function down(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->foreignId('payment_card_type_id')->nullable()->after('account_number')
                ->constrained('payment_card_types')->nullOnDelete();
        });

        // Each account gets back its first channel.
        DB::table('payment_card_types')
            ->whereNotNull('financial_account_id')
            ->orderBy('id')
            ->get(['id', 'financial_account_id'])
            ->each(function ($channel) {
                DB::table('financial_accounts')
                    ->where('id', $channel->financial_account_id)
                    ->whereNull('payment_card_type_id')
                    ->update(['payment_card_type_id' => $channel->id]);
            });

        Schema::table('payment_card_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('financial_account_id');
        });
    }
};
