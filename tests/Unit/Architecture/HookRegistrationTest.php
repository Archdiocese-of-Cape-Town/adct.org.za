<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Architecture;

use ADCT\ParishIntake\Review\FrontEndApprovalQueue;
use ADCT\ParishIntake\Review\Portal\ParishPortal;
use ADCT\ParishIntake\Review\ReviewQueuePage;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Pins every hook the plugin registers at boot: name, priority, accepted args and target, sorted the way
 * WordPress runs them (hook, priority, then registration order). Moving a hook between feature modules
 * must leave tests/fixtures/hook-registrations.txt unchanged apart from the owning module's name.
 * The boot runs in bare PHP in a subprocess, with add_action() and friends recording their calls.
 */
final class HookRegistrationTest extends TestCase
{
    private const RECORDER = <<<'PHP'
        <?php

        declare(strict_types=1);

        require $argv[1] . '/vendor/autoload.php';
        define('ABSPATH', $argv[1] . '/');
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
        };
        $GLOBALS['hooks'] = [];

        // "getter()->method" for a Module::hook() closure, "Class::method" for a callable pair, "job:<id>" for a cron job.
        function describe(mixed $callback): string
        {
            if (is_array($callback)) {
                $target = is_object($callback[0]) ? get_class($callback[0]) : $callback[0];
                return (is_object($callback[0]) ? (new ReflectionClass($target))->getShortName() : $target) . '::' . $callback[1];
            }
            $captured = (new ReflectionFunction($callback))->getStaticVariables();
            if (isset($captured['service'], $captured['method'])) {
                return (new ReflectionFunction($captured['service']))->getName() . '()->' . $captured['method'];
            }

            return isset($captured['jobId']) ? 'job:' . $captured['jobId'] : 'closure';
        }
        function record(string $kind, string $hook, mixed $callback, int $priority = 0, int $args = 0): bool
        {
            $GLOBALS['hooks'][] = [$hook, $priority, count($GLOBALS['hooks']), "{$kind} {$hook} {$priority} {$args} " . describe($callback)];
            return true;
        }
        function add_action($hook, $callback, $priority = 10, $args = 1) { return record('action', $hook, $callback, $priority, $args); }
        function add_filter($hook, $callback, $priority = 10, $args = 1) { return record('filter', $hook, $callback, $priority, $args); }
        function add_shortcode($tag, $callback) { return record('shortcode', $tag, $callback); }
        function register_activation_hook($file, $callback) { record('activation', basename($file), $callback); }
        function register_deactivation_hook($file, $callback) { record('deactivation', basename($file), $callback); }

        // adct-parish-intake.php without its prefixed-vendor require (the dev autoloader already has the classes).
        $file = $argv[1] . '/adct-parish-intake.php';
        register_activation_hook($file, ['ADCT\\ParishIntake\\Plugin', 'activate']);
        register_deactivation_hook($file, ['ADCT\\ParishIntake\\Plugin', 'deactivate']);
        ADCT\ParishIntake\Plugin::boot($file);

        $hooks = $GLOBALS['hooks'];
        usort($hooks, static fn (array $a, array $b): int => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));
        echo implode("\n", array_column($hooks, 3)), "\n";
        PHP;

    /** @var list<string>|null */
    private static ?array $recorded = null;

    public function testEveryHookNamePriorityAndArgumentCountIsPinned(): void
    {
        $pinned = file(dirname(__DIR__, 2) . '/fixtures/hook-registrations.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        self::assertSame($pinned, self::recorded());
    }

    /** WordPress runs a form posted to admin-post.php only through `admin_post_<action>`; a bare action name never fires. */
    public function testEveryReviewScreenPostHandlerIsHookedUnderAdminPost(): void
    {
        foreach ([ReviewQueuePage::class => 'reviewQueuePage', FrontEndApprovalQueue::class => 'frontEndApprovalQueue', ParishPortal::class => 'parishPortal'] as $class => $getter) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (str_starts_with($method->getName(), 'handle')) {
                    $target = ' ' . $getter . '()->' . $method->getName();
                    $hooked = array_filter(self::recorded(), static fn (string $line): bool => str_ends_with($line, $target));
                    self::assertNotEmpty($hooked, $class . '::' . $method->getName() . ' is not hooked.');
                    self::assertStringStartsWith('action admin_post_', (string) reset($hooked));
                }
            }
        }
    }

    /** @return list<string> */
    private static function recorded(): array
    {
        if (self::$recorded !== null) {
            return self::$recorded;
        }
        $root = dirname(__DIR__, 3);
        $script = (string) tempnam(sys_get_temp_dir(), 'adct-hooks-');
        file_put_contents($script, self::RECORDER);
        try {
            $process = proc_open([PHP_BINARY, $script, $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($process);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), "The hook recorder failed.\n" . $stdout . $stderr);
        } finally {
            unlink($script);
        }

        return self::$recorded = array_values(array_filter(explode("\n", $stdout), static fn (string $l): bool => $l !== ''));
    }
}
