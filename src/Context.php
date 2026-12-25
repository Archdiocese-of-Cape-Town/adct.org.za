<?php

namespace ADCT\ParishIntake;

use Closure;
use DateTimeZone;

/**
 * The composition root: every service, built at most once per request and only on first use.
 * Class names are relative to this namespace, so `Directory\ParishRepository` is the Directory feature's.
 *
 * No getter may call an unguarded WordPress function unless its service needs one: the release check
 * and PluginBootWithoutWordPressTest build every other public zero-argument getter under plain PHP.
 */
final class Context
{
    /** The getters that need plugins_url() or $wpdb, so only a hook builds them. Add one only if it truly needs WordPress. */
    public const NEEDS_WORDPRESS = [
        'ocrControl',
        'actionTokenEndpoint',
        'reviewQueue',
        'reviewQueuePage',
        'frontEndApprovalQueue',
        'confirmationResendService',
    ];

    /** @var array<string, object> One service per getter name. */
    private array $services = [];

    public function __construct(private readonly string $pluginFile)
    {
    }

    // Infrastructure.
    public function clock(): Core\Support\SystemClock { return $this->services[__FUNCTION__] ??= new Core\Support\SystemClock(); }
    public function database(): Infra\Database\DatabaseConnection { return $this->services[__FUNCTION__] ??= new Infra\Database\DatabaseConnection(); }
    public function schema(): Infra\Database\Schema { return $this->services[__FUNCTION__] ??= new Infra\Database\Schema(); }
    public function schemaInstaller(): Infra\Database\SchemaInstaller { return $this->services[__FUNCTION__] ??= new Infra\Database\SchemaInstaller($this->database()); }
    public function roleInstaller(): Infra\Auth\RoleInstaller { return $this->services[__FUNCTION__] ??= new Infra\Auth\RoleInstaller(); }
    public function httpClient(): Infra\Http\HttpClient { return $this->services[__FUNCTION__] ??= new Infra\Http\HttpClient(); }
    public function secrets(): Infra\Settings\Secrets { return $this->services[__FUNCTION__] ??= new Infra\Settings\Secrets(); }
    public function storage(): Infra\Storage\PrivateStorage { return $this->services[__FUNCTION__] ??= new Infra\Storage\PrivateStorage(); }
    public function rateLimitStore(): Infra\Tokens\ActionTokenRateLimitStore { return $this->services[__FUNCTION__] ??= new Infra\Tokens\ActionTokenRateLimitStore($this->database()); }
    public function providerUsage(): Infra\Http\ProviderUsage { return $this->services[__FUNCTION__] ??= new Infra\Http\ProviderUsage($this->database(), $this->clock()); }
    public function rruleValidator(): Core\Events\RRuleValidator { return $this->services[__FUNCTION__] ??= new Core\Events\RRuleValidator(); }
    public function eventValidator(): Core\Events\EventValidator { return $this->services[__FUNCTION__] ??= new Core\Events\EventValidator($this->timezone(), $this->rruleValidator()); }
    public function eventTypeKeywords(): Publish\Events\EventTypeKeywords { return $this->services[__FUNCTION__] ??= new Publish\Events\EventTypeKeywords(); }

    /** The site timezone, or Johannesburg when WordPress is not loaded. */
    public function timezone(): DateTimeZone
    {
        return $this->services[__FUNCTION__] ??= function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('Africa/Johannesburg');
    }

    /** plugins_url() is why this is only built on first use. */
    public function ocrControl(): Review\Attachments\OcrControl
    {
        return $this->services[__FUNCTION__] ??= new Review\Attachments\OcrControl(
            plugins_url('assets/ocr.js', $this->pluginFile),
            plugins_url('assets/ocr.css', $this->pluginFile),
            plugins_url('assets/ocr-settings.js', $this->pluginFile)
        );
    }

    // Repositories.
    public function directoryVersions(): Directory\DirectoryVersion { return $this->services[__FUNCTION__] ??= new Directory\DirectoryVersion($this->database()); }
    public function parishes(): Directory\ParishRepository { return $this->services[__FUNCTION__] ??= new Directory\ParishRepository($this->database(), $this->directoryVersions()); }
    public function deaneries(): Directory\DeaneryRepository { return $this->services[__FUNCTION__] ??= new Directory\DeaneryRepository($this->database()); }
    public function approvers(): Directory\DeaneryApproverRepository { return $this->services[__FUNCTION__] ??= new Directory\DeaneryApproverRepository($this->database()); }
    public function contacts(): Directory\ParishContactRepository { return $this->services[__FUNCTION__] ??= new Directory\ParishContactRepository($this->database(), $this->directoryVersions()); }
    public function venues(): Directory\VenueRepository { return $this->services[__FUNCTION__] ??= new Directory\VenueRepository($this->database(), $this->directoryVersions()); }
    public function sources(): Intake\SourceRepository { return $this->services[__FUNCTION__] ??= new Intake\SourceRepository($this->database(), $this->clock()); }
    public function mailboxes(): Intake\MailboxRepository { return $this->services[__FUNCTION__] ??= new Intake\MailboxRepository($this->database()); }
    public function inboundMessages(): Intake\InboundMessageRepository { return $this->services[__FUNCTION__] ??= new Intake\InboundMessageRepository($this->database()); }
    public function attachments(): Intake\AttachmentRepository { return $this->services[__FUNCTION__] ??= new Intake\AttachmentRepository($this->database()); }
    public function candidates(): Intake\EventCandidateRepository { return $this->services[__FUNCTION__] ??= new Intake\EventCandidateRepository($this->database()); }
    public function processedMailboxMessages(): Intake\ProcessedMailboxMessageStore { return $this->services[__FUNCTION__] ??= new Intake\ProcessedMailboxMessageStore($this->database()); }
    public function posterImages(): Review\Attachments\PosterImages { return $this->services[__FUNCTION__] ??= new Review\Attachments\PosterImages($this->attachments(), $this->candidates()); }
    public function sourceHealth(): Intake\SourceHealthRecorder { return $this->services[__FUNCTION__] ??= new Intake\SourceHealthRecorder($this->mailboxes(), $this->clock()); }

