<?php

namespace App\Http\Controllers\Domains;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\RegisterShift;
use App\Services\Ai\AiCreditService;
use App\Services\Ai\FinancialAssistant;
use App\Support\FinanceAccess;
use App\Support\Wallet\DrawerExplainFacts;
use App\Support\Wallet\WalletLocationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * "Explain my drawer" on Today's drawer: the AI puts a shift's (or the store's day's) figures
 * into plain words. Everyone may ask about the shifts they can see; someone who counts blind gets
 * how Expected is reached, never whether the drawer is short or over.
 */
class DrawerExplainController extends Controller
{
    public function __construct(
        private readonly FinancialAssistant $assistant,
        private readonly AiCreditService $credits,
        private readonly DrawerExplainFacts $facts,
    ) {}

    public function __invoke(Request $request, Domain $domain): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['required', Rule::in(['shift', 'day'])],
            'shift_id' => ['required_if:scope,shift', 'nullable', 'integer'],
            'business_date' => ['nullable', 'date', 'before_or_equal:today'],
            'language' => ['nullable', Rule::in(FinancialAssistant::LANGUAGES)],
        ]);

        $user = $request->user();
        $withResult = FinanceAccess::canSeeCountResult($user);

        if ($validated['scope'] === 'shift') {
            // Only a shift the user may already open: their own, their team's, or (managers) the store's.
            $shift = RegisterShift::query()
                ->where('domain', $domain->name_slug)
                ->whereKey($validated['shift_id'])
                ->visibleTo($user)
                ->first();
            $onlyStore = FinanceAccess::restrictedLocationId($user);
            abort_if($shift === null
                || ((int) $shift->user_id !== (int) $user->id && $onlyStore !== null && $onlyStore !== (int) $shift->location_id), 404);
        } else {
            // The store's whole day is for supervisors and up, as on the page.
            abort_unless(FinanceAccess::canOverseeDrawer($user), 403);
        }

        if (! $this->assistant->isConfigured()) {
            return response()->json(['message' => 'The AI assistant is not set up yet. Ask your administrator to add an AI API key.'], 503);
        }

        $facts = $validated['scope'] === 'shift'
            ? $this->facts->forShift($shift, $withResult)
            : $this->facts->forDay(
                $domain,
                WalletLocationResolver::resolve($request, $domain),
                (string) ($validated['business_date'] ?? now()->toDateString()),
                $user,
                $withResult,
            );

        try {
            $answer = $this->assistant->explainDrawer(
                $facts,
                $validated['language'] ?? 'en',
                // Cached explanations are free; only a new one needs credits (402 when used up).
                fn () => $this->credits->assertHasCredits($domain, 'wallet_explain'),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        if (! $answer['cached']) {
            $this->credits->record($domain, $user, 'wallet_explain', $this->assistant->lastResponse());
        }

        return response()->json([
            'text' => $answer['text'],
            'cached' => $answer['cached'],
            'credits_remaining' => $this->credits->remaining($domain),
            'disclaimer' => 'AI-generated explanation of your drawer figures. Things to check, not a finding.',
        ]);
    }
}
