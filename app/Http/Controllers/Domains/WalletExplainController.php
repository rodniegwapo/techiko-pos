<?php

namespace App\Http\Controllers\Domains;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Services\Ai\AiCreditService;
use App\Services\Ai\FinancialAssistant;
use App\Support\FinanceAccess;
use App\Support\RoutePermission;
use App\Support\Wallet\WalletExplainFacts;
use App\Support\Wallet\WalletLocationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * "Explain" on Where money is, Cash in & out, Shifts & counts and Cash on hand: the AI puts the
 * page's own figures into plain words, including who did what and when. A user may ask only about
 * a page (and a view of it) they can already open; someone who counts blind is never told short
 * or over.
 */
class WalletExplainController extends Controller
{
    public const PAGES = ['balances', 'cash_in_out', 'counts', 'cash_on_hand'];

    public function __construct(
        private readonly FinancialAssistant $assistant,
        private readonly AiCreditService $credits,
        private readonly WalletExplainFacts $facts,
    ) {}

    public function __invoke(Request $request, Domain $domain): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['required', Rule::in(self::PAGES)],
            'tab' => ['nullable', 'string', 'max:20'],
            'view' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', Rule::in(['needs_review', 'closed', 'approved', 'open', 'all'])],
            'date' => ['nullable', 'date', 'before_or_equal:today'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'business_date' => ['nullable', 'date', 'before_or_equal:today'],
            'kind' => ['nullable', 'string', 'max:40'],
            'where' => ['nullable', 'string', 'max:40'],
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'language' => ['nullable', Rule::in(FinancialAssistant::LANGUAGES)],
        ]);

        $user = $request->user();
        $page = $validated['page'];
        $withResult = FinanceAccess::canSeeCountResult($user);
        $filters = collect($validated)->except(['page', 'language'])->filter(fn ($v) => $v !== null)->all();
        $location = $page === 'cash_on_hand' ? null : WalletLocationResolver::resolve($request, $domain);

        // The same checks as the page (WalletPagesController, CashOnHandController).
        switch ($page) {
            case 'balances':
                abort_unless(RoutePermission::allows($user, 'wallet-cash-ledger.index'), 403);
                abort_if(($filters['tab'] ?? null) === 'stores' && ! FinanceAccess::canSeeAllStores($user), 403);
                break;
            case 'cash_in_out':
                abort_unless(RoutePermission::allows($user, 'wallet-cash-ledger.index'), 403);
                $allPlaces = ($filters['view'] ?? null) === 'all';
                abort_if($allPlaces && ! (FinanceAccess::canManage($user)
                    && (FinanceAccess::canSeeAllStores($user) || FinanceAccess::restrictedLocationId($user) === (int) $location->id)), 403);
                break;
            case 'counts':
                $canSeeShifts = $user->isSuperUser() || $user->getAllPermissions()->contains('route_name', 'register-shifts.index');
                $canSeeStore = RoutePermission::allows($user, 'wallet-cash-ledger.index');
                abort_unless($canSeeShifts || $canSeeStore, 403);
                $view = ($filters['view'] ?? null) === 'store' && $canSeeStore ? 'store' : ($canSeeShifts ? 'shifts' : 'store');
                break;
            case 'cash_on_hand':
                abort_unless(RoutePermission::allows($user, 'cash-on-hand.index'), 403);
                break;
        }

        if (! $this->assistant->isConfigured()) {
            return response()->json(['message' => 'The AI assistant is not set up yet. Ask your administrator to add an AI API key.'], 503);
        }

        $facts = match ($page) {
            'balances' => $this->facts->forBalances($domain, $location, $user, $filters, $withResult),
            'cash_in_out' => $this->facts->forCashInOut($domain, $location, $user, $filters, $allPlaces, $withResult),
            'counts' => $this->facts->forCounts($domain, $location, $user, $filters, $view, $withResult),
            'cash_on_hand' => $this->facts->forCashOnHand($domain, $filters, $withResult),
        };

        try {
            $answer = $this->assistant->explainWallet(
                $page,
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
            'disclaimer' => 'AI-generated explanation of this page\'s figures. Things to check, not a finding.',
        ]);
    }
}