    public function occurrences(): Publish\Events\Occurrences
    {
        return $this->services[__FUNCTION__] ??= new Publish\Events\Occurrences(
            $this->database(),
            new Core\Events\OccurrenceExpander($this->timezone(), $this->rruleValidator()),
            $this->clock(),
            function (): void {
                $this->publicEventListing()->invalidate();
            }
        );
    }

    public function inboundMessageStore(): Intake\InboundMessageStore
    {
        return $this->services[__FUNCTION__] ??= new Intake\InboundMessageStore(
            $this->database(),
            $this->inboundMessages(),
            $this->attachments(),
            Ops\RetentionSettings::current(...)
        );
    }

    public function directorySnapshots(): Directory\DirectorySnapshots
    {
        return $this->services[__FUNCTION__] ??= Directory\DirectorySnapshots::fromRepositories(
            $this->directoryVersions(),
            $this->parishes(),
            $this->venues(),
            $this->contacts()
        );
    }

    // Audit.
    public function auditLog(): Infra\Audit\AuditLogRepository { return $this->services[__FUNCTION__] ??= new Infra\Audit\AuditLogRepository($this->database(), $this->clock()); }
    /** One resolver for every screen that writes a row, so they agree on the actor. */
    public function actorResolver(): Infra\Audit\ActorResolver { return $this->services[__FUNCTION__] ??= new Infra\Audit\ActorResolver(); }
    /** One panel for the parish, event and candidate screens (#58). */
    public function subjectAuditPanel(): Ops\SubjectAuditPanel { return $this->services[__FUNCTION__] ??= new Ops\SubjectAuditPanel($this->auditLog(), $this->clock(), $this->timezone()); }
    public function auditLogPage(): Ops\AuditLogPage { return $this->services[__FUNCTION__] ??= new Ops\AuditLogPage($this->auditLog(), $this->clock(), new DateTimeZone('Africa/Johannesburg')); }

    // Intake: parsing, mailboxes and inbound processing.
    public function pipelineFactory(): Core\Parsing\PipelineFactory { return $this->services[__FUNCTION__] ??= new Core\Parsing\PipelineFactory($this->clock(), $this->directorySnapshots(), $this->eventTypeKeywords()); }
    public function attachmentImageEndpoint(): Review\Attachments\AttachmentImageEndpoint { return $this->services[__FUNCTION__] ??= new Review\Attachments\AttachmentImageEndpoint($this->posterImages(), $this->storage()); }
    /** One AI time budget per request, restarted by the processing job at the start of each run. */
    public function aiTimeBudget(): Core\Parsing\Ai\AiTimeBudget { return $this->services[__FUNCTION__] ??= new Core\Parsing\Ai\AiTimeBudget(); }
    public function contactService(): Directory\ContactService { return $this->services[__FUNCTION__] ??= new Directory\ContactService($this->contacts(), $this->clock(), $this->auditLog(), $this->actorResolver()); }

    public function parserPage(): Ops\ParserPage
    {
        return $this->services[__FUNCTION__] ??= new Ops\ParserPage(
            $this->schema(),
            $this->pipelineFactory(),
            new Ops\StaticReportGenerator($this->schema()),
            $this->httpClient(),
            new Infra\Http\CallGate($this->rateLimitStore(), $this->clock(), Infra\Http\CallGate::AI, 50, $this->providerUsage()),
            $this->secrets(),
            $this->attachments(),
            $this->attachmentImageEndpoint(),
            $this->pluginFile,
            $this->auditLog(),
            $this->actorResolver(),
            $this->aiTimeBudget()
        );
    }

    public function mailboxesPage(): Intake\Admin\MailboxesPage
    {
        return $this->services[__FUNCTION__] ??= new Intake\Admin\MailboxesPage(
            $this->mailboxes(),
            $this->inboundMessages(),
            $this->sources(),
            new Intake\MailboxSettingsValidator(),
            new Intake\MailboxConnectionTestService(
                $this->sourceHealth(),
                static fn (Intake\Imap\MailboxConnectionConfig $config): Intake\Imap\MailboxInterface => Intake\Imap\ImapClients::open($config)
            ),
            $this->secrets(),
            $this->clock()
        );
    }

