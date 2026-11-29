<?php

namespace App\Console\Commands;

use App\Models\PaymongoCheckout;
use App\Services\PayMongo\PayMongoCheckoutFulfillmentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * A safety net behind the PayMongo webhook: catches a QR Ph payment whose webhook never arrived
 * (and the user never reopened the page to re-poll), by asking PayMongo directly once the QR's
 * window has passed. Expires checkouts that truly never got paid instead of leaving them pending.
 */
class ReconcilePaymongoCheckouts extends Command
{
    protected $signature = 'paymongo:reconcile-checkouts {--grace=60 : Minutes past the QR\'s expiry before an unpaid checkout is marked expired}';

    protected $description = "Re-check pending PayMongo QR Ph checkouts directly with PayMongo, in case a webhook never arrived, and expire the ones that never got paid";

    public function handle(PayMongoCheckoutFulfillmentService $fulfillment): int
    {
        if ((string) config('paymongo.secret_key') === '') {
            $this->comment('PayMongo is not configured; nothing to reconcile.');

            return self::SUCCESS;
        }

        $grace = max(0, (int) $this->option('grace'));

        $due = PaymongoCheckout::query()
            ->where('status', PaymongoCheckout::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        $fulfilled = 0;
        foreach ($due as $checkout) {
            if ($fulfillment->syncPaymentIntent($checkout->payment_intent_id)) {
                $fulfilled++;
            }
        }

        // Re-queried after the sync loop: a checkout just fulfilled above is no longer pending,
        // so it's correctly excluded here.
        $expired = PaymongoCheckout::query()
            ->where('status', PaymongoCheckout::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->subMinutes($grace))
            ->update([
                'status' => PaymongoCheckout::STATUS_EXPIRED,
                'failure_reason' => "Expired: no confirmed payment after the QR's window passed.",
            ]);

        $this->info("Reconciled {$due->count()} due checkout(s): {$fulfilled} fulfilled, {$expired} expired.");
        if ($fulfilled > 0 || $expired > 0) {
            Log::info('PayMongo checkout reconciliation', ['checked' => $due->count(), 'fulfilled' => $fulfilled, 'expired' => $expired]);
        }

        return self::SUCCESS;
    }
}
