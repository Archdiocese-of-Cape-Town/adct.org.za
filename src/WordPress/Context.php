<?php

namespace ADCT\ParishIntake\WordPress;

use ADCT\ParishIntake\Confirm\ConfirmationComposer;
use ADCT\ParishIntake\Confirm\ConfirmationDecisionHandler;
use ADCT\ParishIntake\Confirm\ConfirmationPreviewJob;
use ADCT\ParishIntake\Confirm\ConfirmationRenderer;
use ADCT\ParishIntake\Confirm\ConfirmationRepository;
use ADCT\ParishIntake\Confirm\ConfirmationResendService;
use ADCT\ParishIntake\Review\Approval\ApprovalReminderSettings;
use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
use ADCT\ParishIntake\Core\Directory\ContactService;
use ADCT\ParishIntake\Core\Directory\DeaneryCsvImporter;
use ADCT\ParishIntake\Core\Directory\ParishCsvImporter;
use ADCT\ParishIntake\Core\Directory\SenderLearningService;
use ADCT\ParishIntake\Core\Directory\SenderParishSuggester;
use ADCT\ParishIntake\Core\Directory\VenueAdministrationService;
use ADCT\ParishIntake\Core\Directory\VenueDirectoryImporter;
use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Core\Events\IcsCalendar;
use ADCT\ParishIntake\Core\Events\OccurrenceExpander;
use ADCT\ParishIntake\Core\Events\RRulePresetMapper;
use ADCT\ParishIntake\Core\Events\RRuleValidator;
use ADCT\ParishIntake\Core\Events\SuburbResolver;
use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ingestion\AuthenticationResultsParser;
use ADCT\ParishIntake\Core\Ingestion\InboundHeaderBlockParser;
use ADCT\ParishIntake\Core\Ingestion\MessageContentHasher;
use ADCT\ParishIntake\Core\Ingestion\MimeMessageParser;
use ADCT\ParishIntake\Core\Ingestion\RawMessageInspector;
use ADCT\ParishIntake\Publish\Events\OccurrenceExpansionJob;
use ADCT\ParishIntake\Core\Parsing\Ai\AiTimeBudget;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Core\Parsing\Stages\ConfidenceScoringStage;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\ReviewRequiredPublicationAuthority;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Core\Sources\SourceRegistryService;
use ADCT\ParishIntake\Core\Support\SystemClock;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Auth\RoleInstaller;
use ADCT\ParishIntake\Infra\Jobs\FrameworkHeartbeatJob;
use ADCT\ParishIntake\Infra\Jobs\JobLock;
use ADCT\ParishIntake\Infra\Jobs\JobRunner;
use ADCT\ParishIntake\Infra\Jobs\JobScheduler;
use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
use ADCT\ParishIntake\Infra\Mail\MailQueue;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Mail\MailQueueSenderJob;
use ADCT\ParishIntake\Infra\Settings\Secrets;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenHandlerRegistry;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRenewalService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Intake\Imap\ImapClients;
use ADCT\ParishIntake\Intake\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\InboundMessageProcessingJob;
use ADCT\ParishIntake\Intake\InboundMessageRepository;
use ADCT\ParishIntake\Intake\InboundMessageStore;
use ADCT\ParishIntake\Intake\MailboxConnectionTestService;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Intake\MailboxSettingsValidator;
use ADCT\ParishIntake\Intake\Ocr\ImageExtractionStore;
use ADCT\ParishIntake\Intake\Ocr\OcrCallGate;
use ADCT\ParishIntake\Intake\Ocr\OcrSettings;
use ADCT\ParishIntake\Intake\Ocr\OcrSpaceProvider;
use ADCT\ParishIntake\Intake\Ocr\OcrTextEnrichmentService;
use ADCT\ParishIntake\Intake\Pdf\AttachmentExtractionStore;
use ADCT\ParishIntake\Intake\Pdf\PdfTextEnrichmentService;
use ADCT\ParishIntake\Intake\Pdf\PrinsFrankPdfTextExtractor;
use ADCT\ParishIntake\Intake\ProcessedMailboxMessageStore;
use ADCT\ParishIntake\Intake\SourceHealthRecorder;
use ADCT\ParishIntake\Review\Attachments\ActionTokenImageEndpoint;
use ADCT\ParishIntake\Review\Attachments\AttachmentImageEndpoint;
use ADCT\ParishIntake\Review\Attachments\OcrControl;
use ADCT\ParishIntake\Review\Attachments\PosterImages;
use ADCT\ParishIntake\Review\FrontEndApprovalQueue;
use ADCT\ParishIntake\Review\ReviewQueuePage;
use ADCT\ParishIntake\Review\ReviewQueueRepository;
use ADCT\ParishIntake\WordPress\Admin\AuditLogPage;
use ADCT\ParishIntake\WordPress\Admin\DeaneriesPage;
use ADCT\ParishIntake\WordPress\Admin\HealthPage;
use ADCT\ParishIntake\WordPress\Admin\InboundMessagesPage;
use ADCT\ParishIntake\WordPress\Admin\MailboxesPage;
use ADCT\ParishIntake\WordPress\Admin\OutboundMailPage;
use ADCT\ParishIntake\WordPress\Admin\ParishesPage;
use ADCT\ParishIntake\WordPress\Admin\ParserPage;
use ADCT\ParishIntake\WordPress\Admin\ScheduledJobsPage;
use ADCT\ParishIntake\WordPress\Admin\SendersPage;
use ADCT\ParishIntake\WordPress\Admin\SourcesPage;
use ADCT\ParishIntake\WordPress\Admin\SubjectAuditPanel;
use ADCT\ParishIntake\WordPress\Admin\WordPressHelp;
use ADCT\ParishIntake\WordPress\Ai\WordPressAiCallGate;
use ADCT\ParishIntake\Review\Approval\ApprovalNoticeJob;
use ADCT\ParishIntake\Review\Approval\ApprovalRecipients;
use ADCT\ParishIntake\Review\Approval\ApprovalReminderJob;
use ADCT\ParishIntake\Review\Approval\ReviewerNotificationPreference;
use ADCT\ParishIntake\WordPress\Audit\ContactAuditRecorder;
use ADCT\ParishIntake\Review\Approval\ApprovalDecisionHandler;
use ADCT\ParishIntake\Review\Approval\ApprovalEditHandler;
use ADCT\ParishIntake\Review\Login\LoginHandler;
use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
use ADCT\ParishIntake\Review\Approval\NotifyModeChangeHandler;
use ADCT\ParishIntake\Publish\RevertChangeHandler;
use ADCT\ParishIntake\Publish\UnpublishEventHandler;
use ADCT\ParishIntake\Publish\ChangeHistoryBox;
use ADCT\ParishIntake\Publish\ChangeNoticeJob;
use ADCT\ParishIntake\WordPress\Database\Repository\ApprovalRouteRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\DeaneryApproverRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\DeaneryRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\EventCandidateRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\FollowUpRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\ParishContactRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\ParishRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\SourceRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\VenueRepository;
use ADCT\ParishIntake\WordPress\Database\Schema;
use ADCT\ParishIntake\WordPress\Database\SchemaInstaller;
use ADCT\ParishIntake\WordPress\Database\WordPressDatabaseConnection;
use ADCT\ParishIntake\WordPress\Directory\CachedDirectorySnapshotProvider;
use ADCT\ParishIntake\WordPress\Directory\DeaneryApproverAssignmentService;
use ADCT\ParishIntake\WordPress\Directory\DirectoryImportService;
use ADCT\ParishIntake\WordPress\Directory\WordPressDirectorySnapshotCache;
use ADCT\ParishIntake\WordPress\Directory\WordPressDirectorySnapshotLoader;
use ADCT\ParishIntake\WordPress\Directory\WordPressDirectoryVersionStore;
use ADCT\ParishIntake\Publish\Events\EventEditor;
use ADCT\ParishIntake\Publish\Events\EventListingGeneration;
use ADCT\ParishIntake\Publish\Events\EventOccurrenceHooks;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use ADCT\ParishIntake\Publish\Events\EventTypeKeywords;
use ADCT\ParishIntake\Public\EventListing;
use ADCT\ParishIntake\Public\EventPage;
use ADCT\ParishIntake\Public\IcsFeed;
use ADCT\ParishIntake\Public\PlaceCoordinateLookup;
use ADCT\ParishIntake\Publish\Events\Occurrences;
use ADCT\ParishIntake\WordPress\Export\StaticReportGenerator;
use ADCT\ParishIntake\WordPress\Http\WordPressHttpClient;
use ADCT\ParishIntake\WordPress\Jobs\HealthAlerts;
use ADCT\ParishIntake\WordPress\Jobs\RetentionCleanupJob;
use ADCT\ParishIntake\WordPress\Jobs\RetentionSettings;
use ADCT\ParishIntake\Publish\PublicationStore;
use ADCT\ParishIntake\Publish\SourceMaterialStore;
use Closure;
use DateTimeZone;