    /** Resolves a mailbox's IMAP password; shared by polling and retention. */
    private function mailboxPassword(): Closure
    {
        return $this->services[__FUNCTION__] ??= fn (Intake\MailboxSettings $settings): string => $this->secrets()
            ->resolveMailboxPassword($settings->secretScope(), $settings->accountFingerprint());
    }

    /** Opens a mailbox from its settings; shared by polling and retention. */
    private function mailboxFactory(): Closure
    {
        return $this->services[__FUNCTION__] ??= static fn (Intake\MailboxSettings $settings, string $password): Intake\Imap\MailboxInterface => Intake\Imap\ImapClients::open(
            new Intake\Imap\MailboxConnectionConfig(
                host: $settings->host,
                port: $settings->port,
                encryption: $settings->encryption,
                username: $settings->username,
                password: $password,
                folders: ['inbox' => $settings->inboxFolder, 'processed' => $settings->processedFolder],
                maxMessageSizeBytes: $settings->maxMessageSizeBytes
            )
        );
    }

    public function mailboxPollingJob(): Intake\MailboxPollingJob
    {
        return $this->services[__FUNCTION__] ??= new Intake\MailboxPollingJob(
            $this->mailboxes(),
            $this->inboundMessageStore(),
            $this->processedMailboxMessages(),
            $this->storage(),
            $this->sourceHealth(),
            new Core\Ingestion\RawMessageInspector(self::authenticationResultsParser()),
            new Core\Ingestion\AttachmentStoragePolicy(),
            new Core\Ingestion\MessageContentHasher(),
            $this->clock(),
            $this->mailboxPassword(),
            $this->mailboxFactory()
        );
    }

    public function inboundProcessingJob(): Intake\InboundMessageProcessingJob
    {
        return $this->services[__FUNCTION__] ??= new Intake\InboundMessageProcessingJob(
            $this->inboundMessageStore(),
            $this->storage(),
            new Core\Ingestion\MimeMessageParser(),
            fn () => $this->parserPage()->createConfiguredPipeline(function_exists('wp_doing_cron') && wp_doing_cron()),
            new Intake\EventCandidateStore($this->candidates()),
            $this->directorySnapshots(),
            $this->clock(),
            new Directory\SenderLearningService($this->contactService(), new Core\Directory\SenderParishSuggester($this->directorySnapshots())),
            pdfTextEnrichment: new Intake\Pdf\PdfTextEnrichmentService(
                new Intake\Pdf\AttachmentExtractionStore($this->attachments(), $this->clock()),
                new Intake\Pdf\PrinsFrankPdfTextExtractor(),
                $this->storage()
            ),
            // Opt-in, and built per message so a changed setting or key applies at once; null means off.
            ocrTextEnrichment: new Intake\Ocr\OcrTextEnrichmentService(
                new Intake\Ocr\ImageExtractionStore($this->attachments(), $this->clock()),
                function (): ?Intake\Ocr\OcrSpaceProvider {
                    $settings = Intake\Ocr\OcrSettings::current();

                    return ! $settings->isEnabled() ? null : new Intake\Ocr\OcrSpaceProvider(
                        $this->secrets()->resolve(Infra\Settings\Secrets::OCR_API_KEY),
                        $this->httpClient(),
                        new Infra\Http\CallGate($this->rateLimitStore(), $this->clock(), Infra\Http\CallGate::OCR, $settings->dailyCallLimit(), $this->providerUsage())
                    );
                },
                $this->storage()
            ),
            aiTimeBudget: $this->aiTimeBudget(),
            replies: $this->replyWithChanges(),
            activity: $this->parishActivity()
        );
    }

    /**
     * E11 / ADR 0031: calendar (ICS) and PDF sources, polled into the review queue. E13 / ADR 0033: web feeds
     * (RSS/Atom) ask the parish "found on X, publish?"; Facebook and WhatsApp adapters are registered, disabled.
     */
    public function feedPoller(): Intake\Feeds\FeedPoller
    {
        if (isset($this->services[__FUNCTION__])) {
            return $this->services[__FUNCTION__];
        }
        $store = new Intake\Feeds\FeedStore($this->database(), $this->auditLog());
        $candidates = new Intake\EventCandidateStore($this->candidates());
        $pipeline = fn () => $this->parserPage()->createConfiguredPipeline(function_exists('wp_doing_cron') && wp_doing_cron());

        return $this->services[__FUNCTION__] = new Intake\Feeds\FeedPoller(
            $this->httpClient(),
            $this->sources(),
            $store,
            new Intake\Feeds\IcsFeedParser($this->timezone(), $this->rruleValidator()),
            new Intake\Pdf\PrinsFrankPdfTextExtractor(),
            $candidates,
            $pipeline,
            $this->publicationAuthority(),
            function (int $candidateId): void {
                $this->candidatePublisher()->publish($candidateId);
            },
            $this->clock(),
            new Intake\Feeds\RssSync(
                new Intake\Feeds\RssFeedReader(),
                $store,
                $candidates,
                $pipeline,
                new Confirm\FoundOnEmail($this->actionTokenService()),
                $this->mailer(),
                $this->clock()
            ),
            [new Intake\Feeds\FacebookPageAdapter(), new Intake\Feeds\WhatsAppCloudAdapter()]
        );
    }

