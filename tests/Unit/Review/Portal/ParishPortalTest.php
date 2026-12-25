<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review\Portal;

require_once __DIR__ . '/PortalTestDoubles.php';

use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Core\Ingestion\PreparedEmailAttachment;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\PublicationAuthorityInterface;
use ADCT\ParishIntake\Publish\PublicationStore;
use ADCT\ParishIntake\Publish\ReviewRequiredPublicationAuthority;
use ADCT\ParishIntake\Publish\VerifiedContactPublicationAuthority;
use ADCT\ParishIntake\Review\CandidateEditForm;
use ADCT\ParishIntake\Review\CandidateReview;
use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
use ADCT\ParishIntake\Review\Portal\ParishPortal;
use ADCT\ParishIntake\Review\Portal\PortalRepository;
use ADCT\ParishIntake\Review\Portal\PosterUpload;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * E9 My events (ADR 0028): a parish contact acts only on their own parishes' events, every handler checks the
 * nonce, and every submission waits for approval unless the publication authority allows a contact change.
 * Fixtures are synthetic.
 */
final class ParishPortalTest extends TestCase
{
    private const EVENT = [
        'id' => 5,
        'title' => 'Fixture retreat',
        'parish_id' => 4,
        'fields' => [
            'title' => 'Fixture retreat', 'description' => 'Bring lunch.', 'all_day' => false,
            'event_date' => '2026-10-12', 'event_time' => '09:00', 'parish_id' => 4,
            'exdates' => [], 'rdates' => [], 'featured' => true, 'status_flag' => 'scheduled', 'event_type' => '',
            'contact' => ['name' => '', 'email' => '', 'phone' => ''],
        ],
        'recurrence' => [],
    ];

    /** The stored event as the form posts it back. */
    private const FORM = [
        'title' => 'Fixture retreat', 'description' => 'Bring lunch.', 'event_date' => '12/10/2026', 'event_time' => '09:00',
        'event_end_date' => '', 'event_end_time' => '', 'parish_id' => '4', 'venue_id' => '', 'event_type' => '',
        'exdates' => '', 'rdates' => '', 'contact_name' => '', 'contact_email' => '', 'contact_phone' => '',
        'recurrence_preset' => 'none',
    ];

    private PortalFake $portal;
    private PortalPublicationStore $published;
    private PortalLimitStore $limits;

