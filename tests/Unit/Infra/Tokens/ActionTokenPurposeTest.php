<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Tokens;

use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Core\Ports\ApprovalRouteRepositoryInterface;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Ports\OccurrenceMaintenanceInterface;
use ADCT\ParishIntake\Core\Ports\PublicationStoreInterface;
use ADCT\ParishIntake\Core\Publishing\CandidatePublisher;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Review\Approval\ApprovalRecipients;
use ADCT\ParishIntake\Review\Approval\ApprovalDecisionHandler;
use ADCT\ParishIntake\Review\Approval\ApprovalEditHandler;
use ADCT\ParishIntake\Confirm\ConfirmationDecisionHandler;
use ADCT\ParishIntake\Review\Login\LoginHandler;
use ADCT\ParishIntake\WordPress\Auth\NotifyModeChangeHandler;
use ADCT\ParishIntake\WordPress\Auth\RevertChangeHandler;
use ADCT\ParishIntake\WordPress\Auth\UnpublishEventHandler;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use ADCT\ParishIntake\WordPress\Database\Repository\DeaneryApproverRepository;
use ADCT\ParishIntake\WordPress\Events\EventListingGeneration;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Every ActionTokenPurpose must have a handler (#173: unhandled cases minted dead links).
 */
final class ActionTokenPurposeTest extends TestCase
{
    public function testEveryPurposeIsHandled(): void
    {
        $values = array_map(static fn (ActionTokenPurpose $p): string => $p->value, ActionTokenPurpose::cases());
        $handled = array_keys(self::handledPurposes());
        sort($values);
        sort($handled);

        self::assertSame($values, $handled, 'Register a handler in Context::actionTokenHandlers() for every purpose.');
    }

    /** docs/data-model.md is the human-readable copy of the enum. */
    public function testTheDataModelListsEveryPurpose(): void
    {
        $documentation = self::actionTokenTableSection();

        foreach (ActionTokenPurpose::cases() as $purpose) {
            self::assertStringContainsString(
                '`' . $purpose->value . '`',
                $documentation,
                'docs/data-model.md must list the "' . $purpose->value . '" purpose for the action token table.'
            );
        }
    }

    /** handledPurposes() mirrors the registration block in Context, read as source so it cannot drift. */
    public function testPluginRegistersExactlyTheHandlersThisTestTreatsAsHandled(): void
    {
        $source = self::read('src/WordPress/Context.php');
        $start = strpos($source, '// handler registration begins');
        $end = $start === false ? false : strpos($source, '// handler registration ends', $start);

        self::assertIsInt($start, 'The handler registration block was not found in Context.php.');
        self::assertIsInt($end, 'The end of the handler registration block was not found in Context.php.');

        preg_match_all('/ActionTokenPurpose::([A-Z_]+)/', substr($source, $start, $end - $start), $matches);

        $registered = [];
        foreach ($matches[1] as $case) {
            self::assertTrue(
                defined(ActionTokenPurpose::class . '::' . $case),
                'Context references ActionTokenPurpose::' . $case . ', which is not a case on the enum.'
            );
            $registered[] = constant(ActionTokenPurpose::class . '::' . $case)->value;
        }

        // ApprovalEditHandler, LoginHandler, RevertChangeHandler, UnpublishEventHandler and
        // NotifyModeChangeHandler are registered for their own fixed purposes, so those
        // purposes never appear as a name in the registration block.
        $registered[] = self::editHandler()->purpose()->value;
        $registered[] = self::loginHandler()->purpose()->value;
        $registered[] = self::revertHandler()->purpose()->value;
        $registered[] = self::unpublishHandler()->purpose()->value;
        $registered[] = self::notifyModeHandler()->purpose()->value;

        $registered = array_values(array_unique($registered));
        $expected = array_keys(self::handledPurposes());
        sort($registered);
        sort($expected);

        self::assertSame(
            $expected,
            $registered,
            'Context no longer registers the handlers this test treats as handled, or registers another.'
                . ' Update this test and docs/data-model.md together.'
        );
    }

    /** ADR 0007's 30-minute magic link; every other purpose must still expire. */
    public function testTheLoginPurposeKeepsTheMagicLinkLifetime(): void
    {
        $login = self::loginHandler();

        self::assertSame(
            ActionTokenPurpose::LOGIN,
            $login->purpose(),
            'LoginHandler handles "login".'
        );

        foreach (self::handledPurposes() as $value => $lifetime) {
            self::assertGreaterThan(
                0,
                $lifetime,
                'The "' . $value . '" purpose must still expire, or its tokens would sit in the table forever.'
            );
        }

        self::assertSame(30 * 60, ActionTokenPurpose::LOGIN->defaultLifetimeSeconds());
    }

    /**
     * Builds each real handler the way Context does, so one that stops being constructible fails here.
     *
     * @return array<string, int> purpose value => default lifetime seconds
     */
    private static function handledPurposes(): array
    {
        $clock = self::createStub(ClockInterface::class);
        $database = self::createStub(DatabaseConnectionInterface::class);
        $routes = new ApprovalRouteResolver(self::createStub(ApprovalRouteRepositoryInterface::class));
        $recipients = new ApprovalRecipients($routes);
        $publisher = new CandidatePublisher(
            self::createStub(PublicationStoreInterface::class),
            new EventValidator(new DateTimeZone('Africa/Johannesburg'))
        );

        $handlers = [];
        foreach ([ActionTokenPurpose::CONFIRM, ActionTokenPurpose::DENY] as $purpose) {
            $handler = new ConfirmationDecisionHandler($purpose, $database, $routes, $publisher, $clock);
            $handlers[$handler->purpose()->value] = $purpose->defaultLifetimeSeconds();
        }
        foreach ([ActionTokenPurpose::APPROVE_EVENT, ActionTokenPurpose::REJECT_EVENT] as $purpose) {
            $handler = new ApprovalDecisionHandler(
                $purpose,
                $database,
                $recipients,
                $publisher,
                self::createStub(MailerInterface::class),
                $clock
            );
            $handlers[$handler->purpose()->value] = $purpose->defaultLifetimeSeconds();
        }
        $edit = self::editHandler();
        $handlers[$edit->purpose()->value] = $edit->purpose()->defaultLifetimeSeconds();
        $revert = self::revertHandler();
        $handlers[$revert->purpose()->value] = $revert->purpose()->defaultLifetimeSeconds();
                $unpublish = self::unpublishHandler();
                $handlers[$unpublish->purpose()->value] = $unpublish->purpose()->defaultLifetimeSeconds();
        $login = self::loginHandler();
        $handlers[$login->purpose()->value] = $login->purpose()->defaultLifetimeSeconds();
        $notifyMode = self::notifyModeHandler();
        $handlers[$notifyMode->purpose()->value] = $notifyMode->purpose()->defaultLifetimeSeconds();

        return $handlers;
    }

    private static function loginHandler(): LoginHandler
    {
        return new LoginHandler();
    }

    private static function revertHandler(): RevertChangeHandler
    {
        $clock = self::createStub(ClockInterface::class);

        return new RevertChangeHandler(
            self::createStub(DatabaseConnectionInterface::class),
            new ApprovalRecipients(
                new ApprovalRouteResolver(self::createStub(ApprovalRouteRepositoryInterface::class))
            ),
            self::createStub(MailerInterface::class),
            $clock,
            self::createStub(OccurrenceMaintenanceInterface::class),
            new EventListingGeneration(),
            new DateTimeZone('Africa/Johannesburg')
        );
    }

        private static function unpublishHandler(): UnpublishEventHandler
        {
            $clock = self::createStub(ClockInterface::class);

            return new UnpublishEventHandler(
                self::createStub(DatabaseConnectionInterface::class),
                new ApprovalRecipients(
                    new ApprovalRouteResolver(self::createStub(ApprovalRouteRepositoryInterface::class))
                ),
                self::createStub(MailerInterface::class),
                $clock,
                self::createStub(OccurrenceMaintenanceInterface::class),
                new EventListingGeneration(),
                new DateTimeZone('Africa/Johannesburg')
            );
        }

    private static function editHandler(): ApprovalEditHandler
    {
        return new ApprovalEditHandler(
            self::createStub(DatabaseConnectionInterface::class),
            new ApprovalRecipients(
                new ApprovalRouteResolver(self::createStub(ApprovalRouteRepositoryInterface::class))
            ),
            self::createStub(ClockInterface::class)
        );
    }

    private static function notifyModeHandler(): NotifyModeChangeHandler
    {
        $database = self::createStub(DatabaseConnectionInterface::class);

        return new NotifyModeChangeHandler(
            $database,
            new DeaneryApproverRepository($database),
            self::createStub(ClockInterface::class)
        );
    }

    /**
     * Only the adct_pi_action_tokens section, so an assertion cannot be
     * satisfied by a mention in a different table's description.
     */
    private static function actionTokenTableSection(): string
    {
        $documentation = self::read('docs/data-model.md');
        $start = strpos($documentation, '### `adct_pi_action_tokens`');

        self::assertIsInt($start, 'The adct_pi_action_tokens section was not found in docs/data-model.md.');

        $end = strpos($documentation, '### `adct_pi_action_token_rate_limits`', $start);

        return substr($documentation, $start, ($end === false ? strlen($documentation) : $end) - $start);
    }

    private static function read(string $relativePath): string
    {
        $path = dirname(__DIR__, 4) . '/' . $relativePath;
        $contents = is_file($path) ? file_get_contents($path) : false;

        self::assertIsString($contents, $relativePath . ' could not be read.');

        return $contents;
    }
}