    public function inboundMessagesPage(): Intake\Admin\InboundMessagesPage
    {
        return $this->services[__FUNCTION__] ??= new Intake\Admin\InboundMessagesPage(
            $this->inboundMessages(),
            $this->inboundMessageStore(),
            $this->inboundProcessingJob(),
            $this->jobRunner(),
            $this->clock()
        );
    }

    // Directory.
    public function approvalRoutes(): Core\Approval\ApprovalRouteResolver { return $this->services[__FUNCTION__] ??= new Core\Approval\ApprovalRouteResolver(new Directory\ApprovalRouteRepository($this->database())); }
    public function approvalRecipients(): Review\Approval\ApprovalRecipients { return $this->services[__FUNCTION__] ??= new Review\Approval\ApprovalRecipients($this->approvalRoutes()); }
    public function sourcesPage(): Intake\Admin\SourcesPage { return $this->services[__FUNCTION__] ??= new Intake\Admin\SourcesPage($this->sources(), $this->parishes(), $this->auditLog(), $this->actorResolver()); }
    public function deaneriesPage(): Directory\DeaneriesPage { return $this->services[__FUNCTION__] ??= new Directory\DeaneriesPage($this->deaneries(), $this->approvers(), $this->clock()); }
    public function venueAdministration(): Directory\Venues { return $this->services[__FUNCTION__] ??= new Directory\Venues($this->venues(), $this->clock()); }
    public function sendersPage(): Directory\SendersPage { return $this->services[__FUNCTION__] ??= new Directory\SendersPage($this->contacts(), $this->contactService(), $this->parishes()); }

    public function parishesPage(): Directory\ParishesPage
    {
        return $this->services[__FUNCTION__] ??= new Directory\ParishesPage(
            $this->parishes(),
            $this->deaneries(),
            $this->contacts(),
            $this->contactService(),
            new Directory\DirectoryImport($this->parishes(), $this->deaneries(), $this->contactService(), $this->sources(), $this->venueAdministration(), $this->clock()),
            $this->approvalRoutes(),
            $this->venues(),
            $this->venueAdministration(),
            $this->clock(),
            $this->sourcesPage(),
            $this->subjectAuditPanel(),
            new Directory\PortalAccounts($this->contacts(), $this->magicLinkLoginRequestPage(), $this->actionTokenService(), $this->clock()),
            $this->overdueParishesPage()
        );
    }

    // E10 / ADR 0030: when parishes were last heard from, follow-ups and the overdue report.
    public function parishActivity(): Directory\ParishActivity { return $this->services[__FUNCTION__] ??= new Directory\ParishActivity($this->database()); }
    public function followUps(): Directory\FollowUpRepository { return $this->services[__FUNCTION__] ??= new Directory\FollowUpRepository($this->database(), $this->clock()); }

    public function overdueParishesPage(): Ops\OverdueParishesPage
    {
        return $this->services[__FUNCTION__] ??= new Ops\OverdueParishesPage(
            $this->parishes(),
            $this->followUps(),
            $this->auditLog(),
            $this->actorResolver(),
            $this->clock(),
            Directory\ParishReminderSettings::fromOptions(...)
        );
    }

    // Publish: events, occurrences and the publisher.
    public function eventPostType(): Publish\Events\EventPostType { return $this->services[__FUNCTION__] ??= new Publish\Events\EventPostType(); }
    public function listingGeneration(): Publish\Events\EventListingGeneration { return $this->services[__FUNCTION__] ??= new Publish\Events\EventListingGeneration(); }
    /** ADR 0008 point 4: the read-only before/after summary on the event screen. */
    public function changeHistoryBox(): Publish\ChangeHistoryBox { return $this->services[__FUNCTION__] ??= new Publish\ChangeHistoryBox($this->database()); }
    public function eventOccurrenceHooks(): Publish\Events\EventOccurrenceHooks { return $this->services[__FUNCTION__] ??= new Publish\Events\EventOccurrenceHooks($this->occurrences(), $this->clock(), $this->timezone()); }

    /** Issue #172: the one place a media-library copy of source material is made. Deliberately not given to the publisher. */
    public function sourceMaterialStore(): Publish\SourceMaterialStore
    {
        return $this->services[__FUNCTION__] ??= new Publish\SourceMaterialStore($this->attachments(), $this->storage(), new Infra\Audit\ActorResolver(), $this->auditLog());
    }

    public function eventEditor(): Publish\Events\EventEditor
    {
        return $this->services[__FUNCTION__] ??= new Publish\Events\EventEditor(
            $this->parishes(),
            $this->venues(),
            $this->eventValidator(),
            new Core\Events\RRulePresetMapper($this->rruleValidator()),
            $this->timezone(),
            $this->clock(),
            $this->subjectAuditPanel(),
            $this->sourceMaterialStore(),
            $this->attachments(),
            $this->posterImages()
        );
    }

