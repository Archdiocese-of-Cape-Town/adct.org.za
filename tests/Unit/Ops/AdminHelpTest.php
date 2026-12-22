<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../Support/WordPressStubs.php';
    require_once __DIR__ . '/../../Support/WordPressCapabilityStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Ops {

    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Ops\AdminHelp;
    use InvalidArgumentException;
    use PHPUnit\Framework\TestCase;

    use function esc_url;

    /**
     * The Help tabs and the guide URLs: the registry against the screens that exist (keyed by WordPress screen id,
     * gated on each menu's own capability), the escaping, and the absence of any form.
     */
    final class AdminHelpTest extends TestCase
    {
        private const HEALTH_SCREEN = 'adct-parish-intake_page_adct-parish-intake-health';
        private const REVIEW_SCREEN = 'adct-parish-intake_page_adct-parish-intake-review';

        /**
         * Menu slug to the screen ids it produces, read out of the add_(sub)menu_page calls in src. The retention
         * screen is gone: retention is configured on Settings.
         *
         * @var array<string, list<string>>
         */
        private const SCREENS = [
            'adct-parish-intake' => ['toplevel_page_adct-parish-intake'],
            'adct-parish-intake-review' => [
                'adct-parish-intake_page_adct-parish-intake-review',
                'toplevel_page_adct-parish-intake-review',
            ],
            'adct-parish-intake-parishes' => ['adct-parish-intake_page_adct-parish-intake-parishes'],
            'adct-parish-intake-deaneries' => ['adct-parish-intake_page_adct-parish-intake-deaneries'],
            'adct-parish-intake-senders' => ['adct-parish-intake_page_adct-parish-intake-senders'],
            'adct-parish-intake-sources' => ['adct-parish-intake_page_adct-parish-intake-sources'],
            'adct-parish-intake-inbox' => ['adct-parish-intake_page_adct-parish-intake-inbox'],
            'adct-parish-intake-mailboxes' => ['adct-parish-intake_page_adct-parish-intake-mailboxes'],
            'adct-parish-intake-outbound-mail' => ['adct-parish-intake_page_adct-parish-intake-outbound-mail'],
            'adct-parish-intake-jobs' => ['adct-parish-intake_page_adct-parish-intake-jobs'],
            'adct-parish-intake-health' => ['adct-parish-intake_page_adct-parish-intake-health'],
            'adct-parish-intake-audit-log' => ['adct-parish-intake_page_adct-parish-intake-audit-log'],
            'adct-parish-intake-settings' => ['adct-parish-intake_page_adct-parish-intake-settings'],
            'adct-parish-intake-manual-parser' => ['adct-parish-intake_page_adct-parish-intake-manual-parser'],
        ];

        protected function setUp(): void
        {
            $GLOBALS['adct_test_wp_screen'] = null;
            $GLOBALS['adct_test_wp_caps'] = [];
            $GLOBALS['adct_test_wp_actions'] = [];
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_wp_screen'], $GLOBALS['adct_test_wp_caps'], $GLOBALS['adct_test_wp_actions']);
        }

        public function testEveryRegisteredScreenHasHelpAndNoHelpIsForAScreenThatIsGone(): void
        {
            $known = array_merge(...array_values(self::SCREENS));
            sort($known);
            $registered = AdminHelp::screenIds();
            sort($registered);

            self::assertSame($known, $registered);
        }

        public function testHelpIsGatedOnEachScreensOwnPluginCapability(): void
        {
            self::assertSame(Capabilities::VIEW_REPORTS, AdminHelp::forScreen(self::HEALTH_SCREEN)['capability']);
            self::assertSame(Capabilities::VIEW_REPORTS, AdminHelp::forScreen('adct-parish-intake_page_adct-parish-intake-jobs')['capability']);
            self::assertSame(Capabilities::REVIEW, AdminHelp::forScreen(self::REVIEW_SCREEN)['capability']);
            self::assertSame(Capabilities::APPROVE_DEANERY, AdminHelp::forScreen('toplevel_page_adct-parish-intake-review')['capability']);
            self::assertSame(Capabilities::MANAGE_DIRECTORY, AdminHelp::forScreen('adct-parish-intake_page_adct-parish-intake-parishes')['capability']);

            foreach (AdminHelp::screenIds() as $screenId) {
                self::assertContains(AdminHelp::forScreen($screenId)['capability'], [
                    Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_DIRECTORY, Capabilities::REVIEW,
                    Capabilities::VIEW_REPORTS, Capabilities::APPROVE_DEANERY,
                ], $screenId);
            }
        }

        /** A stale anchor still opens the right document, at the top, which looks like the link works. */
        public function testEveryAnchorIsAHeadingInTheOperatorGuide(): void
        {
            $anchors = self::headingAnchors('docs/operator-guide.md');
            self::assertNotEmpty($anchors);

            foreach (AdminHelp::screenIds() as $screenId) {
                self::assertContains(AdminHelp::forScreen($screenId)['anchor'], $anchors, $screenId);
            }

            // Linked from the health screen and docs/hosting-environment.md.
            foreach (['keep-scheduled-jobs-running', 'outbound-email-and-hourly-cap', 'configure-retention-cleanup'] as $anchor) {
                self::assertContains($anchor, $anchors);
            }
        }

        public function testGuideLinksLeadWithTheScreensOwnSectionThenItsLabelledGuides(): void
        {
            self::assertSame([
                'operator' => AdminHelp::OPERATOR_GUIDE . '#review-approve-and-correct',
                'approver' => AdminHelp::APPROVER_GUIDE,
                'parish' => AdminHelp::PARISH_GUIDE,
            ], AdminHelp::guideLinks(self::REVIEW_SCREEN));
            self::assertSame(
                ['operator' => AdminHelp::operator('add-or-change-a-parish')],
                AdminHelp::guideLinks('adct-parish-intake_page_adct-parish-intake-parishes')
            );
            $guides = array_keys(AdminHelp::GUIDES);
            $labels = array_keys(AdminHelp::GUIDE_LABELS);
            sort($guides);
            sort($labels);
            self::assertSame($guides, $labels);
        }

        public function testAnUnknownScreenOrGuideKeyIsRefused(): void
        {
            self::assertNotContains('adct-parish-intake_page_adct-parish-intake-nope', AdminHelp::screenIds());

            try {
                AdminHelp::forScreen('adct-parish-intake_page_adct-parish-intake-nope');
                self::fail('An unknown screen was accepted.');
            } catch (InvalidArgumentException) {
            }

            $this->expectExceptionMessage('Unknown guide key: operatr');
            AdminHelp::guideLinks(self::REVIEW_SCREEN, ['operatr']);
        }

        public function testGuideUrlsAreTheLiteralAddressesOfDocumentsInThisRepository(): void
        {
            self::assertSame('https://github.com/Archdiocese-of-Cape-Town/adct.org.za/blob/main/docs/operator-guide.md', AdminHelp::OPERATOR_GUIDE);
            self::assertSame('https://github.com/Archdiocese-of-Cape-Town/adct.org.za/blob/main/docs/parish-submission-guide.md', AdminHelp::PARISH_GUIDE);
            self::assertSame('https://github.com/Archdiocese-of-Cape-Town/adct.org.za/blob/main/docs/approver-guide.md', AdminHelp::APPROVER_GUIDE);

            foreach (AdminHelp::GUIDES as $url) {
                self::assertFileExists(dirname(__DIR__, 3) . '/' . substr($url, strpos($url, '/blob/main/') + 11));
            }
        }

        public function testOperatorAnchorsAreAppendedOnceAndOmittedWhenEmpty(): void
        {
            self::assertSame(AdminHelp::OPERATOR_GUIDE . '#your-daily-routine', AdminHelp::operator('your-daily-routine'));
            self::assertSame(AdminHelp::OPERATOR_GUIDE . '#check-intake-health', AdminHelp::operator('#check-intake-health'));
            self::assertSame(AdminHelp::OPERATOR_GUIDE, AdminHelp::operator());
        }

        /** The second copy of a URL is the one that goes stale. */
        public function testNoOtherSourceFileQuotesAGuideUrl(): void
        {
            $offenders = array_filter(
                self::phpFiles(),
                static fn (string $file): bool => ! str_ends_with($file, 'Ops/AdminHelp.php')
                    && str_contains((string) file_get_contents($file), 'blob/main/docs/')
            );

            self::assertSame([], array_values($offenders));
        }

        public function testItRegistersOneHookOnAdminHead(): void
        {
            $help = new AdminHelp();
            $help->register();

            self::assertSame(['admin_head'], array_keys($GLOBALS['adct_test_wp_actions']));
            self::assertSame([[$help, 'renderHelpTabs']], array_map('array_values', $GLOBALS['adct_test_wp_actions']['admin_head']));
        }

        public function testOnlyAUserWhoCanOpenAPluginScreenGetsItsTabs(): void
        {
            $tabs = $this->tabsFor(self::HEALTH_SCREEN, [Capabilities::VIEW_REPORTS]);
            self::assertSame(['adct-parish-intake-overview', 'adct-parish-intake-guides'], array_column($tabs, 'id'));

            self::assertSame([], $this->tabsFor(self::HEALTH_SCREEN, [Capabilities::REVIEW]));
            self::assertSame([], $this->tabsFor(self::HEALTH_SCREEN, []));
            self::assertSame([], $this->tabsFor('adct-parish-intake_page_adct-parish-intake-settings', [Capabilities::VIEW_REPORTS]));
            self::assertNotSame([], $this->tabsFor('toplevel_page_adct-parish-intake-review', [Capabilities::APPROVE_DEANERY]));
            self::assertSame([], $this->tabsFor('edit-page', [Capabilities::MANAGE_SETTINGS]));

            $GLOBALS['adct_test_wp_screen'] = null;
            (new AdminHelp())->renderHelpTabs();
        }

        public function testTheTabsLinkTheScreensSectionAndNameEachGuide(): void
        {
            [$overview, $guides] = array_column($this->tabsFor(self::REVIEW_SCREEN, [Capabilities::REVIEW]), 'content');

            self::assertStringContainsString('href="' . esc_url(AdminHelp::operator('review-approve-and-correct')) . '"', $overview);
            self::assertStringContainsString('href="' . esc_url(AdminHelp::APPROVER_GUIDE) . '"', $guides);
            self::assertStringContainsString('href="' . esc_url(AdminHelp::PARISH_GUIDE) . '"', $guides);
            self::assertStringContainsString('Approver guide', $guides);
            self::assertSame(3, preg_match_all('/href="[^"]*"/', $guides));
            self::assertSame(3, substr_count($guides, '<li>'));
        }

        public function testPluginTextInTheHelpIsEscaped(): void
        {
            $content = (new AdminHelp())->overviewContent('Watch out for <script>alert("x")</script> & co', self::REVIEW_SCREEN);

            self::assertStringNotContainsString('<script>', $content);
            self::assertStringContainsString('&lt;script&gt;', $content);
            self::assertStringContainsString('&amp;', $content);
        }

        /** Read-only prose: no form, input, button or nonce, and $_POST untouched. */
        public function testTheHelpPaneContainsNoForm(): void
        {
            $_POST = ['adct_parish_intake_should_not_appear' => '1'];

            foreach (AdminHelp::screenIds() as $screenId) {
                foreach ($this->tabsFor($screenId, [Capabilities::MANAGE_SETTINGS, Capabilities::VIEW_REPORTS]) as $tab) {
                    foreach (['<form', '<input', '<button', 'nonce'] as $needle) {
                        self::assertStringNotContainsString($needle, strtolower($tab['content']));
                    }
                }
            }

            self::assertSame(['adct_parish_intake_should_not_appear' => '1'], $_POST);
            $_POST = [];
        }

        /**
         * @param list<string> $capabilities
         * @return list<array{id: string, title: string, content: string}>
         */
        private function tabsFor(string $screenId, array $capabilities): array
        {
            $screen = new \WP_Screen();
            $screen->id = $screenId;
            $GLOBALS['adct_test_wp_screen'] = $screen;
            $GLOBALS['adct_test_wp_caps'] = $capabilities;
            (new AdminHelp())->renderHelpTabs();

            return $screen->help_tabs;
        }

        /** @return list<string> */
        private static function phpFiles(): array
        {
            $files = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }

            return $files;
        }

        /**
         * The anchors GitHub derives from headings: drop links and markup, lowercase, keep letters, digits, spaces
         * and hyphens, then turn spaces into hyphens.
         *
         * @return list<string>
         */
        private static function headingAnchors(string $relativePath): array
        {
            $anchors = [];

            foreach (preg_split('/\R/', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $relativePath)) ?: [] as $line) {
                if (preg_match('/^#{2,4}\s+(.*)$/', $line, $matches) !== 1) {
                    continue;
                }

                $text = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $matches[1]) ?? $matches[1];
                $text = strtolower(trim(preg_replace('/[*_`]/', '', $text) ?? $text));
                $text = preg_replace('/\s+/', '-', trim(preg_replace('/[^\p{L}\p{N}\s-]/u', '', $text) ?? $text)) ?? $text;

                if ($text !== '') {
                    $anchors[] = $text;
                }
            }

            return $anchors;
        }
    }
}
