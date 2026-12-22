<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use InvalidArgumentException;
use WP_Screen;

/**
 * The Help tab on each Parish Intake screen, and the one place the guide URLs in docs/ are written.
 *
 * SCREENS is keyed by WordPress screen id (`{parent}_page_{slug}`, `toplevel_page_{slug}`), not by slug, and
 * each entry's capability is the one its menu is registered with, so the help never describes a screen the
 * user would be refused by.
 */
final class AdminHelp
{
    public const OPERATOR_GUIDE = 'https://github.com/Archdiocese-of-Cape-Town/adct.org.za/blob/main/docs/operator-guide.md';
    public const PARISH_GUIDE = 'https://github.com/Archdiocese-of-Cape-Town/adct.org.za/blob/main/docs/parish-submission-guide.md';
    public const APPROVER_GUIDE = 'https://github.com/Archdiocese-of-Cape-Town/adct.org.za/blob/main/docs/approver-guide.md';

    /** Guide key to URL. */
    public const GUIDES = ['operator' => self::OPERATOR_GUIDE, 'parish' => self::PARISH_GUIDE, 'approver' => self::APPROVER_GUIDE];

    public const GUIDE_LABELS = [
        'operator' => 'Operator guide (this screen in detail)',
        'approver' => 'Approver guide (approving from an email)',
        'parish' => 'Parish guide (how to send events in)',
    ];

    private const REVIEW = [
        'title' => 'Reviewing events',
        'body' => 'Every event a parish emailed is a draft here until somebody decides about it.'
            . ' Open a row to check the date, time and place, correct anything the parser got'
            . ' wrong, then approve it. Approving puts it on the events page and in the calendar feed.',
        'anchor' => 'review-approve-and-correct',
        'guides' => ['approver', 'parish'],
    ];

    /** @var array<string, array{capability: string, title: string, body: string, anchor: string, guides?: list<string>}> */
    private const SCREENS = [
        'adct-parish-intake_page_adct-parish-intake-review' => ['capability' => Capabilities::REVIEW] + self::REVIEW,
        // ReviewQueuePage registers the queue top-level for a dean without REVIEW, which is another screen id.
        'toplevel_page_adct-parish-intake-review' => ['capability' => Capabilities::APPROVE_DEANERY] + self::REVIEW,
        'adct-parish-intake_page_adct-parish-intake-parishes' => [
            'capability' => Capabilities::MANAGE_DIRECTORY,
            'title' => 'Parishes, venues and contacts',
            'body' => 'Each row is a parish. Add one by hand, or import the whole directory from a CSV.'
                . ' The Contacts tab on a parish lists the people allowed to send events in for it.',
            'anchor' => 'add-or-change-a-parish',
        ],
        'adct-parish-intake_page_adct-parish-intake-deaneries' => [
            'capability' => Capabilities::MANAGE_DIRECTORY,
            'title' => 'Deaneries and their approvers',
            'body' => 'A deanery needs at least one active approver. A deanery without one has nobody to'
                . ' approve its events, so archdiocese reviewers cover it until you assign somebody.',
            'anchor' => 'manage-deaneries-and-approvers',
        ],
        'adct-parish-intake_page_adct-parish-intake-senders' => [
            'capability' => Capabilities::MANAGE_DIRECTORY,
            'title' => 'Senders',
            'body' => 'Every email address that has sent an event in, and the parishes it is linked to.'
                . ' A new address is unverified until somebody checks it with the parish.',
            'anchor' => 'manage-parish-contacts-and-senders',
        ],
        'adct-parish-intake_page_adct-parish-intake-sources' => [
            'capability' => Capabilities::MANAGE_DIRECTORY,
            'title' => 'Sources',
            'body' => 'Where events come from: an email mailbox, an ICS file, a web page or a Facebook'
                . ' page. The health columns say when a source was last read and what went wrong.',
            'anchor' => 'manage-sources',
        ],
        'adct-parish-intake_page_adct-parish-intake-inbox' => [
            'capability' => Capabilities::REVIEW,
            'title' => 'Inbox',
            'body' => 'Every email received, and how far it got. A failed message can be reprocessed'
                . ' once you have fixed the reason shown.',
            'anchor' => 'review-the-inbox-and-reprocess-failures',
        ],
        'adct-parish-intake_page_adct-parish-intake-mailboxes' => [
            'capability' => Capabilities::MANAGE_SETTINGS,
            'title' => 'Mailboxes',
            'body' => 'The email accounts the plugin reads. Use Test connection after any change: it'
                . ' signs in, counts unread messages and checks the Processed folder exists, without'
                . ' downloading anything.',
            'anchor' => 'connect-the-events-mailbox-on-xneelo',
        ],
        'adct-parish-intake_page_adct-parish-intake-outbound-mail' => [
            'capability' => Capabilities::MANAGE_SETTINGS,
            'title' => 'Outbound email',
            'body' => 'Turn on Test mode before letting a test site send real email. Only the addresses'
                . ' and domains you list will receive anything; everything else is held back and listed'
                . ' here as suppressed.',
            'anchor' => 'outbound-email-and-hourly-cap',
        ],
        'adct-parish-intake_page_adct-parish-intake-jobs' => [
            'capability' => Capabilities::VIEW_REPORTS,
            'title' => 'Scheduled jobs',
            'body' => 'The background work: reading mailboxes, reading saved messages and sending queued'
                . ' email. Run now starts one immediately, with the same time limits and checkpoints cron'
                . ' uses.',
            'anchor' => 'keep-scheduled-jobs-running',
        ],
        'adct-parish-intake_page_adct-parish-intake-health' => [
            'capability' => Capabilities::VIEW_REPORTS,
            'title' => 'Health',
            'body' => 'Start here when something looks stuck. This page says when the background jobs'
                . ' last ran, what is waiting, and what needs attention.',
            'anchor' => 'check-intake-health',
        ],
        'adct-parish-intake_page_adct-parish-intake-audit-log' => [
            'capability' => Capabilities::VIEW_REPORTS,
            'title' => 'Audit log',
            'body' => 'Who approved, rejected, edited, reverted, assigned or published what, and when.'
                . ' Read-only: the trail is kept append-only and pruned by the retention cleanup, so if'
                . ' a row looks wrong the answer is in the other columns, not in removing it.',
            'anchor' => 'read-the-audit-log',
        ],
        'adct-parish-intake_page_adct-parish-intake-settings' => [
            'capability' => Capabilities::MANAGE_SETTINGS,
            'title' => 'Settings',
            'body' => 'Site-wide settings: the AI provider (off by default), how confident a parse has to'
                . ' be, which bulletin sections to skip, poster image OCR (also off by default, and it'
                . ' sends the image to a third party when it is on), and data retention.',
            'anchor' => 'configure-parser-safeguards',
        ],
        'adct-parish-intake_page_adct-parish-intake-manual-parser' => [
            'capability' => Capabilities::REVIEW,
            'title' => 'Manual parser',
            'body' => 'Paste a notice to see how it would be read. This is a test only: it creates no'
                . ' event, sends no confirmation email and changes nothing.',
            'anchor' => 'configure-parser-safeguards',
        ],
        'toplevel_page_adct-parish-intake' => [
            'capability' => Capabilities::REVIEW,
            'title' => 'Parish Intake',
            'body' => 'Events emailed to the parish mailbox arrive as drafts. Somebody approves each one'
                . ' before it appears on the public events page.',
            'anchor' => 'your-daily-routine',
        ],
    ];