    public function candidatePublisher(): Publish\CandidatePublisher
    {
        return $this->services[__FUNCTION__] ??= new Publish\CandidatePublisher(
            $this->publicationStore(),
            $this->eventValidator(),
            $this->publicationAuthority(),
            $this->contacts(),
            $this->sources(),
            fn (int $candidateId, int $eventId) => $this->uploadedPosterPublisher()->publish($candidateId, $eventId)
        );
    }

    /** ADR 0037: the poster uploaded with a new My events submission, and nothing else, goes live with its approval. */
    public function uploadedPosterPublisher(): Publish\UploadedPosterPublisher
    {
        return $this->services[__FUNCTION__] ??= new Publish\UploadedPosterPublisher($this->candidates(), $this->attachments(), $this->storage(), $this->auditLog());
    }

    public function publicationStore(): Publish\PublicationStore
    {
        return $this->services[__FUNCTION__] ??= new Publish\PublicationStore(
            $this->database(),
            $this->candidates(),
            $this->occurrences(),
            $this->listingGeneration(),
            $this->clock(),
            $this->timezone(),
            $this->auditLog()
        );
    }

    /** ADR 0023: issue #200 is open, so a verified contact's change still waits for review. One policy for the publisher and the portal. */
    public function publicationAuthority(): Publish\PublicationAuthorityInterface { return $this->services[__FUNCTION__] ??= new Publish\VerifiedContactPublicationAuthority(); }

    // Public: listing, single event page and the ICS feed.
    public function publicIcsFeed(): Public\IcsFeed { return $this->services[__FUNCTION__] ??= new Public\IcsFeed($this->clock(), $this->listingGeneration(), new Core\Events\IcsCalendar()); }

    public function publicEventListing(): Public\EventListing
    {
        return $this->services[__FUNCTION__] ??= new Public\EventListing(
            $this->clock(),
            new DateTimeZone('Africa/Johannesburg'),
            $this->pluginFile,
            $this->listingGeneration(),
            new Core\Events\SuburbResolver(new Public\PlaceCoordinateLookup($this->database()))
        );
    }

    public function publicEventPage(): Public\EventPage
    {
        return $this->services[__FUNCTION__] ??= new Public\EventPage(
            $this->clock(),
            $this->timezone(),
            $this->parishes(),
            $this->venues(),
            $this->occurrences(),
            $this->pluginFile,
            $this->sourceMaterialStore()
        );
    }

    // Review: the wp-admin queue and the deans' front-end queue.
    public function reviewQueuePolicy(): Core\Review\ReviewQueuePolicy { return $this->services[__FUNCTION__] ??= new Core\Review\ReviewQueuePolicy(); }
    public function candidateEditValidator(): Core\Review\CandidateEditValidator { return $this->services[__FUNCTION__] ??= new Core\Review\CandidateEditValidator(); }
    public function reviewerNotificationPreference(): Review\Approval\ReviewerNotificationPreference { return $this->services[__FUNCTION__] ??= new Review\Approval\ReviewerNotificationPreference(); }

    /** The review threshold is its own setting (#43), separate from the AI threshold. */
    public function reviewQueue(): Review\ReviewQueueRepository
    {
        return $this->services[__FUNCTION__] ??= new Review\ReviewQueueRepository(
            $this->database(),
            $this->clock(),
            $this->reviewQueuePolicy(),
            $this->confidenceOption('adct_parish_intake_confidence_threshold', Core\Review\ReviewQueuePolicy::DEFAULT_CONFIDENCE_THRESHOLD)
        );
    }

    public function reviewQueuePage(): Review\ReviewQueuePage
    {
        return $this->services[__FUNCTION__] ??= new Review\ReviewQueuePage(
            $this->reviewQueue(),
            $this->candidatePublisher(),
            $this->reviewQueuePolicy(),
            $this->inboundMessages(),
            $this->attachments(),
            $this->storage(),
            $this->candidateEditValidator(),
            $this->pluginFile,
            $this->ocrControl(),
            $this->attachmentImageEndpoint(),
            // Lazy, so opening the queue does not build the mail stack.
            $this->confirmationResendService(...),
            $this->subjectAuditPanel(),
            $this->sourceMaterialStore()
        );
    }

    /** #72: the same repository and policy, so a dean is scoped like a reviewer. */
    public function frontEndApprovalQueue(): Review\FrontEndApprovalQueue
    {
        return $this->services[__FUNCTION__] ??= new Review\FrontEndApprovalQueue(
            $this->reviewQueue(),
            $this->candidatePublisher(),
            $this->reviewQueuePolicy(),
            $this->candidateEditValidator(),
            new Review\RevertRequest($this->approvalRecipients(), $this->actionTokenService(), $this->mailer(), $this->mailQueueRepository(), $this->clock()),
            $this->posterImages(),
            $this->storage()
        );
    }

    /** E9 / ADR 0028: My events for signed-in parish contacts. */
    public function portalRepository(): Review\Portal\PortalRepository
    {
        return $this->services[__FUNCTION__] ??= new Review\Portal\PortalRepository($this->database(), new Intake\EventCandidateStore($this->candidates()), $this->auditLog(), $this->clock(), $this->parishActivity(), $this->attachments());
    }

