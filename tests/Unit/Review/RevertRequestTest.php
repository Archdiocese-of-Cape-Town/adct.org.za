<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../Support/WordPressStubs.php';
    require_once __DIR__ . '/../../Support/WordPressCapabilityStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Review {

    use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
    use ADCT\ParishIntake\Core\Approval\ApprovalRouteSnapshot;
    use ADCT\ParishIntake\Core\Approval\Approver;
    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Core\Ports\ApprovalRouteRepositoryInterface;
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Mail\MailerInterface;
    use ADCT\ParishIntake\Infra\Mail\MailPriority;
    use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
    use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
    use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
    use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
    use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenRecord;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
    use ADCT\ParishIntake\Review\Approval\ApprovalRecipients;
    use ADCT\ParishIntake\Review\RevertRequest;
    use DateTimeImmutable;
    use PHPUnit\Framework\TestCase;
    use WP_User;

    /**
     * Review finding: "Ask to revert" must really queue the confirmation email (a REVERT_CHANGE link bound to the
     * change and to the address the dean is an approver at), and say so only when it did.
     */
    final class RevertRequestTest extends TestCase
    {
        private const DEAN_NOTICE_ADDRESS = 'dean.notices@example.test';

        /** @var list<OutboundEmail> */
        private array $enqueued = [];

        /** @var list<ActionTokenRecord> */
        private array $issued = [];

        private MailQueueStatus $status = MailQueueStatus::QUEUED;

        private ?MailQueueRecord $existing = null;

        protected function setUp(): void
        {
            $GLOBALS['adct_test_wp_users'] = [9 => new WP_User(9, 'dean@example.test'), 11 => new WP_User(11, 'reviewer@example.test')];
            $GLOBALS['adct_test_wp_caps'] = [9 => [Capabilities::APPROVE_DEANERY], 11 => [Capabilities::REVIEW]];
            $GLOBALS['adct_test_wp_meta'] = [];
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_wp_users'], $GLOBALS['adct_test_wp_caps'], $GLOBALS['adct_test_wp_meta']);
        }

        public function testTheDeanIsMailedARevertLinkBoundToTheChangeAndTheirNoticeAddress(): void
        {
            self::assertTrue($this->request()->send(41, 5, 9, 'dean@example.test'));

            self::assertCount(1, $this->enqueued);
            $mail = $this->enqueued[0];
            self::assertSame(self::DEAN_NOTICE_ADDRESS, $mail->recipient, 'The notice address, not the account email.');
            self::assertStringContainsString('adct_token=', $mail->textBody);
            self::assertStringContainsString('Revert this change', $mail->htmlBody);
            self::assertMatchesRegularExpression('/\Arevert-request:41:[a-f0-9]{24}:20260924\z/', (string) $mail->groupKey);
            self::assertCount(1, $this->issued);
            $binding = $this->issued[0]->binding;
            self::assertSame(ActionTokenPurpose::REVERT_CHANGE, $binding->purpose);
            self::assertSame(['event_change', 41, self::DEAN_NOTICE_ADDRESS], [$binding->subjectType, $binding->subjectId, $binding->email]);
        }

        public function testAReviewerIsMailedAtTheirAccountAddress(): void
        {
            self::assertTrue($this->request()->send(41, 5, 11, 'Reviewer@Example.test'));

            self::assertSame('reviewer@example.test', $this->enqueued[0]->recipient);
        }

        public function testSomeoneWhoIsNoLongerAnApproverOfTheParishGetsNothingAndIsToldSo(): void
        {
            self::assertFalse($this->request()->send(41, 5, 77, 'gone@example.test'));
            self::assertSame([], $this->enqueued);
            self::assertSame([], $this->issued);
        }

        public function testAMailThatCouldNotBeQueuedIsNeverReportedAsSent(): void
        {
            $this->status = MailQueueStatus::SUPPRESSED;

            self::assertFalse($this->request()->send(41, 5, 9, 'dean@example.test'));
        }

        public function testAQueueFailureIsLoggedAndReportedAsNotSent(): void
        {
            $mailer = $this->createMock(MailerInterface::class);
            $mailer->method('enqueue')->willThrowException(new \RuntimeException('queue down'));

            self::assertFalse($this->request($mailer)->send(41, 5, 9, 'dean@example.test'));
        }

        public function testARepeatedPressTheSameDayFindsTheMailInsteadOfSendingAnother(): void
        {
            $this->existing = $this->record(MailQueueStatus::SENT);

            self::assertTrue($this->request()->send(41, 5, 9, 'dean@example.test'));
            self::assertSame([], $this->enqueued);
            self::assertSame([], $this->issued, 'No second token is minted.');

            $this->existing = $this->record(MailQueueStatus::FAILED);
            self::assertFalse($this->request()->send(41, 5, 9, 'dean@example.test'));
        }

        private function request(?MailerInterface $mailer = null): RevertRequest
        {
            $clock = $this->createMock(ClockInterface::class);
            $clock->method('now')->willReturn(new DateTimeImmutable('2026-09-24 08:00:00'));
            $routes = $this->createMock(ApprovalRouteRepositoryInterface::class);
            $routes->method('findForParish')->willReturn(new ApprovalRouteSnapshot(
                7,
                true,
                [new Approver(4, 9, self::DEAN_NOTICE_ADDRESS, 'Dean Test', Approver::NOTIFY_EACH, true, true)]
            ));
            $store = $this->createMock(ActionTokenStore::class);
            $store->method('create')->willReturnCallback(function (ActionTokenRecord $record): void {
                $this->issued[] = $record;
            });
            $mailer ??= $this->mailer();
            $queue = $this->createMock(MailQueueRepository::class);
            $queue->method('findByRecipientAndGroupKey')->willReturnCallback(fn (): ?MailQueueRecord => $this->existing);

            return new RevertRequest(
                new ApprovalRecipients(new ApprovalRouteResolver($routes)),
                new ActionTokenService($store, $clock),
                $mailer,
                $queue,
                $clock
            );
        }

        private function mailer(): MailerInterface
        {
            $mailer = $this->createMock(MailerInterface::class);
            $mailer->method('enqueue')->willReturnCallback(function (OutboundEmail $email): MailQueueEnqueueResult {
                $this->enqueued[] = $email;

                return new MailQueueEnqueueResult(1, $this->status, false);
            });

            return $mailer;
        }

        private function record(MailQueueStatus $status): MailQueueRecord
        {
            $now = new DateTimeImmutable('2026-09-24 08:00:00');

            return new MailQueueRecord(
                3,
                new OutboundEmail(self::DEAN_NOTICE_ADDRESS, 'Confirm', 'body', 'body', MailPriority::APPROVER_OR_CHANGE, 'revert-request:41:x'),
                $status,
                1,
                $now,
                $now
            );
        }
    }
}
