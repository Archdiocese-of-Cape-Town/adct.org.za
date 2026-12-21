<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm {
    require_once __DIR__ . '/../../Support/WordPressCapabilityStubs.php';

    if (! function_exists(__NAMESPACE__ . '\\get_user_by')) {
        function get_user_by(string $field, string $value): \WP_User|false
        {
            return $GLOBALS['adct_test_confirm_users'][strtolower($value)] ?? false;
        }

        function user_can(\WP_User $user, string $capability): bool
        {
            return in_array($capability, $GLOBALS['adct_test_confirm_caps'][$user->ID] ?? [], true);
        }

        function get_permalink(int $post): string
        {
            return 'https://adct.example.test/events/' . $post . '/';
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Confirm {

    use ADCT\ParishIntake\Confirm\ConfirmationDecisionHandler;
    use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
    use ADCT\ParishIntake\Core\Approval\ApprovalRouteSnapshot;
    use ADCT\ParishIntake\Core\Approval\Approver;
    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Core\Events\EventValidator;
    use ADCT\ParishIntake\Core\Ingestion\AuthenticationResult;
    use ADCT\ParishIntake\Core\Ingestion\AuthenticationResults;
    use ADCT\ParishIntake\Core\Ports\ApprovalRouteRepositoryInterface;
    use ADCT\ParishIntake\Publish\PublicationStore;
    use ADCT\ParishIntake\Publish\CandidatePublisher;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
    use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
    use DateTimeZone;
    use DomainException;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    /** ADR 0004/0008: confirm moves a draft to approval, or approves it outright for an eligible approver; deny rejects. */
    final class ConfirmationDecisionHandlerTest extends TestCase
    {
        private const SENDER = 'dean@example.test';

        /** @var array<string, mixed> */
        private array $candidate;

        /** @var array<string, mixed> */
        private array $message;

        private bool $verifiedContact = true;

        private string $eventParish = '11';

        private ?\ADCT\ParishIntake\Publish\PublicationAuthorityInterface $authority = null;

        /** @var list<array<string, string>> */
        private array $queued = [['status' => 'queued', 'recipient' => self::SENDER, 'group_key' => 'confirmation:901']];

        /** @var list<string> */
        private array $writes = [];

        /** @var list<int> */
        private array $published = [];

        /** @var list<int> every publish attempted, including those that failed */
        private array $attempted = [];

        /** @var list<int> candidate ids whose publication throws */
        private array $failing = [];

        /** @var list<array<string, mixed>> further drafts of the same message */
        private array $otherDrafts = [];

        private MemoryTokenStore $tokens;

        protected function setUp(): void
        {
            $this->tokens = new MemoryTokenStore();
            $this->candidate = ['id' => '7', 'message_id' => '901', 'parish_id' => '11', 'status' => 'draft', 'match_kind' => 'new', 'fields' => '{"title":"Harvest lunch","event_date":"2027-03-07","parish_id":11}', 'notes' => '[]'];
            $this->message = ['confirmation_status' => 'queued', 'sender_email' => self::SENDER, 'auth_results' => null];
            $GLOBALS['adct_test_confirm_users'] = [self::SENDER => new \WP_User(101, self::SENDER)];
            $GLOBALS['adct_test_confirm_caps'] = [101 => [Capabilities::APPROVE_DEANERY]];
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_confirm_users'], $GLOBALS['adct_test_confirm_caps']);
        }

        /** ADR 0008 point 3: the deanery's own approver confirming their own new event approves and publishes it. */
        public function testAnApproverConfirmingTheirOwnNewEventSelfApprovesAndPublishes(): void
        {
            $outcome = $this->confirm();

            self::assertSame('Thank you. Your event has been approved and published.', $outcome->message);
            self::assertSame(['https://adct.example.test/events/34/'], $outcome->eventUrls);
            self::assertSame([7], $this->published);
            self::assertStringContainsString('approved_via = %s', $this->write('UPDATE'));
            self::assertStringContainsString('"awaiting_approval","dean@example.test"', $this->write('UPDATE'));
            self::assertStringContainsString('"self"', $this->write('UPDATE'));
            self::assertStringContainsString('\"approved_via\":\"self\",\"unknown_sender\":false', $this->write('INSERT'));
            self::assertSame(['START TRANSACTION', 'COMMIT'], [$this->writes[0], end($this->writes)]);
        }

        public function testAnArchdioceseReviewerSelfApprovesWithoutADeaneryRoute(): void
        {
            $GLOBALS['adct_test_confirm_caps'] = [101 => [Capabilities::REVIEW]];

            $this->confirm(routed: false);

            self::assertSame([7], $this->published);
        }

        /** Anything short of an eligible approver confirming a clean new event only moves it to the approval queues. */
        #[DataProvider('notSelfApproved')]
        public function testOtherConfirmationsWaitForAnApprover(callable $arrange): void
        {
            $arrange($this);
            $outcome = $this->confirm();

            self::assertSame('Thank you, your dean or the archdiocese will approve it shortly.', $outcome->message);
            self::assertSame([], $this->published);
            self::assertStringContainsString('approved_by = NULL, approved_at = NULL, approved_via = NULL', $this->write('UPDATE'));
            self::assertStringContainsString('"awaiting_approval"', $this->write('UPDATE'));
        }

        /** @return iterable<string, array{callable(self): void}> */
        public static function notSelfApproved(): iterable
        {
            yield 'not an approver' => [static function (self $test): void {
                $GLOBALS['adct_test_confirm_caps'] = [101 => []];
            }];
            yield 'approver of another deanery' => [static function (self $test): void {
                $test->candidate['parish_id'] = '12';
                $test->candidate['fields'] = '{"title":"Harvest lunch"}';
            }];
            yield 'inactive account' => [static function (self $test): void {
                $GLOBALS['adct_test_confirm_users'] = [self::SENDER => new \WP_User(101, self::SENDER, 1)];
            }];
            yield 'reported DMARC failure' => [static function (self $test): void {
                $test->message['auth_results'] = (new AuthenticationResults([new AuthenticationResult('dmarc', 'fail', 'mx.example.test', true)]))->toJson();
            }];
            yield 'a change, not a new event' => [static function (self $test): void {
                $test->candidate['match_kind'] = 'update';
            }];
            // Review finding 13: a self-approval commits before publishing, so it must be able to publish.
            yield 'no readable date' => [static function (self $test): void {
                $test->candidate['fields'] = '{"title":"Harvest lunch","parish_id":11}';
            }];
            yield 'a date that could not be read' => [static function (self $test): void {
                $test->candidate['notes'] = '["unparsed_date_candidate:next Sunday week"]';
            }];
            yield 'no title' => [static function (self $test): void {
                $test->candidate['fields'] = '{"event_date":"2027-03-07","parish_id":11}';
            }];
            yield 'match still needs review' => [static function (self $test): void {
                $test->candidate['fields'] = '{"title":"Harvest lunch","match_review_required":true}';
            }];
        }

        /** ADR 0036 (#200): a verified contact who is not an approver confirms a change to a published event. */
        public function testAVerifiedContactsConfirmedChangeIsApprovedAndPublishedByTheAuthority(): void
        {
            $this->asContactChange();
            $this->authority = new \ADCT\ParishIntake\Publish\VerifiedContactPublicationAuthority();

            $outcome = $this->confirm();

            self::assertSame([7], $this->published);
            self::assertSame('Thank you. Your change is now on the events page.', $outcome->message);
            self::assertStringContainsString('"contact_change"', $this->write('UPDATE'));
            self::assertStringContainsString('\"approved_via\":\"contact_change\"', $this->write('INSERT'));
        }

        /** A bulletin with one change and one new event: only the change goes live, and the page says so. */
        public function testAMixedConfirmationSaysWhatStillWaits(): void
        {
            $this->asContactChange();
            $this->authority = new \ADCT\ParishIntake\Publish\VerifiedContactPublicationAuthority();
            $this->otherDrafts = [['id' => '8', 'match_kind' => 'new', 'match_event_id' => null] + $this->candidate];
            $binding = new ActionTokenBinding(ActionTokenPurpose::CONFIRM, 'inbound_message', 901, self::SENDER);

            $outcome = $this->handler(ActionTokenPurpose::CONFIRM)
                ->performAtomic($binding, $this->service()->issue($binding)->token(), $this->service(), '');

            self::assertSame([7], $this->published);
            self::assertSame(
                'Thank you. Your change is now on the events page. The rest will be checked by your dean or the archdiocese shortly.',
                $outcome->message
            );
        }

        /** @return iterable<string, array{callable(self): void}> */
        public static function notContactApproved(): iterable
        {
            yield 'the review-required policy' => [static function (self $test): void {
                $test->authority = new \ADCT\ParishIntake\Publish\ReviewRequiredPublicationAuthority();
            }];
            yield 'no policy wired' => [static function (self $test): void {
                $test->authority = null;
            }];
            yield 'sender not verified for the parish' => [static function (self $test): void {
                $test->verifiedContact = false;
            }];
            yield 'reported DMARC failure' => [static function (self $test): void {
                $test->message['auth_results'] = (new AuthenticationResults([new AuthenticationResult('dmarc', 'fail', 'mx.example.test', true)]))->toJson();
            }];
            yield 'the live event moved to another parish' => [static function (self $test): void {
                $test->eventParish = '12';
            }];
            yield 'a new event, not a change' => [static function (self $test): void {
                $test->candidate['match_kind'] = 'new';
                $test->candidate['match_event_id'] = null;
            }];
            yield 'match still needs review' => [static function (self $test): void {
                $test->candidate['fields'] = '{"title":"Harvest lunch","event_date":"2027-03-07","parish_id":11,"match_review_required":true}';
            }];
            yield 'an AI-filled key field' => [static function (self $test): void {
                $test->candidate['fields'] = '{"title":"Harvest lunch","event_date":"2027-03-07","parish_id":11,"venue":"Hall","ai_fields_filled":["venue"]}';
            }];
            yield 'no readable date' => [static function (self $test): void {
                $test->candidate['fields'] = '{"title":"Harvest lunch","parish_id":11}';
            }];
        }

        /** @param callable(self): void $arrange */
        #[DataProvider('notContactApproved')]
        public function testOtherChangesFromAContactStillWaitForAnApprover(callable $arrange): void
        {
            $this->asContactChange();
            $this->authority = new \ADCT\ParishIntake\Publish\VerifiedContactPublicationAuthority();
            $arrange($this);

            $outcome = $this->confirm();

            self::assertSame('Thank you, your dean or the archdiocese will approve it shortly.', $outcome->message);
            self::assertSame([], $this->published);
            self::assertStringContainsString('approved_by = NULL, approved_at = NULL, approved_via = NULL', $this->write('UPDATE'));
        }

        private function asContactChange(): void
        {
            // A parish contact, not an approver, sending a change to event 34.
            $GLOBALS['adct_test_confirm_caps'] = [101 => []];
            $this->candidate['match_kind'] = 'update';
            $this->candidate['match_event_id'] = '34';
        }

        public function testAnUnknownSenderIsFlaggedForTheApprover(): void
        {
            $GLOBALS['adct_test_confirm_caps'] = [101 => []];
            $this->verifiedContact = false;
            $this->confirm();

            self::assertStringContainsString('[\"unknown_sender\"]', $this->write('UPDATE'));
            self::assertStringContainsString('\"unknown_sender\":true', $this->write('INSERT'));
        }

        public function testDenyRejectsTheDraftWithTheReason(): void
        {
            $outcome = $this->handler(ActionTokenPurpose::DENY)->performAtomic($this->binding(ActionTokenPurpose::DENY), $this->token(ActionTokenPurpose::DENY), $this->service(), 'Wrong date');

            self::assertSame('Your decision has been recorded. Thank you.', $outcome->message);
            self::assertSame([], $this->published);
            self::assertStringContainsString('"rejected","dean@example.test"', $this->write('UPDATE'));
            self::assertStringContainsString('"Wrong date"', $this->write('UPDATE'));
            self::assertStringContainsString('"submitter_denied"', $this->write('INSERT'));
        }

        /** Only a preview actually queued to this recipient under `confirmation:<message>` can be acted on. */
        public function testWithoutADeliverablePreviewNothingChangesAndTheTokenStaysUsable(): void
        {
            $original = ['group_key' => 'confirmation:901'];
            foreach ([
                [],
                [['status' => 'queued', 'recipient' => 'someone@example.test'] + $original],
                [['status' => 'failed', 'recipient' => self::SENDER] + $original],
                // A reply preview to this address does not stand in for a missing original.
                [['status' => 'queued', 'recipient' => self::SENDER, 'group_key' => 'confirmation-reply:901:55']],
                // Nor does a reply preview sent to someone else.
                [['status' => 'queued', 'recipient' => 'office@example.test'] + $original, ['status' => 'queued', 'recipient' => 'other@example.test', 'group_key' => 'confirmation-reply:901:55']],
            ] as $queued) {
                $this->queued = $queued;
                $this->writes = [];
                try {
                    $this->confirm();
                    self::fail('A confirmation without a deliverable preview was accepted.');
                } catch (DomainException $refusal) {
                    self::assertSame('This event does not have a deliverable confirmation preview.', $refusal->getMessage());
                }
                self::assertSame(['START TRANSACTION', 'ROLLBACK'], $this->writes);
            }
            foreach ($this->tokens->records as $record) {
                self::assertNull($record->usedAt);
            }
        }

        /**
         * Review findings 4 and 14: the Confirm and Deny links of a reviewer's Resend work even though the original
         * preview was never delivered (suppressed, failed or pruned), which is the usual reason to resend.
         */
        public function testALinkFromAResendWorksWhenTheOriginalPreviewWasNeverDelivered(): void
        {
            foreach (['failed', 'suppressed', null] as $status) {
                $this->setUp();
                $this->message['confirmation_status'] = $status;
                $this->queued = [
                    ['status' => 'failed', 'recipient' => self::SENDER, 'group_key' => 'confirmation:901'],
                    ['status' => 'queued', 'recipient' => self::SENDER, 'group_key' => 'confirmation-resend:7:20261012091500'],
                ];
                $this->writes = [];

                $this->confirm();

                self::assertStringContainsString('"awaiting_approval"', $this->write('UPDATE'), (string) $status);
            }
            $this->setUp();
            $this->message['confirmation_status'] = 'failed';
            $this->queued = [['status' => 'sent', 'recipient' => self::SENDER, 'group_key' => 'confirmation-resend:7:20261012091500']];
            $outcome = $this->handler(ActionTokenPurpose::DENY)->performAtomic($this->binding(ActionTokenPurpose::DENY), $this->token(ActionTokenPurpose::DENY), $this->service(), 'Wrong date');
            self::assertSame('Your decision has been recorded. Thank you.', $outcome->message);
        }

        /** The resend stands in for the original only for its own candidate, address and delivery. */
        public function testAResendDoesNotVouchForAnotherCandidateAddressOrAFailedMail(): void
        {
            $failedOriginal = ['status' => 'failed', 'recipient' => self::SENDER, 'group_key' => 'confirmation:901'];
            foreach ([
                'another candidate' => ['status' => 'queued', 'recipient' => self::SENDER, 'group_key' => 'confirmation-resend:8:20261012091500'],
                'a prefix of another id' => ['status' => 'queued', 'recipient' => self::SENDER, 'group_key' => 'confirmation-resend:70:20261012091500'],
                'another address' => ['status' => 'queued', 'recipient' => 'other@example.test', 'group_key' => 'confirmation-resend:7:20261012091500'],
                'a failed resend' => ['status' => 'failed', 'recipient' => self::SENDER, 'group_key' => 'confirmation-resend:7:20261012091500'],
                'a suppressed resend' => ['status' => 'suppressed', 'recipient' => self::SENDER, 'group_key' => 'confirmation-resend:7:20261012091500'],
            ] as $case => $resend) {
                $this->setUp();
                $this->message['confirmation_status'] = 'failed';
                $this->queued = [$failedOriginal, $resend];
                $this->writes = [];
                try {
                    $this->confirm();
                    self::fail('Accepted: ' . $case);
                } catch (DomainException $refusal) {
                    self::assertSame('This event does not have a deliverable confirmation preview.', $refusal->getMessage(), $case);
                }
                self::assertSame(['START TRANSACTION', 'ROLLBACK'], $this->writes, $case);
            }
        }

        /**
         * Review finding 13: a Confirm-all of several self-approved drafts publishes every draft that can, and
         * replaying the link finishes whatever is left.
         */
        public function testOneDraftThatCannotPublishDoesNotStopTheOthersOfAConfirmAll(): void
        {
            $this->otherDrafts = [['id' => '8', 'status' => 'draft'] + $this->candidate, ['id' => '9', 'status' => 'draft'] + $this->candidate];
            $this->failing = [7];
            $previousLog = ini_set('error_log', '/dev/null');
            $binding = new ActionTokenBinding(ActionTokenPurpose::CONFIRM, 'inbound_message', 901, self::SENDER);
            $token = $this->service()->issue($binding)->token();

            try {
                $this->handler(ActionTokenPurpose::CONFIRM)->performAtomic($binding, $token, $this->service(), '');
                self::fail('The failed publication was not reported.');
            } catch (DomainException $failure) {
                self::assertStringContainsString('The candidate event is invalid', $failure->getMessage());
            }

            self::assertSame([7, 8, 9], $this->attempted);
            self::assertSame([8, 9], $this->published);
            self::assertSame('COMMIT', $this->writes[array_key_last($this->writes)], 'the confirmations themselves are committed');

            $this->attempted = $this->published = [];
            $stranded = fn (string $id): array => ['id' => $id, 'status' => 'awaiting_approval', 'approved_by' => self::SENDER, 'confirmed_by' => self::SENDER, 'approved_via' => 'self'] + $this->candidate;
            $this->candidate = $stranded('7');
            $this->otherDrafts = [$stranded('8')];
            try {
                $this->handler(ActionTokenPurpose::CONFIRM)->recover($binding);
                self::fail('The failed publication was not reported on recovery.');
            } catch (DomainException) {
            }
            self::assertSame([7, 8], $this->attempted);
            self::assertSame([8], $this->published);
            ini_set('error_log', (string) $previousLog);
        }

        /** ADR 0029: a fresh preview after a reply from another verified contact may be confirmed by that contact. */
        public function testAReplyPreviewToAnotherContactCanBeConfirmedByThem(): void
        {
            $this->queued = [
                ['status' => 'sent', 'recipient' => 'office@example.test', 'group_key' => 'confirmation:901'],
                ['status' => 'queued', 'recipient' => self::SENDER, 'group_key' => 'confirmation-reply:901:55'],
            ];
            $this->message['sender_email'] = 'office@example.test';

            $this->confirm();

            self::assertStringContainsString('awaiting_approval', $this->write('UPDATE'));
            self::assertSame([], $this->published, 'Only the original sender can self-approve.');
        }

        /** ADR 0033: the parish contact's yes to "found on X" is a confirmation only; an approver still decides. */
        public function testAFoundOnYesFromTheVerifiedContactWaitsForAnApproverEvenFromAnApprover(): void
        {
            $this->foundItem();

            $outcome = $this->confirm();

            self::assertSame('Thank you, your dean or the archdiocese will approve it shortly.', $outcome->message);
            self::assertSame([], $this->published);
            self::assertStringContainsString('approved_by = NULL, approved_at = NULL, approved_via = NULL', $this->write('UPDATE'));
            self::assertStringContainsString('"awaiting_approval","dean@example.test"', $this->write('UPDATE'));
            self::assertStringContainsString('\\"unknown_sender\\":false', $this->write('INSERT'));
        }

        public function testAFoundOnAnswerNeedsAVerifiedContactAndAQuestionQueuedToThem(): void
        {
            foreach ([
                'no question to them' => fn () => $this->queued = [['status' => 'queued', 'recipient' => 'office@example.test', 'group_key' => 'found-on:12:7']],
                'question failed' => fn () => $this->queued = [['status' => 'failed', 'recipient' => self::SENDER, 'group_key' => 'found-on:12:7']],
                'no longer verified' => fn () => $this->verifiedContact = false,
            ] as $case => $arrange) {
                $this->setUp();
                $this->foundItem();
                $this->writes = [];
                $arrange();
                try {
                    $this->confirm();
                    self::fail('Accepted: ' . $case);
                } catch (DomainException $refusal) {
                    self::assertSame('This event does not have a deliverable confirmation preview.', $refusal->getMessage(), $case);
                }
                self::assertSame(['START TRANSACTION', 'ROLLBACK'], $this->writes, $case);
            }
            $this->setUp();
            $this->foundItem();
            $this->candidate['source'] = 'ics';
            $this->expectExceptionMessage('A confirmation needs its original inbound message.');
            $this->confirm();
        }

        public function testTheFoundOnPagesAskWhetherToPublish(): void
        {
            $this->foundItem();

            $yes = $this->handler(ActionTokenPurpose::CONFIRM)->preview($this->binding(ActionTokenPurpose::CONFIRM));
            $no = $this->handler(ActionTokenPurpose::DENY)->preview($this->binding(ActionTokenPurpose::DENY));

            self::assertSame(['Publish this event?', 'Yes, publish'], [$yes?->title, $yes?->submitLabel]);
            self::assertStringContainsString('sends it to your dean or the archdiocese for approval', (string) $yes?->summary);
            self::assertSame(['Do not publish this event', 'No, do not publish'], [$no?->title, $no?->submitLabel]);
        }

        private function foundItem(): void
        {
            $this->candidate = ['id' => '7', 'message_id' => null, 'source' => 'rss', 'source_id' => '12', 'parish_id' => '11', 'status' => 'draft', 'match_kind' => 'new', 'fields' => '{"title":"Harvest lunch","event_date":"2027-03-07"}', 'notes' => '[]'];
            $this->queued = [['status' => 'queued', 'recipient' => self::SENDER, 'group_key' => 'found-on:12:7']];
        }

        private function confirm(bool $routed = true): \ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome
        {
            return $this->handler(ActionTokenPurpose::CONFIRM, $routed)
                ->performAtomic($this->binding(ActionTokenPurpose::CONFIRM), $this->token(ActionTokenPurpose::CONFIRM), $this->service(), '');
        }

        private function write(string $prefix): string
        {
            foreach ($this->writes as $sql) {
                if (str_starts_with($sql, $prefix)) {
                    return $sql;
                }
            }
            self::fail('No ' . $prefix . ' was written.');
        }

        /** ADR 0032: the page behind the Confirm link says which values the AI filled in. */
        public function testThePreviewPageMarksFieldsFilledInByAi(): void
        {
            $this->candidate['fields'] = '{"title":"Harvest lunch","event_date":"2027-03-07","venue":"Hall","parish_id":11,"ai_fields_filled":["venue"]}';

            $preview = $this->handler(ActionTokenPurpose::CONFIRM)->preview($this->binding(ActionTokenPurpose::CONFIRM));

            self::assertSame(['Event: Harvest lunch | Date: 2027-03-07 | Venue (filled in by AI, please check): Hall'], $preview?->details);
        }

        private function binding(ActionTokenPurpose $purpose): ActionTokenBinding
        {
            return new ActionTokenBinding($purpose, 'event_candidate', 7, self::SENDER);
        }

        private function token(ActionTokenPurpose $purpose): string
        {
            return $this->service()->issue($this->binding($purpose))->token();
        }

        private function service(): ActionTokenService
        {
            return new ActionTokenService($this->tokens, ConfirmDoubles::clock('2026-10-12 09:15:00'));
        }

        private function handler(ActionTokenPurpose $purpose, bool $routed = true): ConfirmationDecisionHandler
        {
            $database = $this->createStub(DatabaseConnection::class);
            $database->method('prefix')->willReturn('wp_');
            $database->method('prepare')->willReturnCallback(static fn (string $sql, mixed ...$args): string => $sql . ' ' . json_encode($args));
            $database->method('lastError')->willReturn('');
            $database->method('getResults')->willReturnCallback(fn (string $sql): array => str_contains($sql, 'mail_queue') ? $this->queued : [$this->candidate, ...$this->otherDrafts]);
            $database->method('getRow')->willReturnCallback(fn (string $sql): ?array => match (true) {
                str_contains($sql, 'inbound_messages') => $this->message,
                str_contains($sql, 'postmeta') => ['meta_value' => $this->eventParish],
                str_contains($sql, 'parish_id = %d') => $this->verifiedContact ? ['id' => 1] : null,
                default => null,
            });
            $database->method('query')->willReturnCallback(function (string $sql): int {
                $this->writes[] = $sql;

                return 1;
            });
            $routes = $this->createStub(ApprovalRouteRepositoryInterface::class);
            $routes->method('findForParish')->willReturnCallback(static fn (int $parish): ApprovalRouteSnapshot => new ApprovalRouteSnapshot(
                5,
                true,
                $routed && $parish === 11 ? [new Approver(1, 101, self::SENDER, 'Dean', Approver::NOTIFY_EACH, true, true)] : []
            ));
            $store = $this->createStub(PublicationStore::class);
            $store->method('publish')->willReturnCallback(function (int $id): int {
                $this->attempted[] = $id;
                if (in_array($id, $this->failing, true)) {
                    throw new DomainException('The candidate event is invalid: test');
                }
                $this->published[] = $id;

                return 34;
            });

            return new ConfirmationDecisionHandler(
                $purpose,
                $database,
                new ApprovalRouteResolver($routes),
                new CandidatePublisher($store, new EventValidator(new DateTimeZone('Africa/Johannesburg'))),
                ConfirmDoubles::clock('2026-10-12 09:15:00'),
                authority: $this->authority
            );
        }
    }
}