    public function parishPortal(): Review\Portal\ParishPortal
    {
        return $this->services[__FUNCTION__] ??= new Review\Portal\ParishPortal(
            $this->portalRepository(),
            $this->candidateEditValidator(),
            $this->actionTokenRateLimiter(),
            $this->candidatePublisher(),
            $this->publicationAuthority(),
            $this->contacts(),
            $this->magicLinkLoginRequestPage(),
            new Review\Portal\PosterUpload($this->storage()),
            $this->clock()
        );
    }

    // Mail.
    public function mailQueueRepository(): Infra\Mail\MailQueueRepository { return $this->services[__FUNCTION__] ??= new Infra\Mail\MailQueueRepository($this->database()); }
    public function mailQueueSenderJob(): Infra\Mail\MailQueueSenderJob { return $this->services[__FUNCTION__] ??= new Infra\Mail\MailQueueSenderJob($this->mailer()); }
    public function outboundMailPage(): Ops\OutboundMailPage { return $this->services[__FUNCTION__] ??= new Ops\OutboundMailPage($this->mailQueueRepository()); }

    /** The capped outbound mail queue; every plugin email goes through it. */
    public function mailer(): Infra\Mail\MailQueue
    {
        return $this->services[__FUNCTION__] ??= new Infra\Mail\MailQueue(
            $this->mailQueueRepository(),
            $this->clock(),
            self::mailHourlyCap(),
            null,
            fn () => $this->mailQueueSenderJob()->runNow($this->jobRunner())
        );
    }

    // Confirm: the submitter's preview email, its resend (#176), and the confirm/deny links.
    public function confirmationComposer(): Confirm\ConfirmationComposer { return $this->services[__FUNCTION__] ??= new Confirm\ConfirmationComposer($this->actionTokenService(), $this->confirmationRenderer()); }

    /** Shared by the preview job and the resend service, so a resend renders the email the parish already has. */
    public function confirmationRenderer(): Confirm\ConfirmationRenderer
    {
        return $this->services[__FUNCTION__] ??= new Confirm\ConfirmationRenderer(
            $this->timezone(),
            $this->confidenceOption('adct_parish_intake_field_confidence_threshold', Core\Parsing\Stages\ConfidenceScoringStage::DEFAULT_FIELD_THRESHOLD)
        );
    }

    public function confirmations(): Confirm\ConfirmationRepository
    {
        return $this->services[__FUNCTION__] ??= new Confirm\ConfirmationRepository(
            $this->database(),
            $this->contacts(),
            $this->storage(),
            new Core\Ingestion\InboundHeaderBlockParser(),
            $this->timezone(),
            $this->reviewQueue(...)
        );
    }

    public function confirmationPreviewJob(): Confirm\ConfirmationPreviewJob
    {
        return $this->services[__FUNCTION__] ??= new Confirm\ConfirmationPreviewJob(
            $this->confirmations(),
            $this->confirmationComposer(),
            $this->mailer(),
            $this->mailQueueRepository(),
            $this->clock()
        );
    }

    /** ADR 0029: a reply to a confirmation email changes that draft and gets a fresh preview. */
    public function replyWithChanges(): Confirm\ReplyWithChanges
    {
        return $this->services[__FUNCTION__] ??= new Confirm\ReplyWithChanges(
            $this->database(),
            $this->mailQueueRepository(),
            $this->confirmations(),
            $this->confirmationComposer(),
            $this->mailer(),
            $this->actionTokenService(),
            $this->auditLog(),
            $this->clock(),
            $this->candidateEditValidator()
        );
    }

    public function confirmationResendService(): Confirm\ConfirmationResendService
    {
        return $this->services[__FUNCTION__] ??= new Confirm\ConfirmationResendService(
            $this->clock(),
            $this->mailer(),
            $this->confirmationComposer(),
            $this->mailQueueRepository(),
            $this->confirmations()
        );
    }

    // Action tokens and their handlers.
    public function actionTokenService(): Infra\Tokens\ActionTokenService { return $this->services[__FUNCTION__] ??= new Infra\Tokens\ActionTokenService(new Infra\Tokens\ActionTokenStore($this->database()), $this->clock()); }
    public function actionTokenRateLimiter(): Infra\Tokens\ActionTokenRateLimiter { return $this->services[__FUNCTION__] ??= new Infra\Tokens\ActionTokenRateLimiter($this->rateLimitStore(), $this->clock()); }

    public function magicLinkLoginRequestPage(): Review\Login\MagicLinkLoginRequestPage
    {
        return $this->services[__FUNCTION__] ??= new Review\Login\MagicLinkLoginRequestPage($this->actionTokenService(), $this->actionTokenRateLimiter(), $this->mailer(), $this->clock());
    }