    protected function setUp(): void
    {
        $GLOBALS['adct_review_stubs'] = 'Approval';
        $_GET = [];
        $_POST = [];
        $user = new \WP_User(7, 'office@example.test');
        $user->roles = ['parish_contact'];
        $GLOBALS['adct_portal_user'] = $user;
        $this->portal = new PortalFake();
        $this->portal->events = [self::EVENT['id'] => self::EVENT];
        $this->published = new PortalPublicationStore();
        $this->limits = new PortalLimitStore();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['adct_review_stubs'], $GLOBALS['adct_portal_user'], $GLOBALS['adct_portal_errors'], $GLOBALS['adct_portal_shortcodes']);
        $_GET = [];
        $_POST = [];
    }

    public function testTheListingShowsOnlyTheContactsParishesEscapedWithTheirActions(): void
    {
        $this->portal->rows = [
            ['id' => 5, 'title' => 'Retreat <b>day</b>', 'parish_id' => '4', 'status_flag' => 'scheduled', 'next_start' => '2026-10-12 07:00:00', 'last_start' => null],
            ['id' => 6, 'title' => 'Old fair', 'parish_id' => '4', 'status_flag' => 'cancelled', 'next_start' => null, 'last_start' => '2026-09-20 08:00:00'],
            ['id' => 8, 'title' => 'Waiting change', 'parish_id' => '4', 'status_flag' => 'scheduled', 'next_start' => '2026-11-01 08:00:00', 'last_start' => null],
        ];
        $this->portal->waiting = [['id' => 30, 'parish_id' => '4', 'fields' => '{"title":"New <i>mass</i>"}', 'match_kind' => 'update', 'match_event_id' => '8', 'status' => 'awaiting_approval']];

        $html = $this->portal()->render();

        self::assertSame([[4]], $this->portal->scopes, 'The listing reads only the contact\'s parishes.');
        self::assertStringContainsString('Retreat &lt;b&gt;day&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>day</b>', $html);
        self::assertStringContainsString('New &lt;i&gt;mass&lt;/i&gt;', $html);
        self::assertStringContainsString('Mon 12/10/2026 09:00', $html, 'Shown in the archdiocese\'s time.');
        self::assertStringContainsString('adct_pi_portal=edit&amp;event=5', $html);
        self::assertStringContainsString('adct_pi_portal=cancel&amp;event=5', $html);
        self::assertStringNotContainsString('adct_pi_portal=edit&amp;event=6', $html, 'A cancelled event cannot be edited.');
        self::assertStringNotContainsString('adct_pi_portal=edit&amp;event=8', $html, 'One pending change at a time.');
        self::assertStringContainsString('adct_pi_portal=duplicate&amp;event=6', $html);
        self::assertStringContainsString('Change waiting for approval', $html);
    }

    public function testOnlyALinkedParishContactSeesThePortal(): void
    {
        $GLOBALS['adct_portal_user']->roles = ['subscriber'];
        self::assertStringContainsString('My events is for parish contacts', $this->portal()->render());

        $GLOBALS['adct_portal_user']->roles = ['parish_contact'];
        $this->portal->parishes = [];
        self::assertStringContainsString('not linked to a parish yet', $this->portal()->render());

        $_POST = [ParishPortal::NONCE => 'nonce-for-' . ParishPortal::SUBMIT_ACTION] + self::FORM;
        self::assertSame(403, $this->stopStatus(fn () => $this->portal()->handleSubmit()));
        self::assertSame([], $this->portal->submitted);
    }

    public function testEditAndDuplicatePrefillTheFormAndAnotherParishsEventIsRefused(): void
    {
        $_GET = [ParishPortal::VIEW => 'edit', 'event' => '5'];
        $edit = $this->portal()->render();
        self::assertStringContainsString('Change this event', $edit);
        self::assertStringContainsString('value="Fixture retreat"', $edit);
        self::assertStringContainsString('name="event_id" value="5"', $edit);
        self::assertStringContainsString('Save change', $edit);
        self::assertStringNotContainsString('name="featured"', $edit, 'A contact cannot feature an event.');

        $_GET = [ParishPortal::VIEW => 'duplicate', 'event' => '5'];
        $duplicate = $this->portal()->render();
        self::assertStringContainsString('Submit an event', $duplicate);
        self::assertStringContainsString('value="Fixture retreat"', $duplicate);
        self::assertStringContainsString('name="event_id" value="0"', $duplicate);

        $_GET = [ParishPortal::VIEW => 'edit', 'event' => '99'];
        self::assertStringContainsString('not one of your parish events', $this->portal()->render());
    }

    public function testAnEditBecomesAPendingChangeAndIsNotPublished(): void
    {
        $_POST = ['event_id' => '5', 'title' => 'Fixture retreat (new time)', 'event_time' => '10:00'] + $this->post(ParishPortal::SUBMIT_ACTION);

        self::assertStringContainsString('adct_pi_portal_done=change', $this->redirected(fn () => $this->portal()->handleSubmit()));
        [$submission] = $this->portal->submitted;
        self::assertSame('update', $submission['kind']);
        self::assertSame(5, $submission['event_id']);
        self::assertSame('office@example.test', $submission['email']);
        self::assertFalse($submission['instant']);
        self::assertSame('Fixture retreat (new time)', $submission['fields']['title']);
        self::assertTrue($submission['fields']['featured'], 'The stored featured flag is kept, whatever was posted.');
        self::assertContains('title', $submission['details']['changed_fields']);
        self::assertSame([], $this->published->ids);
    }

    public function testAnUnchangedEditSendsNothing(): void
    {
        $_POST = ['event_id' => '5'] + $this->post(ParishPortal::SUBMIT_ACTION);

        self::assertStringContainsString('adct_pi_portal_done=unchanged', $this->redirected(fn () => $this->portal()->handleSubmit()));
        self::assertSame([], $this->portal->submitted);
    }

    public function testAVerifiedContactsChangePublishesWhenTheAuthorityAllowsIt(): void
    {
        $_POST = ['event_id' => '5', 'title' => 'Fixture retreat (moved)'] + $this->post(ParishPortal::SUBMIT_ACTION);
        $contacts = [['parish_id' => 4, 'email' => 'office@example.test', 'trust' => 'verified']];

        $location = $this->redirected(fn () => $this->portal(new VerifiedContactPublicationAuthority(), $contacts)->handleSubmit());

        self::assertStringContainsString('adct_pi_portal_done=published', $location);
        self::assertTrue($this->portal->submitted[0]['instant']);
        self::assertSame([42], $this->published->ids);
    }

    public function testANewEventGoesToApprovalEvenForAVerifiedContact(): void
    {
        $_POST = ['title' => 'Fixture fete'] + $this->post(ParishPortal::SUBMIT_ACTION);
        $contacts = [['parish_id' => 4, 'email' => 'office@example.test', 'trust' => 'verified']];

        $location = $this->redirected(fn () => $this->portal(new VerifiedContactPublicationAuthority(), $contacts)->handleSubmit());

        self::assertStringContainsString('adct_pi_portal_done=submitted', $location);
        self::assertSame('new', $this->portal->submitted[0]['kind']);
        self::assertNull($this->portal->submitted[0]['event_id']);
        self::assertFalse($this->portal->submitted[0]['instant']);
        self::assertSame([], $this->published->ids);
    }

    public function testPostedIdsOutsideTheContactsParishesAreRefused(): void
    {
        $_POST = ['event_id' => '99'] + $this->post(ParishPortal::SUBMIT_ACTION);
        self::assertSame(404, $this->stopStatus(fn () => $this->portal()->handleSubmit()));

        $_POST = ['parish_id' => '9'] + $this->post(ParishPortal::SUBMIT_ACTION);
        $form = $this->echoed(fn () => $this->portal()->handleSubmit());
        self::assertStringContainsString('Choose one of your parishes.', $form);

        $_POST = ['venue_id' => '12'] + $this->post(ParishPortal::SUBMIT_ACTION);
        $form = $this->echoed(fn () => $this->portal()->handleSubmit());
        self::assertStringContainsString('That venue does not belong to the parish you chose.', $form);
        self::assertSame([], $this->portal->submitted);
    }

    public function testAMissingOrWrongNonceIsRefused(): void
    {
        $_POST = self::FORM + [ParishPortal::NONCE => 'nonce-for-' . ParishPortal::CANCEL_ACTION];
        self::assertSame(403, $this->stopStatus(fn () => $this->portal()->handleSubmit()));

        $_POST = ['event_id' => '5'];
        self::assertSame(403, $this->stopStatus(fn () => $this->portal()->handleCancel()));
        self::assertSame([], $this->portal->submitted);
    }

    public function testCancelAsksForACancellationThatApprovalDecides(): void
    {
        $_GET = [ParishPortal::VIEW => 'cancel', 'event' => '5'];
        $form = $this->portal()->render();
        self::assertStringContainsString('Cancel &quot;Fixture retreat&quot;', $form);
        self::assertStringContainsString('value="nonce-for-' . ParishPortal::CANCEL_ACTION . '"', $form);

        $_POST = ['event_id' => '5', 'reason' => 'Priest away', ParishPortal::NONCE => 'nonce-for-' . ParishPortal::CANCEL_ACTION];
        self::assertStringContainsString('adct_pi_portal_done=cancel', $this->redirected(fn () => $this->portal()->handleCancel()));
        [$submission] = $this->portal->submitted;
        self::assertSame('cancellation', $submission['kind']);
        self::assertSame(5, $submission['event_id']);
        self::assertSame('cancelled', $submission['fields']['status_flag']);
        self::assertSame('Priest away', $submission['details']['reason']);
        self::assertSame([], $this->published->ids);

        $this->portal->events[5]['fields']['status_flag'] = 'cancelled';
        self::assertSame(409, $this->stopStatus(fn () => $this->portal()->handleCancel()));
    }

    public function testSubmissionsAreRateLimitedAndASecondPendingChangeIsAConflict(): void
    {
        $_POST = ['title' => 'Fixture fete'] + $this->post(ParishPortal::SUBMIT_ACTION);
        $this->limits->allowed = false;
        self::assertSame(429, $this->stopStatus(fn () => $this->portal()->handleSubmit()));
        self::assertSame([], $this->portal->submitted);

        $this->limits->allowed = true;
        $this->portal->refusal = new DomainException('A change to this event is already waiting for approval.');
        $_POST = ['event_id' => '5', 'title' => 'Another change'] + $this->post(ParishPortal::SUBMIT_ACTION);
        self::assertSame(409, $this->stopStatus(fn () => $this->portal()->handleSubmit()));
    }

    /** Approvers see what a portal candidate asks for and who sent it (plain text; the queues escape it). */
    public function testTheQueuesDescribeAPortalChange(): void
    {
        self::assertSame(
            'A cancellation of published event #5; approving it marks the event cancelled. Sent from My events by office@example.test.',
            CandidateReview::kindSentence(['match_kind' => 'cancellation', 'match_event_id' => '5', 'source' => 'portal', 'confirmed_by' => 'office@example.test'])
        );
        self::assertSame('A change to published event #5.', CandidateReview::kindSentence(['match_kind' => 'update', 'match_event_id' => 5]));
        self::assertNull(CandidateReview::kindSentence(['match_kind' => 'new', 'source' => 'email']));
    }

    /** ADR 0037: a poster goes with a new event only; an edit goes live unseen, so it takes none. */
    public function testOnlyTheNewEventFormOffersAPoster(): void
    {
        $posters = new PortalPosterFake();
        foreach (['new' => true, 'duplicate' => true, 'edit' => false] as $view => $offered) {
            $_GET = [ParishPortal::VIEW => $view, 'event' => '5'];
            $html = $this->portal(posters: $posters)->render();
            self::assertSame($offered, str_contains($html, 'type="file" name="poster"'), $view);
            self::assertSame($offered, str_contains($html, 'enctype="multipart/form-data"'), $view);
        }

        $posters->result = PortalPosterFake::poster();
        $_POST = ['event_id' => '5', 'title' => 'Fixture retreat (moved)'] + $this->post(ParishPortal::SUBMIT_ACTION);
        $this->redirected(fn () => $this->portal(posters: $posters)->handleSubmit());
        self::assertNull($this->portal->submitted[0]['poster'], 'A poster posted with an edit is ignored.');
        self::assertSame([], $posters->stored);
    }

    public function testANewEventIsSavedWithItsPoster(): void
    {
        $posters = new PortalPosterFake();
        $posters->result = PortalPosterFake::poster();
        $_POST = $this->post(ParishPortal::SUBMIT_ACTION);

        self::assertStringContainsString('adct_pi_portal_done=submitted', $this->redirected(fn () => $this->portal(posters: $posters)->handleSubmit()));
        self::assertSame(['storage_path' => 'stored-1'], $this->portal->submitted[0]['poster']);
        self::assertSame([], $posters->discarded);
    }

    public function testABadPosterOrABadFormStoresNoFile(): void
    {
        $posters = new PortalPosterFake();
        $posters->result = 'The poster must be a picture.';
        $_POST = $this->post(ParishPortal::SUBMIT_ACTION);
        $form = $this->echoed(fn () => $this->portal(posters: $posters)->handleSubmit());
        self::assertStringContainsString('The poster must be a picture.', $form);
        self::assertStringContainsString('value="Fixture retreat"', $form, 'What was typed is kept.');

        $posters->result = PortalPosterFake::poster();
        $_POST = ['event_date' => 'someday'] + $_POST;
        self::assertStringContainsString('Please choose the poster again', $this->echoed(fn () => $this->portal(posters: $posters)->handleSubmit()));

        $_POST = $this->post(ParishPortal::SUBMIT_ACTION);
        $this->limits->allowed = false;
        self::assertSame(429, $this->stopStatus(fn () => $this->portal(posters: $posters)->handleSubmit()));
        self::assertSame([], $posters->stored);
        self::assertSame([], $this->portal->submitted);
    }

    public function testAPosterIsRemovedAgainWhenTheEventCannotBeSaved(): void
    {
        $posters = new PortalPosterFake();
        $posters->result = PortalPosterFake::poster();
        $this->portal->refusal = new \RuntimeException('down');
        $_POST = $this->post(ParishPortal::SUBMIT_ACTION);

        self::assertSame(500, $this->stopStatus(fn () => $this->portal(posters: $posters)->handleSubmit()));
        self::assertSame(['stored-1'], $posters->discarded);
    }

    /** PHP hands over no fields at all when the request is over post_max_size. */
    public function testARequestTooLargeForTheServerSaysSo(): void
    {
        $_SERVER['CONTENT_LENGTH'] = '99000000';
        try {
            self::assertSame(413, $this->stopStatus(fn () => $this->portal(posters: new PortalPosterFake())->handleSubmit()));
        } finally {
            unset($_SERVER['CONTENT_LENGTH']);
        }
    }

    /** Found in a trial: arriving from another page made every link on My events point at that page. */
    public function testLinksPointAtTheShownPageAndACorrectedFormReturnsToIt(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        try {
            $_GET = [ParishPortal::VIEW => 'new'];
            // The double's default for "the current page" has no query; its referrer is another view.
            self::assertStringContainsString('name="adct_pi_return" value="https://example.test/my-events/"', $this->portal()->render());

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['adct_pi_return' => '/parish/events/'] + $this->post(ParishPortal::SUBMIT_ACTION);
            self::assertStringContainsString('/parish/events/?adct_pi_portal_done=submitted', $this->redirected(fn () => $this->portal()->handleSubmit()));
            foreach (['//evil.test/', 'https://evil.test/'] as $elsewhere) {
                $_POST['adct_pi_return'] = $elsewhere;
                self::assertStringNotContainsString('evil', $this->redirected(fn () => $this->portal()->handleSubmit()));
            }
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
        }
        self::assertFalse(CandidateEditForm::isLocalPath('/\\evil.test'), 'Browsers read a backslash as a slash.');
    }

    /** The clock reads 1 October 2026. Most likely a typing slip, such as last year's date. */
    public function testANewOneOffEventInThePastIsSentBack(): void
    {
        $_POST = ['event_date' => '30/09/2026'] + $this->post(ParishPortal::SUBMIT_ACTION);
        self::assertStringContainsString('That date has already passed.', $this->echoed(fn () => $this->portal()->handleSubmit()));
        self::assertSame([], $this->portal->submitted);

        foreach ([['event_date' => '01/10/2026'], ['event_date' => '30/09/2026', 'event_end_date' => '02/10/2026', 'event_end_time' => '10:00'],
            ['event_date' => '30/09/2026', 'recurrence_preset' => 'weekly', 'recurrence_weekday' => 'WE']] as $form) {
            $_POST = $form + $this->post(ParishPortal::SUBMIT_ACTION);
            self::assertStringContainsString('done=submitted', $this->redirected(fn () => $this->portal()->handleSubmit()));
        }
    }

    public function testTheShortcodeAndBlockAreRegistered(): void
    {
        $this->portal()->register();

        self::assertArrayHasKey(ParishPortal::SHORTCODE, $GLOBALS['adct_portal_shortcodes']);
        self::assertArrayHasKey(ParishPortal::BLOCK, $GLOBALS['adct_test_blocks'] ?? []);
    }

    /**
     * @param list<array<string, mixed>> $contacts
     */
    private function portal(?PublicationAuthorityInterface $authority = null, array $contacts = [], ?PosterUpload $posters = null): ParishPortal
    {
        $clock = new PortalTestClock();
        $authority ??= new ReviewRequiredPublicationAuthority();
        $mailer = new class implements MailerInterface {
            public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
            {
                throw new \LogicException('The portal sends no mail.');
            }
        };
        $limiter = new ActionTokenRateLimiter($this->limits, $clock, str_repeat('k', 32));

        return new ParishPortal(
            $this->portal,
            new CandidateEditValidator(),
            $limiter,
            new CandidatePublisher($this->published, new EventValidator(new DateTimeZone('Africa/Johannesburg')), $authority),
            $authority,
            new PortalContacts($contacts),
            new MagicLinkLoginRequestPage(new ActionTokenService(new ActionTokenStore(new PortalRecordingDatabase()), $clock), $limiter, $mailer),
            $posters,
            $clock
        );
    }

    /** @return array<string, string> */
    private function post(string $action): array
    {
        return self::FORM + [ParishPortal::NONCE => 'nonce-for-' . $action];
    }

    private function stopStatus(callable $handler): int
    {
        ob_start();
        try {
            $handler();
        } catch (\AdctTestWpDie $stop) {
            return $stop->status;
        } finally {
            ob_end_clean();
        }
        self::fail('The handler did not stop.');
    }

    private function redirected(callable $handler): string
    {
        try {
            $handler();
        } catch (\FrontQueueRedirected $redirect) {
            return $redirect->getMessage();
        }
        self::fail('The handler did not redirect.');
    }

    private function echoed(callable $handler): string
    {
        ob_start();
        $handler();

        return (string) ob_get_clean();
    }
}

