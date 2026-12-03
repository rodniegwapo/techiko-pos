<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication {
        createApplication as baseCreateApplication;
    }

    /**
     * Tests wipe their database (RefreshDatabase): stop before touching any database that isn't
     * a test one, such as the app's own techiko_pos, whatever .env, a cached config or the
     * command line say.
     */
    public function createApplication()
    {
        $app = $this->baseCreateApplication();

        $default = $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$default}.database");
        if ($database !== ':memory:' && ! str_ends_with($database, '_testing')) {
            fwrite(STDERR, "\nRefusing to run tests on the database \"{$database}\": tests wipe it. Use techiko_pos_testing (phpunit.xml), and run `php artisan config:clear` if the config is cached.\n");
            exit(1);
        }

        return $app;
    }
}