    /** Every purpose a token can be minted for; ActionTokenPurposeTest reads this block. */
    public function actionTokenHandlers(): Infra\Tokens\ActionTokenHandlerRegistry
    {
        if (isset($this->services[__FUNCTION__])) {
            return $this->services[__FUNCTION__];
        }
        $database = $this->database();
        $clock = $this->clock();
        $recipients = $this->approvalRecipients();
        $handlers = new Infra\Tokens\ActionTokenHandlerRegistry();
        // handler registration begins
        foreach ([Infra\Tokens\ActionTokenPurpose::CONFIRM, Infra\Tokens\ActionTokenPurpose::DENY] as $purpose) {
            $handlers->register(new Confirm\ConfirmationDecisionHandler($purpose, $database, $this->approvalRoutes(), $this->candidatePublisher(), $clock, authority: $this->publicationAuthority()));
        }
        foreach ([Infra\Tokens\ActionTokenPurpose::APPROVE_EVENT, Infra\Tokens\ActionTokenPurpose::REJECT_EVENT] as $purpose) {
            $handlers->register(new Review\Approval\ApprovalDecisionHandler($purpose, $database, $recipients, $this->candidatePublisher(), $this->mailer(), $clock));
        }
        $handlers->register(new Review\Approval\ApprovalEditHandler($database, $recipients, $clock));
        $handlers->register(new Publish\RevertChangeHandler($database, $recipients, $this->mailer(), $clock, $this->occurrences(), $this->listingGeneration(), $this->timezone()));
        // ADR 0008 point 4: a separate token from Revert, so the two cannot be confused.
        $handlers->register(new Publish\UnpublishEventHandler($database, $recipients, $this->mailer(), $clock, $this->occurrences(), $this->listingGeneration(), $this->timezone()));
        // ADR 0007: the magic link that signs a dean in.
        $handlers->register(new Review\Login\LoginHandler());
        // #169: a dean's per-item or digest choice, by emailed link.
        $handlers->register(new Review\Approval\NotifyModeChangeHandler($database, $this->approvers(), $clock));
        // handler registration ends

        return $this->services[__FUNCTION__] = $handlers;
    }

    public function actionTokenEndpoint(): Infra\Tokens\ActionTokenEndpoint
    {
        return $this->services[__FUNCTION__] ??= new Infra\Tokens\ActionTokenEndpoint(
            $this->actionTokenService(),
            $this->actionTokenHandlers(),
            new Infra\Tokens\ActionTokenRenewalService($this->actionTokenService(), $this->actionTokenRateLimiter(), $this->mailer()),
            new Review\Attachments\ActionTokenImageEndpoint($this->actionTokenService(), $this->posterImages(), $this->storage()),
            $this->ocrControl()
        );
    }

    // Ops: jobs, health and help.
    public function jobStateStore(): Infra\Jobs\JobStateStore { return $this->services[__FUNCTION__] ??= new Infra\Jobs\JobStateStore(); }
    public function scheduledJobsPage(): Ops\ScheduledJobsPage { return $this->services[__FUNCTION__] ??= new Ops\ScheduledJobsPage($this->jobScheduler(), $this->jobRunner(), $this->jobStateStore()); }
    public function healthAlerts(): Ops\HealthAlerts { return $this->services[__FUNCTION__] ??= new Ops\HealthAlerts($this->jobScheduler(), $this->jobStateStore(), $this->sources(), $this->mailer(), $this->clock()); }
    public function adminHelp(): Ops\AdminHelp { return $this->services[__FUNCTION__] ??= new Ops\AdminHelp(); }

    public function jobRunner(): Infra\Jobs\JobRunner
    {
        return $this->services[__FUNCTION__] ??= new Infra\Jobs\JobRunner(
            new Infra\Jobs\JobLock($this->database()),
            $this->jobStateStore(),
            $this->clock(),
            Infra\Jobs\JobRunner::DEFAULT_TIME_BUDGET_SECONDS,
            Infra\Jobs\JobRunner::DEFAULT_ITEM_BUDGET,
            Infra\Jobs\JobRunner::DEFAULT_LOCK_TTL_SECONDS
        );
    }

    public function jobScheduler(): Infra\Jobs\JobScheduler
    {
        return $this->services[__FUNCTION__] ??= new Infra\Jobs\JobScheduler(
            [
                new Infra\Jobs\FrameworkHeartbeatJob(),
                $this->mailboxPollingJob(),
                new Intake\Feeds\SourcePollingJob($this->sources(), $this->feedPoller(), $this->sourceHealth(), $this->clock()),
                $this->confirmationPreviewJob(),
                new Confirm\ConfirmationFollowUpJob(
                    $this->database(),
                    $this->confirmations(),
                    $this->confirmationComposer(),
                    $this->mailer(),
                    $this->mailQueueRepository(),
                    $this->actionTokenService(),
                    $this->auditLog(),
                    $this->clock(),
                    Confirm\ConfirmationFollowUpSettings::fromOptions(...)
                ),
                new Review\Approval\ApprovalNoticeJob(
                    $this->database(),
                    $this->approvalRecipients(),
                    $this->actionTokenService(),
                    $this->mailer(),
                    $this->mailQueueRepository(),
                    $this->clock(),
                    $this->approvers(),
                    self::approvalDigestHour()
                ),
                // Settings are read on first use: no constructor may call get_option().
                new Review\Approval\ApprovalReminderJob(
                    $this->database(),
                    $this->approvalRecipients(),
                    $this->actionTokenService(),
                    $this->mailer(),
                    $this->mailQueueRepository(),
                    $this->followUps(),
                    $this->clock(),
                    static fn (): Review\Approval\ApprovalReminderSettings => Review\Approval\ApprovalReminderSettings::fromOptions()
                ),
                new Directory\ParishReminderJob(
                    $this->database(),
                    $this->mailer(),
                    $this->mailQueueRepository(),
                    $this->followUps(),
                    $this->auditLog(),
                    $this->clock(),
                    Directory\ParishReminderSettings::fromOptions(...)
                ),
                // Same digest hour as the approval notice, so "daily" starts once.
                new Publish\ChangeNoticeJob(
                    $this->database(),
                    $this->approvalRecipients(),
                    $this->actionTokenService(),
                    $this->mailer(),
                    $this->mailQueueRepository(),
                    $this->clock(),
                    self::approvalDigestHour()
                ),
                $this->inboundProcessingJob(),
                // The only scheduled retention path.
                new Ops\RetentionCleanupJob(
                    new Ops\RetentionStore($this->database(), $this->storage()),
                    $this->processedMailboxMessages(),
                    $this->mailboxes(),
                    Ops\RetentionSettings::current(...),
                    $this->mailboxPassword(),
                    $this->mailboxFactory(),
                    $this->clock()
                ),
                new Publish\Events\OccurrenceExpansionJob($this->occurrences(), $this->clock(), $this->timezone()),
                $this->mailQueueSenderJob(),
            ],
            $this->jobRunner(),
            $this->jobStateStore(),
            $this->clock()
        );
    }

