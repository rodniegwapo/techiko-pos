<?php

namespace App\Support\Wallet;

use App\Models\User;
use App\Services\Ai\FinancialAssistant;
use App\Support\RoutePermission;

/** Whether a wallet page shows its "Explain" button: an AI key is set up, and the user may ask. */
final class WalletAi
{
    /** @return array{aiEnabled: bool, canExplainDrawer: bool} */
    public static function props(?User $user): array
    {
        return [
            'aiEnabled' => app(FinancialAssistant::class)->isConfigured(),
            'canExplainDrawer' => $user !== null && RoutePermission::allows($user, 'wallet.drawer.explain'),
        ];
    }
}
