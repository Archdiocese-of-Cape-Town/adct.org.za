<?php

namespace ADCT\ParishIntake\WordPress;

use ADCT\ParishIntake\Core\Approval\ApprovalReminderSettings;
use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
use ADCT\ParishIntake\Core\Attachments\CandidateSourceImageResolver;
use ADCT\ParishIntake\Core\Auth\ActionTokenHandlerRegistry;
use ADCT\ParishIntake\Core\Auth\ActionTokenPurpose;
use ADCT\ParishIntake\Core\Auth\ActionTokenRateLimiter;
use ADCT\ParishIntake\Core\Auth\ActionTokenRenewalService;
use ADCT\ParishIntake\Core\Auth\ActionTokenService;
use ADCT\ParishIntake\Core\Auth\MagicLinkLoginService;
use ADCT\ParishIntake\Core\Auth\RoleInstaller;
use ADCT\ParishIntake\Core\Auth\VersionedRoleInstaller;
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
use ADCT\ParishIntake\Core\Ingestion\Imap\ImapMailbox;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Core\Ingestion\InboundHeaderBlockParser;
use ADCT\ParishIntake\Core\Ingestion\MailboxConnectionTestService;
use ADCT\ParishIntake\Core\Ingestion\MailboxSettings;
use ADCT\ParishIntake\Core\Ingestion\MailboxSettingsValidator;
use ADCT\ParishIntake\Core\Ingestion\MessageContentHasher;
use ADCT\ParishIntake\Core\Ingestion\MimeMessageParser;
use ADCT\ParishIntake\Core\Ingestion\RawMessageInspector;
use ADCT\ParishIntake\Core\Jobs\ConfirmationEmailPreviewJob;
use ADCT\ParishIntake\Core\Jobs\FrameworkHeartbeatJob;
use ADCT\ParishIntake\Core\Jobs\InboundMessageProcessingJob;
use ADCT\ParishIntake\Core\Jobs\JobRunner;
use ADCT\ParishIntake\Core\Jobs\MailboxPollingJob;
use ADCT\ParishIntake\Core\Jobs\MailQueueSenderJob;
use ADCT\ParishIntake\Core\Jobs\OccurrenceExpansionJob;
use ADCT\ParishIntake\Core\Mail\ConfirmationEmailComposer;
use ADCT\ParishIntake\Core\Mail\ConfirmationEmailPreviewService;
use ADCT\ParishIntake\Core\Mail\ConfirmationEmailRenderer;
use ADCT\ParishIntake\Core\Mail\ConfirmationEmailResendService;
use ADCT\ParishIntake\Core\Mail\MailQueueConfiguration;
use ADCT\ParishIntake\Core\Mail\MailQueueDispatcher;
use ADCT\ParishIntake\Core\Mail\MailQueueService;
use ADCT\ParishIntake\Core\Ocr\OcrTextEnrichmentService;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Core\Parsing\Stages\ConfidenceScoringStage;
use ADCT\ParishIntake\Core\Pdf\PdfTextEnrichmentService;
use ADCT\ParishIntake\Core\Ports\MailboxInterface;
use ADCT\ParishIntake\Core\Publishing\CandidatePublisher;
use ADCT\ParishIntake\Core\Publishing\ReviewRequiredPublicationAuthority;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Core\Security\SecretRegistry;
use ADCT\ParishIntake\Core\Sources\SourceHealthRecorder;
use ADCT\ParishIntake\Core\Sources\SourceRegistryService;
use ADCT\ParishIntake\Core\Support\SystemClock;
use ADCT\ParishIntake\WordPress\Admin\AuditLogPage;
use ADCT\ParishIntake\WordPress\Admin\DeaneriesPage;
use ADCT\ParishIntake\WordPress\Admin\HealthPage;
use ADCT\ParishIntake\WordPress\Admin\InboundMessagesPage;
use ADCT\ParishIntake\WordPress\Admin\MailboxesPage;
use ADCT\ParishIntake\WordPress\Admin\OutboundMailPage;
use ADCT\ParishIntake\WordPress\Admin\ParishesPage;
use ADCT\ParishIntake\WordPress\Admin\ParserPage;
use ADCT\ParishIntake\WordPress\Admin\ReviewQueuePage;
use ADCT\ParishIntake\WordPress\Admin\ScheduledJobsPage;
use ADCT\ParishIntake\WordPress\Admin\SendersPage;
use ADCT\ParishIntake\WordPress\Admin\SourcesPage;
use ADCT\ParishIntake\WordPress\Admin\SubjectAuditPanel;
use ADCT\ParishIntake\WordPress\Admin\WordPressHelp;
use ADCT\ParishIntake\WordPress\Ai\WordPressAiCallGate;
use ADCT\ParishIntake\WordPress\Approval\ApprovalNoticeJob;
use ADCT\ParishIntake\WordPress\Approval\ApprovalRecipients;
use ADCT\ParishIntake\WordPress\Approval\ApprovalReminderJob;
use ADCT\ParishIntake\WordPress\Approval\ApprovalReminderOptionReader;
use ADCT\ParishIntake\WordPress\Approval\FrontEndApprovalQueue;
use ADCT\ParishIntake\WordPress\Approval\ReviewerNotificationPreference;
use ADCT\ParishIntake\WordPress\Attachments\ActionTokenImageEndpoint;
use ADCT\ParishIntake\WordPress\Attachments\AttachmentImageEndpoint;
use ADCT\ParishIntake\WordPress\Attachments\OcrControl;
use ADCT\ParishIntake\WordPress\Attachments\WordPressCandidateSourceMessage;
use ADCT\ParishIntake\WordPress\Attachments\WordPressPreviewableImageRepository;
use ADCT\ParishIntake\WordPress\Audit\ActorResolver;
use ADCT\ParishIntake\WordPress\Audit\AuditLogRepository;
use ADCT\ParishIntake\WordPress\Audit\ContactAuditRecorder;
use ADCT\ParishIntake\WordPress\Audit\WordPressActorResolver;
use ADCT\ParishIntake\WordPress\Auth\ActionTokenEndpoint;
use ADCT\ParishIntake\WordPress\Auth\ApprovalDecisionHandler;
use ADCT\ParishIntake\WordPress\Auth\ApprovalEditHandler;
use ADCT\ParishIntake\WordPress\Auth\ConfirmationDecisionHandler;
use ADCT\ParishIntake\WordPress\Auth\LoginHandler;
use ADCT\ParishIntake\WordPress\Auth\MagicLinkLoginRequestPage;
use ADCT\ParishIntake\WordPress\Auth\NotifyModeChangeHandler;
use ADCT\ParishIntake\WordPress\Auth\RevertChangeHandler;
use ADCT\ParishIntake\WordPress\Auth\UnpublishEventHandler;
use ADCT\ParishIntake\WordPress\Auth\WordPressActionTokenRateLimitKeyProvider;
use ADCT\ParishIntake\WordPress\Auth\WordPressActionTokenRenewalDelivery;
use ADCT\ParishIntake\WordPress\Auth\WordPressConfirmationActionLinkProvider;
use ADCT\ParishIntake\WordPress\Auth\WordPressLoginSubjectResolver;
use ADCT\ParishIntake\WordPress\Auth\WordPressMagicLinkDelivery;
use ADCT\ParishIntake\WordPress\Auth\WordPressRoleCapabilityStore;
use ADCT\ParishIntake\WordPress\Auth\WordPressRoleVersionStore;
use ADCT\ParishIntake\WordPress\Change\ChangeHistoryBox;
use ADCT\ParishIntake\WordPress\Change\ChangeHistoryRepository;
use ADCT\ParishIntake\WordPress\Change\ChangeNoticeJob;
use ADCT\ParishIntake\WordPress\Database\Repository\ApprovalRouteRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\AttachmentRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\DeaneryApproverRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\DeaneryRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\EventCandidateRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\FollowUpRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\InboundMessageRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\MailboxRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\OccurrenceRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\ParishContactRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\ParishRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\ReviewQueueRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\SourceRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\VenueRepository;
use ADCT\ParishIntake\WordPress\Database\Schema;
use ADCT\ParishIntake\WordPress\Database\SchemaInstaller;
use ADCT\ParishIntake\WordPress\Database\WordPressActionTokenRateLimitStore;
use ADCT\ParishIntake\WordPress\Database\WordPressActionTokenStore;
use ADCT\ParishIntake\WordPress\Database\WordPressDatabaseConnection;
use ADCT\ParishIntake\WordPress\Database\WordPressEventCandidateStore;
use ADCT\ParishIntake\WordPress\Database\WordPressInboundMessageStore;
use ADCT\ParishIntake\WordPress\Database\WordPressMailQueueRepository;
use ADCT\ParishIntake\WordPress\Database\WordPressProcessedMailboxMessageStore;
use ADCT\ParishIntake\WordPress\Directory\CachedDirectorySnapshotProvider;
use ADCT\ParishIntake\WordPress\Directory\DeaneryApproverAssignmentService;
use ADCT\ParishIntake\WordPress\Directory\DirectoryImportService;
use ADCT\ParishIntake\WordPress\Directory\WordPressDirectorySnapshotCache;
use ADCT\ParishIntake\WordPress\Directory\WordPressDirectorySnapshotLoader;
use ADCT\ParishIntake\WordPress\Directory\WordPressDirectoryVersionStore;
use ADCT\ParishIntake\WordPress\Events\EventEditor;
use ADCT\ParishIntake\WordPress\Events\EventListingGeneration;
use ADCT\ParishIntake\WordPress\Events\EventOccurrenceHooks;
use ADCT\ParishIntake\WordPress\Events\EventPostType;
use ADCT\ParishIntake\WordPress\Events\EventTypeKeywords;
use ADCT\ParishIntake\WordPress\Events\PlaceCoordinateLookup;
use ADCT\ParishIntake\WordPress\Events\PublicEventListing;
use ADCT\ParishIntake\WordPress\Events\PublicEventPage;
use ADCT\ParishIntake\WordPress\Events\PublicIcsFeed;
use ADCT\ParishIntake\WordPress\Events\WordPressEventOccurrenceMaintenance;
use ADCT\ParishIntake\WordPress\Export\StaticReportGenerator;
use ADCT\ParishIntake\WordPress\Http\WordPressHttpClient;
use ADCT\ParishIntake\WordPress\Ingestion\ProtectedInboundMailStorage;
use ADCT\ParishIntake\WordPress\Ingestion\WordPressConfirmationEmailJobSource;
use ADCT\ParishIntake\WordPress\Ingestion\WordPressConfirmationEmailResendSource;
use ADCT\ParishIntake\WordPress\Jobs\HealthAlerts;
use ADCT\ParishIntake\WordPress\Jobs\OcrSettings;
use ADCT\ParishIntake\WordPress\Jobs\RetentionCleanupJob;
use ADCT\ParishIntake\WordPress\Jobs\RetentionSettings;
use ADCT\ParishIntake\WordPress\Jobs\WordPressInboundMessageProcessingFailureLogger;
use ADCT\ParishIntake\WordPress\Jobs\WordPressJobLock;
use ADCT\ParishIntake\WordPress\Jobs\WordPressJobScheduler;
use ADCT\ParishIntake\WordPress\Jobs\WordPressJobStateStore;
use ADCT\ParishIntake\WordPress\Mail\WordPressMailDeliveryAdapter;
use ADCT\ParishIntake\WordPress\Mail\WordPressMailQueueImmediateDispatch;
use ADCT\ParishIntake\WordPress\Mail\WordPressTestModeRecipientPolicy;
use ADCT\ParishIntake\WordPress\Ocr\LazyOcrProvider;
use ADCT\ParishIntake\WordPress\Ocr\OcrSpaceProvider;
use ADCT\ParishIntake\WordPress\Ocr\WordPressImageOcrExtractionStore;
use ADCT\ParishIntake\WordPress\Ocr\WordPressOcrCallGate;
use ADCT\ParishIntake\WordPress\Pdf\PrinsFrankPdfTextExtractor;
use ADCT\ParishIntake\WordPress\Pdf\WordPressAttachmentExtractionStore;
use ADCT\ParishIntake\WordPress\Publishing\WordPressEventMeta;
use ADCT\ParishIntake\WordPress\Publishing\WordPressMediaLibraryGateway;
use ADCT\ParishIntake\WordPress\Publishing\WordPressPublicationStore;
use ADCT\ParishIntake\WordPress\Publishing\WordPressSourceMaterialStore;
use ADCT\ParishIntake\WordPress\Security\WordPressSecretResolver;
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

    public function roleInstaller(): VersionedRoleInstaller
    {
        return $this->once(__FUNCTION__, static fn () => new VersionedRoleInstaller(
            new RoleInstaller(new WordPressRoleCapabilityStore()),
            new WordPressRoleVersionStore()
        ));
    }

    public function httpClient(): WordPressHttpClient
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressHttpClient());
    }

    public function secrets(): WordPressSecretResolver
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressSecretResolver());
    }

    public function storage(): ProtectedInboundMailStorage
    {
        return $this->once(__FUNCTION__, static fn () => new ProtectedInboundMailStorage());
    }

    public function rateLimitStore(): WordPressActionTokenRateLimitStore
    {
        return $this->once(__FUNCTION__, fn () => new WordPressActionTokenRateLimitStore($this->database()));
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

    public function occurrences(): OccurrenceRepository
    {
        return $this->once(__FUNCTION__, fn () => new OccurrenceRepository($this->database()));
    }

    public function inboundMessageStore(): WordPressInboundMessageStore
    {
        return $this->once(__FUNCTION__, fn () => new WordPressInboundMessageStore(
            $this->database(),
            $this->inboundMessages(),
            $this->attachments(),
            RetentionSettings::current(...)
        ));
    }

    public function processedMailboxMessages(): WordPressProcessedMailboxMessageStore
    {
        return $this->once(__FUNCTION__, fn () => new WordPressProcessedMailboxMessageStore($this->database()));
    }

    public function directorySnapshots(): CachedDirectorySnapshotProvider
    {
        return $this->once(__FUNCTION__, fn () => new CachedDirectorySnapshotProvider(
            $this->directoryVersions(),
            new WordPressDirectorySnapshotCache(),
            new WordPressDirectorySnapshotLoader($this->parishes(), $this->venues(), $this->contacts())
        ));
    }

    public function previewableImages(): WordPressPreviewableImageRepository
    {
        return $this->once(__FUNCTION__, fn () => new WordPressPreviewableImageRepository($this->attachments()));
    }

    public function candidateSourceMessage(): WordPressCandidateSourceMessage
    {
        return $this->once(__FUNCTION__, fn () => new WordPressCandidateSourceMessage($this->candidates()));
    }

    public function sourceHealth(): SourceHealthRecorder
    {
        return $this->once(__FUNCTION__, fn () => new SourceHealthRecorder($this->sources(), $this->clock()));
    }

    // Audit.

    public function auditLog(): AuditLogRepository
    {
        return $this->once(__FUNCTION__, fn () => new AuditLogRepository($this->database(), $this->clock()));
    }

    /** One resolver for every screen that writes a row, so they agree on the actor. */
    public function actorResolver(): ActorResolver
    {
        return $this->once(__FUNCTION__, fn () => $this->auditLog()->actorResolver());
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
            fn () => new AttachmentImageEndpoint($this->previewableImages(), $this->storage())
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
            $this->actorResolver()
        ));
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
                static fn (MailboxConnectionConfig $config): MailboxInterface => new ImapMailbox($config)
            ),
            $this->secrets(),
            $this->clock()
        ));
    }

    /** Resolves a mailbox's IMAP password; shared by polling and retention. */
    private function mailboxPassword(): Closure
    {
        return $this->once(__FUNCTION__, fn () => fn (MailboxSettings $settings): string => $this->secrets()->resolve(
            SecretRegistry::IMAP_PASSWORD,
            $settings->secretScope()
        ));
    }

    /** Opens a mailbox from its settings; shared by polling and retention. */
    private function mailboxFactory(): Closure
    {
        return $this->once(
            __FUNCTION__,
            static fn () => static fn (MailboxSettings $settings, string $password): MailboxInterface => new ImapMailbox(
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
            $this->sources(),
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
            new WordPressEventCandidateStore($this->candidates()),
            new WordPressInboundMessageProcessingFailureLogger(),
            $this->directorySnapshots(),
            $this->clock(),
            new SenderLearningService(
                $this->contactService(),
                new SenderParishSuggester($this->directorySnapshots())
            ),
            pdfTextEnrichment: new PdfTextEnrichmentService(
                new WordPressAttachmentExtractionStore($this->attachments(), $this->clock()),
                new PrinsFrankPdfTextExtractor(),
                $this->storage()
            ),
            // Poster OCR is opt-in; the provider is built per message so reading
            // options and secrets waits for WordPress and settings apply at once.
            ocrTextEnrichment: new OcrTextEnrichmentService(
                new WordPressImageOcrExtractionStore($this->attachments(), $this->clock()),
                new LazyOcrProvider(function (): OcrSpaceProvider {
                    $settings = OcrSettings::current();

                    return new OcrSpaceProvider(
                        $this->secrets()->resolve(SecretRegistry::OCR_API_KEY),
                        $this->httpClient(),
                        new WordPressOcrCallGate(
                            $this->rateLimitStore(),
                            $this->clock(),
                            $settings->isEnabled() ? $settings->dailyCallLimit() : 1
                        )
                    );
                }),
                $this->storage(),
                null,
                null,
                static fn (): bool => OcrSettings::current()->isEnabled()
            )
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
    public function sourceMaterialStore(): WordPressSourceMaterialStore
    {
        return $this->once(__FUNCTION__, fn () => new WordPressSourceMaterialStore(
            $this->attachments(),
            $this->storage(),
            new WordPressMediaLibraryGateway(),
            new WordPressEventMeta(),
            new WordPressActorResolver(),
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
            $this->candidateSourceMessage()
        ));
    }

    /** ADR 0008 point 4: the read-only before/after summary on the event screen. */
    public function changeHistoryBox(): ChangeHistoryBox
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ChangeHistoryBox(new ChangeHistoryRepository($this->database()))
        );
    }

    public function occurrenceMaintenance(): WordPressEventOccurrenceMaintenance
    {
        return $this->once(__FUNCTION__, fn () => new WordPressEventOccurrenceMaintenance(
            $this->occurrences(),
            new OccurrenceExpander($this->timezone(), $this->rruleValidator()),
            $this->clock(),
            function (): void {
                $this->publicEventListing()->invalidate();
            }
        ));
    }

    public function eventOccurrenceHooks(): EventOccurrenceHooks
    {
        return $this->once(__FUNCTION__, fn () => new EventOccurrenceHooks(
            $this->occurrenceMaintenance(),
            $this->clock(),
            $this->timezone()
        ));
    }

    public function candidatePublisher(): CandidatePublisher
    {
        return $this->once(__FUNCTION__, fn () => new CandidatePublisher(
            new WordPressPublicationStore(
                $this->database(),
                $this->candidates(),
                $this->occurrenceMaintenance(),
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

    public function publicEventListing(): PublicEventListing
    {
        return $this->once(__FUNCTION__, fn () => new PublicEventListing(
            $this->clock(),
            new DateTimeZone('Africa/Johannesburg'),
            $this->pluginFile,
            $this->listingGeneration(),
            new SuburbResolver(new PlaceCoordinateLookup($this->database()))
        ));
    }

    public function publicIcsFeed(): PublicIcsFeed
    {
        return $this->once(
            __FUNCTION__,
            fn () => new PublicIcsFeed($this->clock(), $this->listingGeneration(), new IcsCalendar())
        );
    }

    public function publicEventPage(): PublicEventPage
    {
        return $this->once(__FUNCTION__, fn () => new PublicEventPage(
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

    public function mailQueueRepository(): WordPressMailQueueRepository
    {
        return $this->once(__FUNCTION__, fn () => new WordPressMailQueueRepository($this->database()));
    }

    public function mailRecipientPolicy(): WordPressTestModeRecipientPolicy
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressTestModeRecipientPolicy());
    }

    public function mailQueueSenderJob(): MailQueueSenderJob
    {
        return $this->once(__FUNCTION__, fn () => new MailQueueSenderJob(new MailQueueDispatcher(
            $this->mailQueueRepository(),
            new WordPressMailDeliveryAdapter(),
            $this->mailRecipientPolicy(),
            $this->clock(),
            self::mailQueueConfiguration()
        )));
    }

    /** The capped outbound mail queue; every plugin email goes through it. */
    public function mailer(): MailQueueService
    {
        return $this->once(__FUNCTION__, fn () => new MailQueueService(
            $this->mailQueueRepository(),
            $this->mailRecipientPolicy(),
            $this->clock(),
            new WordPressMailQueueImmediateDispatch($this->jobRunner(), $this->mailQueueSenderJob())
        ));
    }

    public function outboundMailPage(): OutboundMailPage
    {
        return $this->once(__FUNCTION__, fn () => new OutboundMailPage($this->mailQueueRepository()));
    }

    /**
     * Shared by the preview job and the resend service so a resend renders
     * exactly the document the parish already has.
     */
    public function confirmationRenderer(): ConfirmationEmailRenderer
    {
        return $this->once(__FUNCTION__, fn () => new ConfirmationEmailRenderer(
            $this->timezone(),
            $this->confidenceOption(
                'adct_parish_intake_field_confidence_threshold',
                ConfidenceScoringStage::DEFAULT_FIELD_THRESHOLD
            )
        ));
    }

    public function confirmationLinks(): WordPressConfirmationActionLinkProvider
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressConfirmationActionLinkProvider());
    }

    public function confirmationPreviewJob(): ConfirmationEmailPreviewJob
    {
        return $this->once(__FUNCTION__, fn () => new ConfirmationEmailPreviewJob(
            new WordPressConfirmationEmailJobSource(
                $this->database(),
                $this->contacts(),
                $this->storage(),
                $this->headerParser(),
                $this->timezone()
            ),
            new ConfirmationEmailPreviewService(
                $this->actionTokenService(),
                $this->confirmationLinks(),
                $this->mailer(),
                $this->mailQueueRepository(),
                $this->confirmationRenderer()
            ),
            $this->clock()
        ));
    }

    /** The review screen's "Resend confirmation" service (#176). */
    public function confirmationResendService(): ConfirmationEmailResendService
    {
        return $this->once(__FUNCTION__, fn () => new ConfirmationEmailResendService(
            $this->clock(),
            $this->mailer(),
            new ConfirmationEmailComposer(
                $this->actionTokenService(),
                $this->confirmationLinks(),
                $this->confirmationRenderer()
            ),
            $this->mailQueueRepository(),
            new WordPressConfirmationEmailResendSource(
                $this->database(),
                $this->reviewQueue(),
                $this->contacts(),
                $this->storage(),
                $this->headerParser(),
                $this->timezone()
            ),
            $this->timezone()
        ));
    }

    // Confirm: action tokens and their handlers.

    public function actionTokenService(): ActionTokenService
    {
        return $this->once(
            __FUNCTION__,
            fn () => new ActionTokenService(new WordPressActionTokenStore($this->database()), $this->clock())
        );
    }

    public function actionTokenRateLimiter(): ActionTokenRateLimiter
    {
        return $this->once(__FUNCTION__, fn () => new ActionTokenRateLimiter(
            $this->rateLimitStore(),
            $this->clock(),
            new WordPressActionTokenRateLimitKeyProvider()
        ));
    }

    /** Every purpose a token can be minted for; ActionTokenPurposeReservationTest reads this block. */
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
                $this->occurrenceMaintenance(),
                $this->listingGeneration(),
                $this->timezone()
            ));
            // ADR 0008 point 4: a separate token from Revert, so the two cannot be confused.
            $handlers->register(new UnpublishEventHandler(
                $database,
                $recipients,
                $this->mailer(),
                $clock,
                $this->occurrenceMaintenance(),
                $this->listingGeneration(),
                $this->timezone()
            ));
            // ADR 0007: the magic link that signs a dean in.
            $handlers->register(new LoginHandler(ActionTokenPurpose::LOGIN));
            // #169: a dean's per-item or digest choice, by emailed link.
            $handlers->register(new NotifyModeChangeHandler($database, $this->approvers(), $clock));
            // handler registration ends

            return $handlers;
        });
    }

    public function magicLinkLoginRequestPage(): MagicLinkLoginRequestPage
    {
        return $this->once(__FUNCTION__, fn () => new MagicLinkLoginRequestPage(new MagicLinkLoginService(
            $this->actionTokenService(),
            $this->actionTokenRateLimiter(),
            new WordPressLoginSubjectResolver(),
            new WordPressMagicLinkDelivery($this->mailer())
        )));
    }

    public function actionTokenEndpoint(): ActionTokenEndpoint
    {
        return $this->once(__FUNCTION__, fn () => new ActionTokenEndpoint(
            $this->actionTokenService(),
            $this->actionTokenHandlers(),
            new ActionTokenRenewalService(
                $this->actionTokenService(),
                $this->actionTokenRateLimiter(),
                new WordPressActionTokenRenewalDelivery($this->mailer())
            ),
            new ActionTokenImageEndpoint(
                $this->actionTokenService(),
                new CandidateSourceImageResolver($this->previewableImages(), $this->candidateSourceMessage()),
                $this->previewableImages(),
                $this->storage()
            ),
            $this->ocrControl()
        ));
    }

    // Ops: jobs, health and help.

    public function jobStateStore(): WordPressJobStateStore
    {
        return $this->once(__FUNCTION__, static fn () => new WordPressJobStateStore());
    }

    public function jobRunner(): JobRunner
    {
        return $this->once(__FUNCTION__, fn () => new JobRunner(
            new WordPressJobLock(),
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

    public function jobScheduler(): WordPressJobScheduler
    {
        return $this->once(__FUNCTION__, fn () => new WordPressJobScheduler(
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
                    static fn (): ApprovalReminderSettings => (new ApprovalReminderOptionReader())->read()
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
                new OccurrenceExpansionJob($this->occurrenceMaintenance(), $this->clock(), $this->timezone()),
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

    private static function mailQueueConfiguration(): MailQueueConfiguration
    {
        if (! defined('ADCT_PI_MAIL_HOURLY_CAP')) {
            return new MailQueueConfiguration();
        }

        $cap = constant('ADCT_PI_MAIL_HOURLY_CAP');

        if (is_int($cap) || (is_string($cap) && preg_match('/\A\d+\z/D', $cap) === 1)) {
            try {
                return new MailQueueConfiguration((int) $cap);
            } catch (\InvalidArgumentException) {
                // Out of range: fall through to the default.
            }
        }

        error_log(
            '[ADCT Parish Intake] ADCT_PI_MAIL_HOURLY_CAP must be an integer from 1 to 500; using default 100.'
        );

        return new MailQueueConfiguration();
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
