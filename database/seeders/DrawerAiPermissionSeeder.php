<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\SeedsFeaturePermissions;
use Illuminate\Database\Seeder;

/**
 * Explain my drawer: the AI puts a shift's (or, supervisors and up, the store's day's) figures on
 * Today's drawer into plain words. Everyone on the till: someone who counts blind gets how Expected
 * is reached, never short or over (DrawerExplainController checks that). Uses AI credits.
 * For an existing database:
 * php artisan db:seed --class=DrawerAiPermissionSeeder --force
 *
 * Creates the permission if it is missing and gives each default role the ones it lacks, like
 * RolePermissionSeeder; it never removes anything.
 */
class DrawerAiPermissionSeeder extends Seeder
{
    use SeedsFeaturePermissions;

    public const ROUTES = ['wallet.drawer.explain'];

    public const ROLES = ['super admin', 'admin', 'manager', 'supervisor', 'cashier'];

    public function run(): void
    {
        $this->seedFeaturePermissions('Explain my drawer', [], self::ROUTES, self::ROLES);
    }
}