/** The portal's data, held in memory and scoped the way the real repository scopes it. */
final class PortalFake extends PortalRepository
{
    /** @var array<int, string> */
    public array $parishes = [4 => 'Fixture Parish'];
    /** @var array<int, array<string, mixed>> */
    public array $events = [];
    /** @var list<array<string, mixed>> */
    public array $rows = [];
    /** @var list<array<string, mixed>> */
    public array $waiting = [];
    /** @var list<list<int>> */
    public array $scopes = [];
    /** @var list<array<string, mixed>> */
    public array $submitted = [];
    public ?\Throwable $refusal = null;

    public function __construct()
    {
    }

    public function parishesFor(int $userId, string $email): array
    {
        return $userId === 7 && $email === 'office@example.test' ? $this->parishes : [];
    }

    public function events(array $parishIds, int $limit = 50): array
    {
        $this->scopes[] = $parishIds;

        return $this->rows;
    }

    public function pending(array $parishIds, int $limit = 50): array
    {
        return $this->waiting;
    }

    public function event(int $eventId, array $parishIds): ?array
    {
        $event = $this->events[$eventId] ?? null;

        return $event !== null && in_array($event['parish_id'], $parishIds, true) ? $event : null;
    }

    public function venueIn(int $venueId, int $parishId): bool
    {
        return false;
    }

