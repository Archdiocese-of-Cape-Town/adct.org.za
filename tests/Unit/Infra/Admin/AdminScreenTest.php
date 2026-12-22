<?php

declare(strict_types=1);

namespace {
    require_once dirname(__DIR__, 3) . '/Support/WordPressStubs.php';
    require_once dirname(__DIR__, 3) . '/Support/WordPressCapabilityStubs.php';
    require_once dirname(__DIR__, 3) . '/Support/AdminWordPressStubs.php';
}

namespace ADCT\ParishIntake\Infra\Admin {
    // No screen test reaches paginate_links() or wp_kses_post(); they are declared here, for this test only.
    if (! function_exists('ADCT\ParishIntake\Infra\Admin\paginate_links')) {
        function paginate_links(array $arguments): string
        {
            $GLOBALS['admin_screen_paginate'] = $arguments;

            return '<a class="page-numbers" href="#">2</a><script>x</script>';
        }
    }

    if (! function_exists('ADCT\ParishIntake\Infra\Admin\wp_kses_post')) {
        function wp_kses_post(string $markup): string
        {
            return (string) preg_replace('#<script>.*?</script>#', '', $markup);
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Admin {
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Admin\AdminScreen;
    use DateTimeImmutable;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class AdminScreenTest extends TestCase
    {
        protected function tearDown(): void
        {
            $_GET = [];
            $_POST = [];
            unset(
                $GLOBALS['adct_test_wp_caps'],
                $GLOBALS['adct_test_redirect'],
                $GLOBALS['audit_page_died'],
                $GLOBALS['admin_screen_paginate']
            );
        }

        public function testTheScreensOwnCapabilityGatesByDefaultAndRefusesWithA403(): void
        {
            $GLOBALS['adct_test_wp_caps'] = ['probe_capability'];
            (new ProbeScreen())->guard();

            $GLOBALS['adct_test_wp_caps'] = ['some_other_capability'];
            [$status, $message] = $this->refusal(static fn () => (new ProbeScreen())->guard());

            self::assertSame(403, $status);
            self::assertSame('You may not probe &amp; poke.', $message, 'The refusal is escaped once.');
        }

        public function testAnExplicitCapabilityAndMessageOverrideTheScreensOwn(): void
        {
            $GLOBALS['adct_test_wp_caps'] = ['probe_capability'];
            [$status, $message] = $this->refusal(
                static fn () => (new ProbeScreen())->guard('run_jobs', 'You may not run jobs.')
            );

            self::assertSame(403, $status);
            self::assertSame('You may not run jobs.', $message);

            $GLOBALS['adct_test_wp_caps'] = ['run_jobs'];
            (new ProbeScreen())->guard('run_jobs', 'You may not run jobs.');
            $this->addToAssertionCount(1);
        }

        public function testRequestTextIsScalarOnlyAndEmptyWhenMissing(): void
        {
            $_GET = ['name' => 'St Mary', 'count' => 7, 'list' => ['a']];
            $_POST = ['name' => 'Posted', 'list' => ['a']];
            $screen = new ProbeScreen();

            self::assertSame('St Mary', $screen->get('name'));
            self::assertSame('7', $screen->get('count'));
            self::assertSame('', $screen->get('list'));
            self::assertSame('', $screen->get('missing'));
            self::assertSame('Posted', $screen->post('name'));
            self::assertSame('', $screen->post('list'));
            self::assertSame('', $screen->post('missing'));
        }

        public function testThePageNumberIsOneUnlessAPositiveNumberIsGiven(): void
        {
            $screen = new ProbeScreen();
            self::assertSame(1, $screen->page());

            foreach (['0' => 1, '-4' => 4, 'abc' => 1, '3' => 3] as $given => $expected) {
                $_GET = ['paged' => (string) $given];
                self::assertSame($expected, $screen->page(), 'paged=' . $given);
            }

            $_GET = ['paged' => ['2']];
            self::assertSame(1, $screen->page());
        }

        public function testUrlsAndRedirectsPointAtTheScreensOwnSlugFirst(): void
        {
            $screen = new ProbeScreen();

            self::assertStringEndsWith('admin.php?page=adct-probe', $screen->url());
            self::assertStringEndsWith('admin.php?page=adct-probe&saved=1&id=4', $screen->url(['saved' => 1, 'id' => 4]));

            try {
                $screen->go(['saved' => 1]);
                self::fail('The redirect did not end the request.');
            } catch (\AdctTestRedirect) {
                self::assertStringEndsWith('admin.php?page=adct-probe&saved=1', $GLOBALS['adct_test_redirect']);
            }
        }

        public function testTimestampsAreUtcDatabaseTimeAndLabelsAreWorded(): void
        {
            $clock = new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-12-05 09:30:15+02:00');
                }
            };

            self::assertSame('2026-12-05 07:30:15', ProbeScreen::timestamp($clock));
            self::assertSame('Needs Review', ProbeScreen::word('needs_review'));
            self::assertSame('Auto Approve', ProbeScreen::word('auto-approve'));
        }

        public function testPrevNextIsHiddenForOnePageAndKeepsTheFilterArguments(): void
        {
            $screen = new ProbeScreen();
            self::assertSame('', $this->capture(static fn () => $screen->prevNext(['status' => 'failed'], 1, 1, '3 messages')));

            $first = $this->capture(static fn () => $screen->prevNext(['status' => 'failed'], 1, 3, '60 messages'));
            self::assertStringContainsString('<span class="displaying-num">60 messages</span>', $first);
            self::assertStringContainsString('<span class="tablenav-pages-navspan">Previous</span>', $first);
            self::assertStringContainsString('Page 1 of 3', $first);
            self::assertStringContainsString('page=adct-probe&amp;status=failed&amp;paged=2">Next</a>', $first);

            $last = $this->capture(static fn () => $screen->prevNext([], 3, 3, '60 messages'));
            self::assertStringContainsString('page=adct-probe&amp;paged=2">Previous</a>', $last);
            self::assertStringContainsString('<span class="tablenav-pages-navspan">Next</span>', $last);
        }

        public function testPageLinksAreHiddenForOnePageAndDropEmptyFilters(): void
        {
            $screen = new ProbeScreen();
            self::assertSame('', $this->capture(static fn () => $screen->links(['q' => 'x'], 1, 20, 20)));
            self::assertArrayNotHasKey('admin_screen_paginate', $GLOBALS);

            $markup = $this->capture(
                static fn () => $screen->links(['q' => 'mary', 'deanery' => 0, 'status' => '', 'type' => 'email'], 2, 41, 20)
            );

            self::assertSame(
                '<div class="tablenav"><div class="tablenav-pages"><a class="page-numbers" href="#">2</a></div></div>',
                $markup,
                'The links pass through wp_kses_post().'
            );
            $arguments = $GLOBALS['admin_screen_paginate'];
            self::assertStringEndsWith(
                'admin.php?' . http_build_query(['page' => 'adct-probe', 'paged' => '%#%', 'q' => 'mary', 'type' => 'email']),
                $arguments['base']
            );
            self::assertSame(['format' => '', 'current' => 2, 'total' => 3, 'type' => 'plain'], array_diff_key($arguments, ['base' => true]));
        }

        /** @return array{0: int, 1: string} */
        private function refusal(callable $guard): array
        {
            try {
                $guard();
            } catch (\AdctTestWpDie $refused) {
                return [$refused->status, $refused->getMessage()];
            } catch (RuntimeException $refused) {
                // AuditLogPageTest's wp_die() won the include order: it records the call instead.
                $died = $GLOBALS['audit_page_died'] ?? null;
                self::assertIsArray($died, 'An unexpected exception ended the request: ' . $refused::class);

                return [(int) ($died['arguments']['response'] ?? 0), (string) $died['message']];
            }

            self::fail('The guard let the request through.');
        }

        private function capture(callable $render): string
        {
            ob_start();
            try {
                $render();
            } finally {
                $markup = (string) ob_get_clean();
            }

            return $markup;
        }
    }

    final class ProbeScreen extends AdminScreen
    {
        protected const PAGE_SLUG = 'adct-probe';
        protected const CAPABILITY = 'probe_capability';
        protected const DENIED = 'You may not probe & poke.';

        public function guard(?string $capability = null, ?string $message = null): void
        {
            $this->requireCapability($capability, $message);
        }

        public function get(string $key): string
        {
            return $this->getText($key);
        }

        public function post(string $key): string
        {
            return $this->postText($key);
        }

        public function page(): int
        {
            return $this->queryPage();
        }

        public function url(array $arguments = []): string
        {
            return $this->pageUrl($arguments);
        }

        public function go(array $arguments): void
        {
            $this->redirect($arguments);
        }

        public static function timestamp(ClockInterface $clock): string
        {
            return self::utcTimestamp($clock);
        }

        public static function word(string $value): string
        {
            return self::label($value);
        }

        public function prevNext(array $arguments, int $page, int $totalPages, string $count): void
        {
            $this->renderPrevNext($arguments, $page, $totalPages, $count);
        }

        public function links(array $filters, int $page, int $total, int $pageSize): void
        {
            $this->renderPageLinks($filters, $page, $total, $pageSize);
        }
    }
}