/**
 * The composition root: every service the plugin uses, built at most once per
 * request and only on first use.
 *
 * Getters must not call an unguarded WordPress function unless the service
 * genuinely needs one (asset URLs, $wpdb): the release check
 * (scripts/check-release-bootstrap.php) and PluginBootWithoutWordPressTest
 * build every other public zero-argument getter under plain PHP.
 */
final class Context
{
    /**
     * The getters that need plugins_url() or $wpdb and so are only built from
     * a hook, when WordPress is loaded. The plain-PHP checks build every other
     * public zero-argument getter; add a getter here only if it truly needs
     * WordPress to construct.
     */
    public const NEEDS_WORDPRESS = [
        'ocrControl',
        'actionTokenEndpoint',
        'reviewQueue',
        'reviewQueuePage',
        'frontEndApprovalQueue',
        'confirmationResendService',
    ];

    /** @var array<string, object> */
    private array $services = [];

    public function __construct(private readonly string $pluginFile)
    {
    }

    public function pluginFile(): string
    {
        return $this->pluginFile;
    }

    /**
     * Memoise one service under its getter's name.
     *
     * @template T of object
     * @param Closure(): T $build
     * @return T
     */
    private function once(string $key, Closure $build): object
    {
        return $this->services[$key] ??= $build();
    }