    public function submit(int $parishId, array $fields, array $recurrence, string $kind, ?int $eventId, string $email, bool $contactChange = false, array $details = [], ?array $poster = null): int
    {
        if ($this->refusal !== null) {
            throw $this->refusal;
        }
        $this->submitted[] = ['parish_id' => $parishId, 'fields' => $fields, 'kind' => $kind, 'event_id' => $eventId, 'email' => $email, 'instant' => $contactChange, 'details' => $details, 'poster' => $poster];

        return 42;
    }
}

final class PortalPosterFake extends PosterUpload
{
    public PreparedEmailAttachment|string|null $result = null;
    /** @var list<string> */
    public array $stored = [];
    /** @var list<string> */
    public array $discarded = [];

    public function __construct()
    {
    }

    public static function poster(): PreparedEmailAttachment
    {
        return new PreparedEmailAttachment('poster.png', 'image/png', 3, str_repeat('a', 64), 'pending', 'png', 'png');
    }

    public function maxBytes(): int
    {
        return 5 * 1024 * 1024;
    }

    public function read(): PreparedEmailAttachment|string|null
    {
        return $this->result;
    }

    public function store(PreparedEmailAttachment $poster): array
    {
        $this->stored[] = 'stored-' . (count($this->stored) + 1);

        return ['storage_path' => end($this->stored)];
    }

    public function discard(array $row): void
    {
        $this->discarded[] = $row['storage_path'];
    }
}

final class PortalContacts extends ParishContactRepository
{
    /** @param list<array<string, mixed>> $rows */
    public function __construct(private array $rows)
    {
        parent::__construct(new DatabaseConnection());
    }

    public function findByEmail(string $email): array
    {
        return $this->rows;
    }
}

final class PortalPublicationStore extends PublicationStore
{
    /** @var list<int> */
    public array $ids = [];

    public function __construct()
    {
    }

    public function publish(int $candidateId, callable $prepare): int
    {
        $this->ids[] = $candidateId;

        return 5;
    }
}

final class PortalLimitStore extends ActionTokenRateLimitStore
{
    public bool $allowed = true;

    public function __construct()
    {
    }

    public function consume(string $scopeHash, DateTimeImmutable $windowStart, int $limit): bool
    {
        return $this->allowed;
    }
}