    public function healthPage(): Ops\HealthPage
    {
        return $this->services[__FUNCTION__] ??= new Ops\HealthPage(
            $this->jobScheduler(),
            $this->jobRunner(),
            $this->jobStateStore(),
            $this->sources(),
            $this->mailboxes(),
            $this->inboundMessages(),
            $this->mailer(),
            $this->deaneries(),
            $this->healthAlerts(),
            $this->clock(),
            $this->reviewQueue(...),
            $this->providerUsage()
        );
    }

    // Settings readers.

    /** A confidence threshold option, or its default when missing or out of range (never silently 0 or 1). */
    private function confidenceOption(string $option, float $default): float
    {
        $value = function_exists('get_option') ? get_option($option, (string) $default) : $default;
        if (is_numeric($value) && (float) $value >= 0.0 && (float) $value <= 1.0) {
            return (float) $value;
        }
        error_log(sprintf('[ADCT Parish Intake] Invalid %s; using %s.', $option, (string) $default));

        return $default;
    }

    /**
     * The parser over the wp-config list of trusted authserv-ids. A malformed constant (a string, a non-list,
     * an invalid id) is logged and means "trust nobody", the safe default, like the other wp-config constants:
     * this is built at plugin load, so throwing would take the whole site down. Built once per request.
     */
    private static function authenticationResultsParser(): Core\Ingestion\AuthenticationResultsParser
    {
        try {
            $ids = defined('ADCT_PI_TRUSTED_AUTHSERV_IDS') ? constant('ADCT_PI_TRUSTED_AUTHSERV_IDS') : [];
            if (! is_array($ids)) {
                throw new \InvalidArgumentException('It must be a list.');
            }

            return new Core\Ingestion\AuthenticationResultsParser($ids);
        } catch (\InvalidArgumentException $failure) {
            error_log('[ADCT Parish Intake] ADCT_PI_TRUSTED_AUTHSERV_IDS must be a list of valid authentication server IDs ('
                . $failure->getMessage() . '); trusting none.');

            return new Core\Ingestion\AuthenticationResultsParser([]);
        }
    }

    private static function mailHourlyCap(): int
    {
        $cap = defined('ADCT_PI_MAIL_HOURLY_CAP') ? constant('ADCT_PI_MAIL_HOURLY_CAP') : Infra\Mail\MailQueue::DEFAULT_HOURLY_CAP;
        if (is_string($cap) && preg_match('/\A\d+\z/D', $cap) === 1) {
            $cap = (int) $cap;
        }
        if (is_int($cap) && $cap >= 1 && $cap <= Infra\Mail\MailQueue::MAX_HOURLY_CAP) {
            return $cap;
        }
        error_log('[ADCT Parish Intake] ADCT_PI_MAIL_HOURLY_CAP must be an integer from 1 to 500; using default 100.');

        return Infra\Mail\MailQueue::DEFAULT_HOURLY_CAP;
    }

    /** Local hour from which daily approval digests may be sent. */
    private static function approvalDigestHour(): int
    {
        if (! defined('ADCT_PI_APPROVAL_DIGEST_HOUR')) {
            return Review\Approval\ApprovalNoticeJob::DEFAULT_DIGEST_HOUR;
        }
        $hour = constant('ADCT_PI_APPROVAL_DIGEST_HOUR');
        if ((is_int($hour) || (is_string($hour) && preg_match('/\A\d+\z/D', $hour) === 1)) && (int) $hour >= 0 && (int) $hour <= 23) {
            return (int) $hour;
        }
        error_log(
            '[ADCT Parish Intake] ADCT_PI_APPROVAL_DIGEST_HOUR must be an integer from 0 to 23;'
            . ' using default ' . Review\Approval\ApprovalNoticeJob::DEFAULT_DIGEST_HOUR . '.'
        );

        return Review\Approval\ApprovalNoticeJob::DEFAULT_DIGEST_HOUR;
    }
}
