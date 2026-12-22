<?php

namespace ADCT\ParishIntake\Infra;

use ADCT\ParishIntake\Context;
use ADCT\ParishIntake\Infra\Settings\Secrets;
use ADCT\ParishIntake\Module;

/** Emailed action links, the schema upgrade and the WP-Cron jobs. Registered last: its init 10 hook runs after the public listing's. */
final class InfraModule extends Module
{
    private Context $context;

    public function register(Context $c): void
    {
        $this->context = $c;
        $endpoint = $c->actionTokenEndpoint(...);
        self::hook('query_vars', $endpoint, 'registerQueryVars');
        self::hook('template_redirect', $endpoint, 'handleRequest', 0);
        add_action('admin_init', [$this, 'maybeRunDatabaseMigrations'], 5);
        // WP-Cron never fires admin_init; upgrade before any job reads a new column.
        add_action('init', [$this, 'maybeRunDatabaseMigrationsForCron'], 1);
        $c->jobScheduler()->registerHooks();
    }

    public function maybeRunDatabaseMigrations(): void
    {
        $this->context->schemaInstaller()->run();
        Secrets::stopAutoloadingStoredSecrets();
    }

    public function maybeRunDatabaseMigrationsForCron(): void
    {
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            $this->maybeRunDatabaseMigrations();
        }
    }
}