    public function register(): void
    {
        add_action('admin_head', [$this, 'renderHelpTabs']);
    }

    /** On admin_head: adds the overview and guides tabs to a plugin screen the user may open. */
    public function renderHelpTabs(): void
    {
        $screen = function_exists(__NAMESPACE__ . '\\get_current_screen') || function_exists('get_current_screen')
            ? get_current_screen()
            : null;

        if (! $screen instanceof WP_Screen || ! isset(self::SCREENS[$screen->id])
            || ! current_user_can(self::SCREENS[$screen->id]['capability'])) {
            return;
        }

        $screen->add_help_tab([
            'id' => 'adct-parish-intake-overview',
            'title' => self::SCREENS[$screen->id]['title'],
            'content' => $this->overviewContent(self::SCREENS[$screen->id]['body'], $screen->id),
        ]);
        $screen->add_help_tab([
            'id' => 'adct-parish-intake-guides',
            'title' => __('Guides', 'adct-parish-intake'),
            'content' => $this->guidesContent($screen->id),
        ]);
    }

    public function overviewContent(string $body, string $screenId): string
    {
        return '<p>' . esc_html($body) . '</p><p><a href="' . esc_url(self::guideLinks($screenId)['operator']) . '">'
            . esc_html__('Read this section of the operator guide', 'adct-parish-intake') . '</a></p>';
    }

    public function guidesContent(string $screenId): string
    {
        $items = '';

        foreach (self::guideLinks($screenId) as $key => $url) {
            $items .= '<li><a href="' . esc_url($url) . '">' . esc_html(self::GUIDE_LABELS[$key]) . '</a></li>';
        }

        return '<p>' . esc_html__('These guides are also in the plugin repository under docs/.', 'adct-parish-intake')
            . '</p><ul>' . $items . '</ul>';
    }

    /** @return list<string> */
    public static function screenIds(): array
    {
        return array_keys(self::SCREENS);
    }

    /** @return array{capability: string, title: string, body: string, anchor: string, guides: list<string>} */
    public static function forScreen(string $screenId): array
    {
        if (! isset(self::SCREENS[$screenId])) {
            throw new InvalidArgumentException('No help is registered for screen: ' . $screenId);
        }

        return self::SCREENS[$screenId] + ['guides' => []];
    }

    /**
     * The screen's own operator-guide section first, then its extra guides ($extraGuideKeys overrides them).
     *
     * @param list<string>|null $extraGuideKeys
     * @return array<string, string> guide key to URL, in display order
     */
    public static function guideLinks(string $screenId, ?array $extraGuideKeys = null): array
    {
        $help = self::forScreen($screenId);
        $links = ['operator' => self::operator($help['anchor'])];

        foreach ($extraGuideKeys ?? $help['guides'] as $key) {
            $links[$key] = self::GUIDES[$key] ?? throw new InvalidArgumentException('Unknown guide key: ' . $key);
        }

        return $links;
    }

    /** The operator guide, at a heading anchor written exactly as GitHub derives it. */
    public static function operator(string $anchor = ''): string
    {
        return self::OPERATOR_GUIDE . ($anchor === '' ? '' : '#' . ltrim($anchor, '#'));
    }
}