    // Infrastructure.

    public function clock(): SystemClock
    {
        return $this->once(__FUNCTION__, static fn () => new SystemClock());
    }

    public function database(): WordPressDatabaseConnection
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressDatabaseConnection());
    }

    /** The site timezone, or Johannesburg when WordPress is not loaded. */
    public function timezone(): DateTimeZone
    {
        return $this->once(__FUNCTION__, static fn () => function_exists('wp_timezone')
            ? wp_timezone()
            : new DateTimeZone('Africa/Johannesburg'));
    }

    public function schema(): Schema
    {
        return $this->once(__FUNCTION__, static fn () => new Schema());
    }

    public function schemaInstaller(): SchemaInstaller
    {
        return $this->once(__FUNCTION__, fn () => new SchemaInstaller($this->database()));
    }

    public function roleInstaller(): RoleInstaller
    {
        return $this->once(__FUNCTION__, static fn () => new RoleInstaller());
    }

    public function httpClient(): WordPressHttpClient
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressHttpClient());
    }

    public function secrets(): Secrets
    {
        return $this->once(__FUNCTION__, static fn () => new Secrets());
    }

    public function storage(): PrivateStorage
    {
        return $this->once(__FUNCTION__, static fn () => new PrivateStorage());
    }

    public function rateLimitStore(): ActionTokenRateLimitStore
    {
        return $this->once(__FUNCTION__, fn () => new ActionTokenRateLimitStore($this->database()));
    }

    public function rruleValidator(): RRuleValidator
    {
        return $this->once(__FUNCTION__, static fn () => new RRuleValidator());
    }

    public function eventValidator(): EventValidator
    {
        return $this->once(__FUNCTION__, fn () => new EventValidator($this->timezone(), $this->rruleValidator()));
    }

    public function headerParser(): InboundHeaderBlockParser
    {
        return $this->once(__FUNCTION__, static fn () => new InboundHeaderBlockParser());
    }

    public function eventTypeKeywords(): EventTypeKeywords
    {
        return $this->once(__FUNCTION__, static fn () => new EventTypeKeywords());
    }

    public function ocrControl(): OcrControl
    {
        // plugins_url() is why this is only built on first use.
        return $this->once(__FUNCTION__, fn () => new OcrControl(
            plugins_url('assets/ocr.js', $this->pluginFile),
            plugins_url('assets/ocr.css', $this->pluginFile),
            plugins_url('assets/ocr-settings.js', $this->pluginFile)
        ));
    }

    // Repositories.

    public function directoryVersions(): WordPressDirectoryVersionStore
    {
        return $this->once(__FUNCTION__, fn () => new WordPressDirectoryVersionStore($this->database()));
    }

    public function parishes(): ParishRepository
    {
        return $this->once(__FUNCTION__, fn () => new ParishRepository($this->database(), $this->directoryVersions()));
    }

    public function deaneries(): DeaneryRepository
    {
        return $this->once(__FUNCTION__, fn () => new DeaneryRepository($this->database()));
    }

    public function approvers(): DeaneryApproverRepository
    {
        return $this->once(__FUNCTION__, fn () => new DeaneryApproverRepository($this->database()));
    }

    public function contacts(): ParishContactRepository
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ParishContactRepository($this->database(), $this->directoryVersions())
        );
    }

    public function venues(): VenueRepository
    {
        return $this->once(__FUNCTION__, fn () => new VenueRepository($this->database(), $this->directoryVersions()));
    }

    public function sources(): SourceRepository
    {
        return $this->once(__FUNCTION__, fn () => new SourceRepository($this->database()));
    }

    public function mailboxes(): MailboxRepository
    {
        return $this->once(__FUNCTION__, fn () => new MailboxRepository($this->database()));
    }

    public function inboundMessages(): InboundMessageRepository
    {
        return $this->once(__FUNCTION__, fn () => new InboundMessageRepository($this->database()));
    }

    public function attachments(): AttachmentRepository
    {
        return $this->once(__FUNCTION__, fn () => new AttachmentRepository($this->database()));
    }

    public function candidates(): EventCandidateRepository
    {
        return $this->once(__FUNCTION__, fn () => new EventCandidateRepository($this->database()));
    }

    public function occurrences(): Occurrences
    {
        return $this->once(__FUNCTION__, fn () => new Occurrences(
            $this->database(),
            new OccurrenceExpander($this->timezone(), $this->rruleValidator()),
            $this->clock(),
            function (): void {
                $this->publicEventListing()->invalidate();
            }
        ));
    }

    public function inboundMessageStore(): InboundMessageStore
    {
        return $this->once(__FUNCTION__, fn () => new InboundMessageStore(
            $this->database(),
            $this->inboundMessages(),
            $this->attachments(),
            RetentionSettings::current(...)
        ));
    }

    public function processedMailboxMessages(): ProcessedMailboxMessageStore
    {
        return $this->once(__FUNCTION__, fn () => new ProcessedMailboxMessageStore($this->database()));
    }

    public function directorySnapshots(): CachedDirectorySnapshotProvider
    {
        return $this->once(__FUNCTION__, fn () => new CachedDirectorySnapshotProvider(
            $this->directoryVersions(),
            new WordPressDirectorySnapshotCache(),
            new WordPressDirectorySnapshotLoader($this->parishes(), $this->venues(), $this->contacts())
        ));
    }

    public function posterImages(): PosterImages
    {
        return $this->once(__FUNCTION__, fn () => new PosterImages($this->attachments(), $this->candidates()));
    }

    public function sourceHealth(): SourceHealthRecorder
    {
        return $this->once(__FUNCTION__, fn () => new SourceHealthRecorder($this->mailboxes(), $this->clock()));
    }

    // Audit.

    public function auditLog(): AuditLogRepository
    {
        return $this->once(__FUNCTION__, fn () => new AuditLogRepository($this->database(), $this->clock()));
    }

    /** One resolver for every screen that writes a row, so they agree on the actor. */
    public function actorResolver(): ActorResolver
    {
        return $this->once(__FUNCTION__, fn () => new ActorResolver());
    }

    public function contactAudit(): ContactAuditRecorder
    {
        return $this->once(__FUNCTION__, fn () => new ContactAuditRecorder($this->auditLog(), $this->actorResolver()));
    }

    /** One panel for the parish, event and candidate screens (#58). */
    public function subjectAuditPanel(): SubjectAuditPanel
    {
        return $this->once(
            __FUNCTION__,
            fn () => new SubjectAuditPanel($this->auditLog(), $this->clock(), $this->timezone())
        );
    }

    public function auditLogPage(): AuditLogPage
    {
        return $this->once(__FUNCTION__, fn () => new AuditLogPage(
            $this->auditLog(),
            $this->clock(),
            new DateTimeZone('Africa/Johannesburg')
        ));
    }

    // Intake: parsing, mailboxes and inbound processing.

    public function pipelineFactory(): PipelineFactory
    {
        return $this->once(__FUNCTION__, fn () => new PipelineFactory(
            $this->clock(),
            $this->directorySnapshots(),
            $this->eventTypeKeywords()
        ));
    }

    public function attachmentImageEndpoint(): AttachmentImageEndpoint
    {
        return $this->once(
            __FUNCTION__,
            fn () => new AttachmentImageEndpoint($this->posterImages(), $this->storage())
        );
    }

    public function parserPage(): ParserPage
    {
        return $this->once(__FUNCTION__, fn () => new ParserPage(
            $this->schema(),
            $this->pipelineFactory(),
            new StaticReportGenerator($this->schema()),
            $this->httpClient(),
            new WordPressAiCallGate($this->rateLimitStore(), $this->clock()),
            $this->attachments(),
            $this->pluginFile,
            $this->attachmentImageEndpoint(),
            $this->auditLog(),
            $this->actorResolver(),
            aiTimeBudget: $this->aiTimeBudget()
        ));
    }

    /** One AI time budget per request, restarted by the processing job at the start of each run. */
    public function aiTimeBudget(): AiTimeBudget
    {
        return $this->once(__FUNCTION__, static fn () => new AiTimeBudget());
    }

    public function sourceRegistry(): SourceRegistryService
    {
        return $this->once(__FUNCTION__, fn () => new SourceRegistryService($this->sources(), $this->clock()));
    }

    public function mailboxesPage(): MailboxesPage
    {
        return $this->once(__FUNCTION__, fn () => new MailboxesPage(
            $this->mailboxes(),
            $this->inboundMessages(),
            $this->sources(),
            $this->sourceRegistry(),
            new MailboxSettingsValidator(),
            new MailboxConnectionTestService(
                $this->sourceHealth(),
                static fn (MailboxConnectionConfig $config): MailboxInterface => ImapClients::open($config)
            ),
            $this->secrets(),
            $this->clock()
        ));
    }

    /** Resolves a mailbox's IMAP password; shared by polling and retention. */
    private function mailboxPassword(): Closure
    {
        return $this->once(__FUNCTION__, fn () => fn (MailboxSettings $settings): string => $this->secrets()->resolveMailboxPassword(
            $settings->secretScope(),
            $settings->accountFingerprint()
        ));
    }

    /** Opens a mailbox from its settings; shared by polling and retention. ADCT_PI_IMAP_CLIENT picks the client. */
    private function mailboxFactory(): Closure
    {
        return $this->once(
            __FUNCTION__,
            static fn () => static fn (MailboxSettings $settings, string $password): MailboxInterface => ImapClients::open(
                new MailboxConnectionConfig(
                    host: $settings->host,
                    port: $settings->port,
                    encryption: $settings->encryption,
                    username: $settings->username,
                    password: $password,
                    folders: [
                        'inbox' => $settings->inboxFolder,
                        'processed' => $settings->processedFolder,
                    ],
                    maxMessageSizeBytes: $settings->maxMessageSizeBytes
                )
            )
        );
    }

    /** @return list<string> */
    private static function trustedAuthservIds(): array
    {
        $ids = defined('ADCT_PI_TRUSTED_AUTHSERV_IDS') ? constant('ADCT_PI_TRUSTED_AUTHSERV_IDS') : [];

        if (! is_array($ids)) {
            throw new \InvalidArgumentException(
                'ADCT_PI_TRUSTED_AUTHSERV_IDS must be a list of authentication server IDs.'
            );
        }

        return $ids;
    }

    public function mailboxPollingJob(): MailboxPollingJob
    {
        return $this->once(__FUNCTION__, fn () => new MailboxPollingJob(
            $this->mailboxes(),
            $this->inboundMessageStore(),
            $this->processedMailboxMessages(),
            $this->storage(),
            $this->sourceHealth(),
            new RawMessageInspector(new AuthenticationResultsParser(self::trustedAuthservIds())),
            new AttachmentStoragePolicy(),
            new MessageContentHasher(),
            $this->clock(),
            $this->mailboxPassword(),
            $this->mailboxFactory()
        ));
    }

    public function contactService(): ContactService
    {
        return $this->once(__FUNCTION__, fn () => new ContactService($this->contacts(), $this->clock()));
    }

    public function inboundProcessingJob(): InboundMessageProcessingJob
    {
        return $this->once(__FUNCTION__, fn () => new InboundMessageProcessingJob(
            $this->inboundMessageStore(),
            $this->storage(),
            new MimeMessageParser(),
            fn () => $this->parserPage()->createConfiguredPipeline(
                function_exists('wp_doing_cron') && wp_doing_cron()
            ),
            new EventCandidateStore($this->candidates()),
            $this->directorySnapshots(),
            $this->clock(),
            new SenderLearningService(
                $this->contactService(),
                new SenderParishSuggester($this->directorySnapshots())
            ),
            pdfTextEnrichment: new PdfTextEnrichmentService(
                new AttachmentExtractionStore($this->attachments(), $this->clock()),
                new PrinsFrankPdfTextExtractor(),
                $this->storage()
            ),
            // Opt-in, and built per message so a changed setting or key applies at once; null means off.
            ocrTextEnrichment: new OcrTextEnrichmentService(
                new ImageExtractionStore($this->attachments(), $this->clock()),
                function (): ?OcrSpaceProvider {
                    $settings = OcrSettings::current();

                    return ! $settings->isEnabled() ? null : new OcrSpaceProvider(
                        $this->secrets()->resolve(Secrets::OCR_API_KEY),
                        $this->httpClient(),
                        new OcrCallGate($this->rateLimitStore(), $this->clock(), $settings->dailyCallLimit())
                    );
                },
                $this->storage()
            ),
            aiTimeBudget: $this->aiTimeBudget()
        ));
    }

    public function inboundMessagesPage(): InboundMessagesPage
    {
        return $this->once(__FUNCTION__, fn () => new InboundMessagesPage(
            $this->inboundMessages(),
            $this->inboundMessageStore(),
            $this->inboundProcessingJob(),
            $this->jobRunner(),
            $this->clock()
        ));
    }

    // Directory.

    public function approvalRoutes(): ApprovalRouteResolver
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ApprovalRouteResolver(new ApprovalRouteRepository($this->database()))
        );
    }

    public function approvalRecipients(): ApprovalRecipients
    {
        return $this->once(__FUNCTION__, fn () => new ApprovalRecipients($this->approvalRoutes()));
    }

    public function sourcesPage(): SourcesPage
    {
        return $this->once(
            __FUNCTION__,
            fn () => new SourcesPage($this->sources(), $this->sourceRegistry(), $this->parishes())
        );
    }

    public function deaneriesPage(): DeaneriesPage
    {
        return $this->once(__FUNCTION__, fn () => new DeaneriesPage(
            $this->deaneries(),
            $this->approvers(),
            new DeaneryApproverAssignmentService($this->approvers()),
            $this->clock()
        ));
    }

    public function parishesPage(): ParishesPage
    {
        return $this->once(__FUNCTION__, fn () => new ParishesPage(
            $this->parishes(),
            $this->deaneries(),
            $this->contacts(),
            $this->contactService(),
            new DirectoryImportService(
                new ParishCsvImporter(),
                new DeaneryCsvImporter(),
                $this->parishes(),
                $this->deaneries(),
                $this->contactService(),
                $this->clock(),
                $this->sourceRegistry(),
                new VenueDirectoryImporter($this->venues(), $this->clock())
            ),
            $this->approvalRoutes(),
            $this->venues(),
            new VenueAdministrationService($this->venues(), $this->clock()),
            $this->clock(),
            $this->sourcesPage(),
            $this->contactAudit(),
            $this->subjectAuditPanel()
        ));
    }

    public function sendersPage(): SendersPage
    {
        return $this->once(__FUNCTION__, fn () => new SendersPage(
            $this->contacts(),
            $this->contactService(),
            $this->parishes(),
            $this->contactAudit()
        ));
    }

    // Publish: events, occurrences and the publisher.

    public function eventPostType(): EventPostType
    {
        return $this->once(__FUNCTION__, static fn () => new EventPostType());
    }

    public function listingGeneration(): EventListingGeneration
    {
        return $this->once(__FUNCTION__, static fn () => new EventListingGeneration());
    }

    /**
     * Issue #172: the one place a media-library copy of source material is
     * made. Deliberately not given to CandidatePublisher.
     */
    public function sourceMaterialStore(): SourceMaterialStore
    {
        return $this->once(__FUNCTION__, fn () => new SourceMaterialStore(
            $this->attachments(),
            $this->storage(),
            new ActorResolver(),
            $this->auditLog()
        ));
    }

    public function eventEditor(): EventEditor
    {
        return $this->once(__FUNCTION__, fn () => new EventEditor(
            $this->parishes(),
            $this->venues(),
            $this->eventValidator(),
            new RRulePresetMapper($this->rruleValidator()),
            $this->timezone(),
            $this->clock(),
            $this->subjectAuditPanel(),
            $this->sourceMaterialStore(),
            $this->attachments(),
            $this->posterImages()
        ));
    }

    /** ADR 0008 point 4: the read-only before/after summary on the event screen. */
    public function changeHistoryBox(): ChangeHistoryBox
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ChangeHistoryBox($this->database())
        );
    }

    public function eventOccurrenceHooks(): EventOccurrenceHooks
    {
        return $this->once(__FUNCTION__, fn () => new EventOccurrenceHooks(
            $this->occurrences(),
            $this->clock(),
            $this->timezone()
        ));
    }

    public function candidatePublisher(): CandidatePublisher
    {
        return $this->once(__FUNCTION__, fn () => new CandidatePublisher(
            new PublicationStore(
                $this->database(),
                $this->candidates(),
                $this->occurrences(),
                $this->listingGeneration(),
                $this->clock(),
                $this->timezone(),
                $this->auditLog()
            ),
            $this->eventValidator(),
            // Issue #200 is open: a verified contact's change still waits for review.
            new ReviewRequiredPublicationAuthority(),
            $this->contacts()
        ));
    }

    // Public: listing, single event page and the ICS feed.

    public function publicEventListing(): EventListing
    {
        return $this->once(__FUNCTION__, fn () => new EventListing(
            $this->clock(),
            new DateTimeZone('Africa/Johannesburg'),
            $this->pluginFile,
            $this->listingGeneration(),
            new SuburbResolver(new PlaceCoordinateLookup($this->database()))
        ));
    }

    public function publicIcsFeed(): IcsFeed
    {
        return $this->once(
            __FUNCTION__,
            fn () => new IcsFeed($this->clock(), $this->listingGeneration(), new IcsCalendar())
        );
    }

    public function publicEventPage(): EventPage
    {
        return $this->once(__FUNCTION__, fn () => new EventPage(
            $this->clock(),
            $this->timezone(),
            $this->parishes(),
            $this->venues(),
            $this->occurrences(),
            $this->pluginFile,
            $this->sourceMaterialStore()
        ));
    }

    // Review: the wp-admin queue and the deans' front-end queue.

    public function reviewQueuePolicy(): ReviewQueuePolicy
    {
        return $this->once(__FUNCTION__, static fn () => new ReviewQueuePolicy());
    }

    public function candidateEditValidator(): CandidateEditValidator
    {
        return $this->once(__FUNCTION__, static fn () => new CandidateEditValidator());
    }

    /** The review threshold is its own setting (#43), separate from the AI threshold. */
    public function reviewQueue(): ReviewQueueRepository
    {
        return $this->once(__FUNCTION__, fn () => new ReviewQueueRepository(
            $this->database(),
            $this->clock(),
            $this->reviewQueuePolicy(),
            $this->confidenceOption(
                'adct_parish_intake_confidence_threshold',
                ReviewQueuePolicy::DEFAULT_CONFIDENCE_THRESHOLD
            )
        ));
    }

    public function reviewQueuePage(): ReviewQueuePage
    {
        return $this->once(__FUNCTION__, fn () => new ReviewQueuePage(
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
        ));
    }

    /** #72: the same repository and policy, so a dean is scoped like a reviewer. */
    public function frontEndApprovalQueue(): FrontEndApprovalQueue
    {
        return $this->once(__FUNCTION__, fn () => new FrontEndApprovalQueue(
            $this->reviewQueue(),
            $this->candidatePublisher(),
            $this->reviewQueuePolicy(),
            $this->candidateEditValidator()
        ));
    }

    public function reviewerNotificationPreference(): ReviewerNotificationPreference
    {
        return $this->once(__FUNCTION__, static fn () => new ReviewerNotificationPreference());
    }

    // Mail.

    public function mailQueueRepository(): MailQueueRepository
    {
        return $this->once(__FUNCTION__, fn () => new MailQueueRepository($this->database()));
    }

    public function mailQueueSenderJob(): MailQueueSenderJob
    {
        return $this->once(__FUNCTION__, fn () => new MailQueueSenderJob($this->mailer()));
    }

    /** The capped outbound mail queue; every plugin email goes through it. */
    public function mailer(): MailQueue
    {
        return $this->once(__FUNCTION__, fn () => new MailQueue(
            $this->mailQueueRepository(),
            $this->clock(),
            self::mailHourlyCap(),
            null,
            fn () => $this->mailQueueSenderJob()->runNow($this->jobRunner())
        ));
    }

    public function outboundMailPage(): OutboundMailPage
    {
        return $this->once(__FUNCTION__, fn () => new OutboundMailPage($this->mailQueueRepository()));
    }

    // Confirm: the submitter's preview email, its resend, and the confirm/deny links.

    /** Shared by the preview job and the resend service, so a resend renders the email the parish already has. */
    public function confirmationRenderer(): ConfirmationRenderer
    {
        return $this->once(__FUNCTION__, fn () => new ConfirmationRenderer(
            $this->timezone(),
            $this->confidenceOption(
                'adct_parish_intake_field_confidence_threshold',
                ConfidenceScoringStage::DEFAULT_FIELD_THRESHOLD
            )
        ));
    }

    public function confirmationComposer(): ConfirmationComposer
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ConfirmationComposer($this->actionTokenService(), $this->confirmationRenderer())
        );
    }

    public function confirmations(): ConfirmationRepository
    {
        return $this->once(__FUNCTION__, fn () => new ConfirmationRepository(
            $this->database(),
            $this->contacts(),
            $this->storage(),
            $this->headerParser(),
            $this->timezone(),
            $this->reviewQueue(...)
        ));
    }

    public function confirmationPreviewJob(): ConfirmationPreviewJob
    {
        return $this->once(__FUNCTION__, fn () => new ConfirmationPreviewJob(
            $this->confirmations(),
            $this->confirmationComposer(),
            $this->mailer(),
            $this->mailQueueRepository(),
            $this->clock()
        ));
    }

    /** The review screen's "Resend confirmation" service (#176). */
    public function confirmationResendService(): ConfirmationResendService
    {
        return $this->once(__FUNCTION__, fn () => new ConfirmationResendService(
            $this->clock(),
            $this->mailer(),
            $this->confirmationComposer(),
            $this->mailQueueRepository(),
            $this->confirmations()
        ));
    }

    // Confirm: action tokens and their handlers.

    public function actionTokenService(): ActionTokenService
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ActionTokenService(new ActionTokenStore($this->database()), $this->clock())
        );
    }

    public function actionTokenRateLimiter(): ActionTokenRateLimiter
    {
        return $this->once(__FUNCTION__, fn () => new ActionTokenRateLimiter($this->rateLimitStore(), $this->clock()));
    }

    /** Every purpose a token can be minted for; ActionTokenPurposeTest reads this block. */
    public function actionTokenHandlers(): ActionTokenHandlerRegistry
    {
        return $this->once(__FUNCTION__, function (): ActionTokenHandlerRegistry {
            $database = $this->database();
            $clock = $this->clock();
            $recipients = $this->approvalRecipients();
            $handlers = new ActionTokenHandlerRegistry();
            // handler registration begins
            foreach ([ActionTokenPurpose::CONFIRM, ActionTokenPurpose::DENY] as $purpose) {
                $handlers->register(new ConfirmationDecisionHandler(
                    $purpose,
                    $database,
                    $this->approvalRoutes(),
                    $this->candidatePublisher(),
                    $clock
                ));
            }
            foreach ([ActionTokenPurpose::APPROVE_EVENT, ActionTokenPurpose::REJECT_EVENT] as $purpose) {
                $handlers->register(new ApprovalDecisionHandler(
                    $purpose,
                    $database,
                    $recipients,
                    $this->candidatePublisher(),
                    $this->mailer(),
                    $clock
                ));
            }
            $handlers->register(new ApprovalEditHandler($database, $recipients, $clock));
            $handlers->register(new RevertChangeHandler(
                $database,
                $recipients,
                $this->mailer(),
                $clock,
                $this->occurrences(),
                $this->listingGeneration(),
                $this->timezone()
            ));
            // ADR 0008 point 4: a separate token from Revert, so the two cannot be confused.
            $handlers->register(new UnpublishEventHandler(
                $database,
                $recipients,
                $this->mailer(),
                $clock,
                $this->occurrences(),
                $this->listingGeneration(),
                $this->timezone()
            ));
            // ADR 0007: the magic link that signs a dean in.
            $handlers->register(new LoginHandler());
            // #169: a dean's per-item or digest choice, by emailed link.
            $handlers->register(new NotifyModeChangeHandler($database, $this->approvers(), $clock));
            // handler registration ends

            return $handlers;
        });
    }

    public function magicLinkLoginRequestPage(): MagicLinkLoginRequestPage
    {
        return $this->once(__FUNCTION__, fn () => new MagicLinkLoginRequestPage(
            $this->actionTokenService(),
            $this->actionTokenRateLimiter(),
            $this->mailer()
        ));
    }

    public function actionTokenEndpoint(): ActionTokenEndpoint
    {
        return $this->once(__FUNCTION__, fn () => new ActionTokenEndpoint(
            $this->actionTokenService(),
            $this->actionTokenHandlers(),
            new ActionTokenRenewalService(
                $this->actionTokenService(),
                $this->actionTokenRateLimiter(),
                $this->mailer()
            ),
            new ActionTokenImageEndpoint(
                $this->actionTokenService(),
                $this->posterImages(),
                $this->storage()
            ),
            $this->ocrControl()
        ));
    }

    // Ops: jobs, health and help.

    public function jobStateStore(): JobStateStore
    {
        return $this->once(__FUNCTION__, static fn () => new JobStateStore());
    }

    public function jobRunner(): JobRunner
    {
        return $this->once(__FUNCTION__, fn () => new JobRunner(
            new JobLock($this->database()),
            $this->jobStateStore(),
            $this->clock(),
            JobRunner::DEFAULT_TIME_BUDGET_SECONDS,
            JobRunner::DEFAULT_ITEM_BUDGET,
            JobRunner::DEFAULT_LOCK_TTL_SECONDS
        ));
    }

    /** This is the only scheduled retention path. */
    public function retentionCleanupJob(): RetentionCleanupJob
    {
        return $this->once(__FUNCTION__, fn () => new RetentionCleanupJob(
            $this->database(),
            $this->processedMailboxMessages(),
            $this->storage(),
            $this->mailboxes(),
            RetentionSettings::current(...),
            $this->mailboxPassword(),
            $this->mailboxFactory(),
            $this->clock()
        ));
    }

    public function jobScheduler(): JobScheduler
    {
        return $this->once(__FUNCTION__, fn () => new JobScheduler(
            [
                new FrameworkHeartbeatJob(),
                $this->mailboxPollingJob(),
                $this->confirmationPreviewJob(),
                new ApprovalNoticeJob(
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
                new ApprovalReminderJob(
                    $this->database(),
                    $this->approvalRecipients(),
                    $this->actionTokenService(),
                    $this->mailer(),
                    $this->mailQueueRepository(),
                    new FollowUpRepository($this->database(), $this->clock()),
                    $this->clock(),
                    static fn (): ApprovalReminderSettings => ApprovalReminderSettings::fromOptions()
                ),
                // Same digest hour as the approval notice, so "daily" starts once.
                new ChangeNoticeJob(
                    $this->database(),
                    $this->approvalRecipients(),
                    $this->actionTokenService(),
                    $this->mailer(),
                    $this->mailQueueRepository(),
                    $this->clock(),
                    self::approvalDigestHour()
                ),
                $this->inboundProcessingJob(),
                $this->retentionCleanupJob(),
                new OccurrenceExpansionJob($this->occurrences(), $this->clock(), $this->timezone()),
                $this->mailQueueSenderJob(),
            ],
            $this->jobRunner(),
            $this->jobStateStore(),
            $this->clock()
        ));
    }

    public function scheduledJobsPage(): ScheduledJobsPage
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ScheduledJobsPage($this->jobScheduler(), $this->jobRunner(), $this->jobStateStore())
        );
    }

    public function healthAlerts(): HealthAlerts
    {
        return $this->once(__FUNCTION__, fn () => new HealthAlerts(
            $this->jobScheduler(),
            $this->jobStateStore(),
            $this->sources(),
            $this->mailer(),
            $this->clock()
        ));
    }

    public function healthPage(): HealthPage
    {
        return $this->once(__FUNCTION__, fn () => new HealthPage(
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
            $this->reviewQueue(...)
        ));
    }

    public function adminHelp(): WordPressHelp
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressHelp());
    }

    // Settings readers.

    /**
     * A confidence threshold option, or its default when missing or out of
     * range (never silently 0 or 1).
     */
    private function confidenceOption(string $option, float $default): float
    {
        if (! function_exists('get_option')) {
            return $default;
        }

        $value = get_option($option, (string) $default);

        if (! is_numeric($value) || (float) $value < 0.0 || (float) $value > 1.0) {
            error_log(sprintf('[ADCT Parish Intake] Invalid %s; using %s.', $option, (string) $default));

            return $default;
        }

        return (float) $value;
    }

    private static function mailHourlyCap(): int
    {
        $cap = defined('ADCT_PI_MAIL_HOURLY_CAP') ? constant('ADCT_PI_MAIL_HOURLY_CAP') : MailQueue::DEFAULT_HOURLY_CAP;

        if (is_string($cap) && preg_match('/\A\d+\z/D', $cap) === 1) {
            $cap = (int) $cap;
        }

        if (is_int($cap) && $cap >= 1 && $cap <= MailQueue::MAX_HOURLY_CAP) {
            return $cap;
        }

        error_log(
            '[ADCT Parish Intake] ADCT_PI_MAIL_HOURLY_CAP must be an integer from 1 to 500; using default 100.'
        );

        return MailQueue::DEFAULT_HOURLY_CAP;
    }

    /** Local hour from which daily approval digests may be sent. */
    private static function approvalDigestHour(): int
    {
        if (! defined('ADCT_PI_APPROVAL_DIGEST_HOUR')) {
            return ApprovalNoticeJob::DEFAULT_DIGEST_HOUR;
        }

        $hour = constant('ADCT_PI_APPROVAL_DIGEST_HOUR');

        if ((is_int($hour) || (is_string($hour) && preg_match('/\A\d+\z/D', $hour) === 1))
            && (int) $hour >= 0 && (int) $hour <= 23) {
            return (int) $hour;
        }

        error_log(
            '[ADCT Parish Intake] ADCT_PI_APPROVAL_DIGEST_HOUR must be an integer from 0 to 23;'
            . ' using default ' . ApprovalNoticeJob::DEFAULT_DIGEST_HOUR . '.'
        );

        return ApprovalNoticeJob::DEFAULT_DIGEST_HOUR;
    }
}
