<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Directory;

use ADCT\ParishIntake\Core\Directory\EmailAddress;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Directory\SenderTrustStateMachine;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Directory\ContactService;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ContactServiceTest extends TestCase
{
    public function testEmailAddressesAreTrimmedLowercaseAndValidated(): void
    {
        self::assertSame('sender@example.test', EmailAddress::normalize(' Sender@Example.Test '));

        foreach (['', 'not-an-email', 'sender@', 'sender@example.test' . str_repeat('x', 190)] as $email) {
            try {
                EmailAddress::normalize($email);
                self::fail('An invalid email address was accepted: ' . $email);
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testTrustStateMachineAllowsOnlySpecifiedTransitions(): void
    {
        $machine = new SenderTrustStateMachine();
        self::assertSame(
            SenderTrust::PENDING,
            $machine->transition(SenderTrust::UNKNOWN, SenderTrust::PENDING)
        );
        self::assertSame(
            SenderTrust::VERIFIED,
            $machine->transition(SenderTrust::PENDING, SenderTrust::VERIFIED)
        );

        foreach ([SenderTrust::UNKNOWN, SenderTrust::PENDING, SenderTrust::VERIFIED] as $state) {
            self::assertSame(SenderTrust::BLOCKED, $machine->transition($state, SenderTrust::BLOCKED));
        }

        self::assertSame(
            SenderTrust::UNKNOWN,
            $machine->transition(SenderTrust::BLOCKED, SenderTrust::UNKNOWN, true)
        );

        foreach ([
            [SenderTrust::UNKNOWN, SenderTrust::VERIFIED, false],
            [SenderTrust::PENDING, SenderTrust::UNKNOWN, false],
            [SenderTrust::VERIFIED, SenderTrust::PENDING, false],
            [SenderTrust::BLOCKED, SenderTrust::UNKNOWN, false],
            [SenderTrust::BLOCKED, SenderTrust::VERIFIED, true],
        ] as [$from, $to, $explicitAdminUnblock]) {
            try {
                $machine->transition($from, $to, $explicitAdminUnblock);
                self::fail(sprintf('The transition %s -> %s was accepted.', $from, $to));
            } catch (DomainException) {
                self::assertTrue(true);
            }
        }
    }

    public function testLookupReturnsEveryParishLinkedToOneNormalisedAddress(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());

        $service->link(11, 'Sender@Example.Test', 'Office', 'Secretary', true);
        $service->link(12, ' sender@example.test ', 'Office', 'Secretary', true);

        $result = $service->lookup('SENDER@EXAMPLE.TEST');

        self::assertSame('sender@example.test', $result->email);
        self::assertSame(SenderTrust::UNKNOWN, $result->trust);
        self::assertSame([11, 12], $result->parishIds);
        self::assertFalse($service->isBlocked('sender@example.test'));
    }

    public function testBlockingAnAddressUpdatesAllParishLinksAndVerificationDoesNotSkipStates(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());
        $email = 'sender@example.test';
        $service->link(11, $email, 'Office', 'Secretary', true);
        $service->link(12, $email, 'Office', 'Secretary', true);

        $service->markPending($email);
        $verified = $service->verify($email);

        self::assertSame(SenderTrust::VERIFIED, $verified->trust);
        self::assertSame('2026-09-24 22:00:00', $store->rows[1]['verified_at']);
        self::assertSame('2026-09-24 22:00:00', $store->rows[2]['verified_at']);

        $blocked = $service->block($email);

        self::assertSame(SenderTrust::BLOCKED, $blocked->trust);
        self::assertTrue($service->isBlocked($email));
        self::assertSame([SenderTrust::BLOCKED, SenderTrust::BLOCKED], array_column($store->rows, 'trust'));
        self::assertSame([null, null], array_column($store->rows, 'verified_at'));

        $service->unblock($email);
        self::assertSame(SenderTrust::UNKNOWN, $service->lookup($email)->trust);
        self::assertFalse($service->isBlocked($email));
    }

    public function testLinkingSameAddressTwiceToOneParishUpdatesInsteadOfDuplicating(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());

        $service->link(11, 'sender@example.test', 'First name', 'Secretary', true);
        $service->link(11, ' SENDER@example.test ', 'Updated name', 'Office', false);

        self::assertCount(1, $store->rows);
        self::assertSame('Updated name', $store->rows[1]['display_name']);
        self::assertSame('Office', $store->rows[1]['role_label']);
        self::assertSame(0, $store->rows[1]['receives_reminders']);
    }

    /** ADR 0030 (review finding): reminders are an explicit opt-in, so a link made without one is off. */
    public function testALinkIsOptedOutOfRemindersUnlessAskedFor(): void
    {
        $store = new FakeParishContactStore();
        (new ContactService($store, new FixedContactClock()))->link(11, 'secretary@example.test');

        self::assertSame(0, $store->rows[1]['receives_reminders']);
        self::assertStringContainsString('receives_reminders tinyint(1) NOT NULL DEFAULT 0,', \ADCT\ParishIntake\Core\Database\SchemaDefinitions::statements()['adct_pi_parish_contacts']);
    }

    public function testNewLinksInheritTheAddressTrustAndOfficialImportsOnlyVerifyNewAddresses(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());

        $service->link(11, 'sender@example.test', 'Office', 'Secretary', true);
        $service->markPending('sender@example.test');
        $service->linkOfficial(12, 'sender@example.test');

        self::assertSame(
            [SenderTrust::PENDING, SenderTrust::PENDING],
            array_column($store->rows, 'trust')
        );

        $service->linkOfficial(13, 'new-office@example.test');

        self::assertSame(SenderTrust::VERIFIED, $service->lookup('new-office@example.test')->trust);
    }

    public function testPendingLinksStayPendingUntilAnApproverConfirmsThem(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());

        $service->linkPending(11, 'sender@example.test', 'Office', 'Secretary');

        self::assertSame(SenderTrust::PENDING, $service->lookup('sender@example.test')->trust);
        self::assertSame(0, $store->rows[1]['receives_reminders']);
        self::assertNull($store->rows[1]['verified_at']);
    }

    public function testPendingLinksRefuseToCreateIfTheAddressBecomesKnownDuringTheSecondRead(): void
    {
        $store = new ChangingParishContactStore();
        $service = new ContactService($store, new FixedContactClock());

        $result = $service->linkPending(11, 'sender@example.test', 'Office', 'Secretary');

        self::assertSame(SenderTrust::VERIFIED, $result->trust);
        self::assertSame([], $store->rows);
        self::assertSame(2, $store->findByEmailCalls);
    }

    public function testPendingLinksRefuseToOverwriteTrustIfAnotherWriterWinsAfterTheFinalRead(): void
    {
        $store = new RacingParishContactStore();
        $service = new ContactService($store, new FixedContactClock());

        $result = $service->linkPending(11, 'sender@example.test', 'Office', 'Secretary');

        self::assertSame(SenderTrust::VERIFIED, $result->trust);
        self::assertCount(1, $store->rows);
        self::assertSame(SenderTrust::VERIFIED, $store->rows[1]['trust']);
        self::assertSame('sender@example.test', $store->rows[1]['email']);
    }

    public function testChangingALinkEmailUsesExistingAddressTrustAndDeduplicatesParishLinks(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());
        $service->link(11, 'old@example.test', 'Office', 'Secretary', true);
        $service->link(11, 'new@example.test', 'Existing', 'Office', false);
        $service->markPending('new@example.test');

        $link = $store->findByEmail('old@example.test')[0];
        $service->updateLink(
            (int) $link['id'],
            11,
            'new@example.test',
            'Updated',
            'Secretary',
            true
        );

        self::assertSame([], $store->findByEmail('old@example.test'));
        self::assertCount(1, $store->findByEmail('new@example.test'));
        self::assertSame(SenderTrust::PENDING, $store->findByEmail('new@example.test')[0]['trust']);
        self::assertSame('Updated', $store->findByEmail('new@example.test')[0]['display_name']);
    }

    public function testBlockedAddressCannotLoseItsLastLinkWithoutAnExplicitUnblock(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());
        $service->link(11, 'blocked@example.test', 'Office', 'Secretary', true);
        $service->block('blocked@example.test');

        foreach (['remove', 'change-email'] as $operation) {
            try {
                if ($operation === 'remove') {
                    $service->removeLink(1, 11);
                } else {
                    $service->updateLink(1, 11, 'new@example.test', 'Office', 'Secretary', true);
                }

                self::fail('A blocked address lost its only parish link without being unblocked.');
            } catch (DomainException) {
                self::assertSame(SenderTrust::BLOCKED, $service->lookup('blocked@example.test')->trust);
            }
        }

        $service->unblock('blocked@example.test');
        $service->updateLink(1, 11, 'new@example.test', 'Office', 'Secretary', true);

        self::assertSame([], $store->findByEmail('blocked@example.test'));
        self::assertSame([11], $service->lookup('new@example.test')->parishIds);
    }

    public function testLearningAndConfirmingAnUnlinkedSenderIsIdempotentAndNeverTrustsAGuess(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());
        $service->learnPending(' Sender@Example.Test ', 11, 'signature');
        $service->learnPending('sender@example.test', 12, 'body');

        self::assertCount(1, $store->rows);
        self::assertSame(SenderTrust::PENDING, $service->lookup('sender@example.test')->trust);
        self::assertSame([], $service->lookup('sender@example.test')->parishIds);
        self::assertSame(11, $store->rows[1]['suggested_parish_id']);

        $service->confirmPending(12, 'sender@example.test');
        $service->confirmPending(12, 'SENDER@example.test');
        self::assertCount(1, $store->rows);
        self::assertSame([12], $service->lookup('sender@example.test')->parishIds);
        self::assertSame(SenderTrust::VERIFIED, $service->lookup('sender@example.test')->trust);

        $service->learnPending('sender@example.test', 11, 'signature');
        self::assertSame(SenderTrust::VERIFIED, $service->lookup('sender@example.test')->trust);
        $service->link(11, 'sender@example.test');
        self::assertSame([11, 12], $service->lookup('sender@example.test')->parishIds);
        $service->block('sender@example.test');
        $service->learnPending('sender@example.test', 12, 'parser');
        self::assertSame(SenderTrust::BLOCKED, $service->lookup('sender@example.test')->trust);
        $this->expectException(DomainException::class);
        $service->confirmPending(11, 'sender@example.test');
    }

    public function testEveryParishSuggestionSourceRemainsUnlinkedAndPending(): void
    {
        foreach (['signature', 'parser', 'body', 'domain'] as $source) {
            $store = new FakeParishContactStore();
            $service = new ContactService($store, new FixedContactClock());
            $result = $service->learnPending('sender@example.test', 11, $source);

            self::assertSame(SenderTrust::PENDING, $result->trust, $source);
            self::assertSame([], $result->parishIds, $source);
            self::assertNull($store->rows[1]['verified_at'], $source);
            self::assertSame($source, $store->rows[1]['suggestion_source']);
            self::assertSame(11, $store->rows[1]['suggested_parish_id']);
        }
    }

    public function testConfirmingALearnedSenderKeepsRemindersOffUntilAnOperatorOptsIn(): void
    {
        $store = new FakeParishContactStore();
        $service = new ContactService($store, new FixedContactClock());
        $service->learnPending('sender@example.test', 11, 'signature');

        self::assertSame(0, (int) $store->rows[1]['receives_reminders']);

        $service->confirmPending(12, 'sender@example.test');

        self::assertSame(SenderTrust::VERIFIED, $service->lookup('sender@example.test')->trust);
        $confirmed = $store->findForParish(12);
        self::assertCount(1, $confirmed);
        self::assertSame(
            0,
            (int) $confirmed[0]['receives_reminders'],
            'Confirming a learned sender must not silently opt it into reminders.'
        );

        $service->updateLink((int) $confirmed[0]['id'], 12, 'sender@example.test', '', '', true);
        self::assertSame(1, (int) $store->findForParish(12)[0]['receives_reminders']);
    }

    public function testBlockedUnlinkedSenderCanOnlyBeRelearnedAfterExplicitUnblock(): void
    {
        $service = new ContactService(new FakeParishContactStore(), new FixedContactClock());
        $service->learnPending('sender@example.test');
        $service->block('sender@example.test');
        $service->learnPending('sender@example.test');
        self::assertSame(SenderTrust::BLOCKED, $service->lookup('sender@example.test')->trust);
        $service->unblock('sender@example.test');
        $service->learnPending('sender@example.test');
        self::assertSame(SenderTrust::PENDING, $service->lookup('sender@example.test')->trust);
    }

    public function testRecordAuditsTheAddressTrustAndParishAgainstTheGivenContactRow(): void
    {
        $store = new FakeParishContactStore();
        $writer = new RecordingAuditWriter();
        $service = new ContactService($store, new FixedContactClock(), $writer, new ActorResolver(static fn (): string => 'dean@example.test'));
        $service->link(12, 'someone@example.test');
        $service->block('someone@example.test');

        $service->record(AuditAction::CONTACT_BLOCKED, ' Someone@Example.Test ', 12, 34);

        self::assertSame([[
            'actor' => 'dean@example.test',
            'action' => AuditAction::CONTACT_BLOCKED,
            'subjectType' => AuditSubjectType::PARISH_CONTACT,
            'subjectId' => 34,
            'details' => ['email' => 'someone@example.test', 'parish_id' => 12, 'trust' => SenderTrust::BLOCKED],
        ]], $writer->writes);
    }

    /**
     * The fix: a link added from a parish screen used to be audited with subject 0, and one confirmed on the
     * Senders screen against the address's first row, so neither showed on that parish's Activity tab. Without
     * an explicit row the audit now finds the address's link to that parish.
     */
    public function testRecordWithoutARowAuditsTheAddressLinkToThatParish(): void
    {
        $store = new FakeParishContactStore();
        $writer = new RecordingAuditWriter();
        $service = new ContactService($store, new FixedContactClock(), $writer, new ActorResolver(static fn (): string => 'dean@example.test'));
        $service->link(11, 'office@example.test');
        $service->link(12, 'office@example.test');
        $secondParishRow = (int) $store->findForParish(12)[0]['id'];

        $service->record(AuditAction::CONTACT_LINKED, 'office@example.test', 12);
        $service->record(AuditAction::CONTACT_VERIFIED, 'office@example.test');

        self::assertSame(2, $secondParishRow);
        self::assertSame($secondParishRow, $writer->writes[0]['subjectId']);
        self::assertSame(1, $writer->writes[1]['subjectId'], 'With no parish the first row of the address is the subject.');
    }

    /** An address can be blocked before it has any row; the address is then only in the details. */
    public function testRecordForAnAddressWithNoRowUsesSubjectZero(): void
    {
        $writer = new RecordingAuditWriter();
        $service = new ContactService(new FakeParishContactStore(), new FixedContactClock(), $writer, new ActorResolver(static fn (): string => 'dean@example.test'));

        $service->record(AuditAction::CONTACT_BLOCKED, 'someone@example.test');

        self::assertSame(0, $writer->writes[0]['subjectId']);
        self::assertNull($writer->writes[0]['details']['parish_id']);
        self::assertSame(SenderTrust::UNKNOWN, $writer->writes[0]['details']['trust']);
    }

    /** The actor is read per row: screens act on a later request than the one that built the object graph. */
    public function testRecordReadsTheActorForEachRow(): void
    {
        $writer = new RecordingAuditWriter();
        $calls = 0;
        $actor = new ActorResolver(static function () use (&$calls): string {
            return ++$calls === 1 ? 'first@example.test' : 'second@example.test';
        });
        $service = new ContactService(new FakeParishContactStore(), new FixedContactClock(), $writer, $actor);

        $service->record(AuditAction::CONTACT_VERIFIED, 'a@example.test');
        $service->record(AuditAction::CONTACT_BLOCKED, 'b@example.test');

        self::assertSame(['first@example.test', 'second@example.test'], array_column($writer->writes, 'actor'));
    }

    /** By the time the row is written the change has committed, so a failed write is logged, not thrown. */
    public function testRecordLogsAFailedWriteInsteadOfBreakingTheScreen(): void
    {
        $GLOBALS['adct_directory_log'] = [];
        $service = new ContactService(new FakeParishContactStore(), new FixedContactClock(), new RecordingAuditWriter(failing: true), new ActorResolver(static fn (): string => 'dean@example.test'));

        $service->record(AuditAction::CONTACT_BLOCKED, 'someone@example.test');

        self::assertStringContainsString('The contact audit row could not be written', implode("\n", $GLOBALS['adct_directory_log']));
        unset($GLOBALS['adct_directory_log']);
    }

    public function testRecordIsANoOpWithoutAnAuditWriter(): void
    {
        $store = new FakeParishContactStore();
        (new ContactService($store, new FixedContactClock()))->record(AuditAction::CONTACT_BLOCKED, 'someone@example.test');

        self::assertSame([], $store->rows);
    }
}

final class RecordingAuditWriter extends AuditLogRepository
{
    /** @var list<array{actor: string, action: AuditAction, subjectType: string, subjectId: int, details: array<string, mixed>}> */
    public array $writes = [];

    public function __construct(private bool $failing = false)
    {
    }

    public function write(string $actor, AuditAction $action, string $subjectType, int $subjectId, array $details): int
    {
        if ($this->failing) {
            throw new RuntimeException('The audit record could not be saved.');
        }
        $this->writes[] = compact('actor', 'action', 'subjectType', 'subjectId', 'details');

        return count($this->writes);
    }
}

class FakeParishContactStore extends ParishContactRepository
{
    public function __construct()
    {
    }

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $rows = [];

    private int $nextId = 1;

    public function savePendingSender(string $email, ?int $suggestedParishId, ?string $source, string $timestamp): void
    {
        foreach ($this->rows as $row) {
            if ($row['email'] === $email && (int) $row['parish_id'] === 0) {
                return;
            }
        }
        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id, 'parish_id' => 0, 'email' => $email, 'trust' => SenderTrust::PENDING,
            'verified_at' => null, 'suggested_parish_id' => $suggestedParishId, 'suggestion_source' => $source,
            'receives_reminders' => 0,
        ];
    }

    public function findByEmail(string $email): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => $row['email'] === $email
        ));
    }

    public function findLink(int $contactId, int $parishId): ?array
    {
        $row = $this->rows[$contactId] ?? null;

        return is_array($row) && (int) $row['parish_id'] === $parishId ? $row : null;
    }

    public function findForParish(int $parishId): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => (int) $row['parish_id'] === $parishId
        ));
    }

    public function saveLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): void {
        foreach ($this->rows as $id => $row) {
            if ((int) $row['parish_id'] === $parishId && $row['email'] === $email) {
                $this->rows[$id] = array_merge($row, [
                    'display_name' => $displayName,
                    'role_label' => $roleLabel,
                    'receives_reminders' => $receivesReminders ? 1 : 0,
                    'trust' => $trust,
                    'verified_at' => $verifiedAt,
                    'updated_at' => $timestamp,
                ]);

                return;
            }
        }

        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id,
            'parish_id' => $parishId,
            'email' => $email,
            'display_name' => $displayName,
            'role_label' => $roleLabel,
            'receives_reminders' => $receivesReminders ? 1 : 0,
            'trust' => $trust,
            'verified_at' => $verifiedAt,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }

    public function savePendingLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $timestamp
    ): int {
        foreach ($this->rows as $id => $row) {
            if ((int) $row['parish_id'] === $parishId && $row['email'] === $email) {
                if ($row['trust'] !== SenderTrust::UNKNOWN) {
                    return 0;
                }

                $this->rows[$id] = array_merge($row, [
                    'display_name' => $displayName,
                    'role_label' => $roleLabel,
                    'receives_reminders' => $receivesReminders ? 1 : 0,
                    'trust' => SenderTrust::PENDING,
                    'verified_at' => null,
                    'updated_at' => $timestamp,
                ]);

                return 1;
            }
        }

        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id,
            'parish_id' => $parishId,
            'email' => $email,
            'display_name' => $displayName,
            'role_label' => $roleLabel,
            'receives_reminders' => $receivesReminders ? 1 : 0,
            'trust' => SenderTrust::PENDING,
            'verified_at' => null,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];

        return 1;
    }

    public function updateLink(
        int $contactId,
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): int {
        $row = $this->findLink($contactId, $parishId);

        if ($row === null) {
            return 0;
        }

        foreach ($this->rows as $id => $other) {
            if ($id !== $contactId && (int) $other['parish_id'] === $parishId && $other['email'] === $email) {
                throw new DomainException('The parish already has a link for this email address.');
            }
        }

        $this->rows[$contactId] = array_merge($row, [
            'email' => $email,
            'display_name' => $displayName,
            'role_label' => $roleLabel,
            'receives_reminders' => $receivesReminders ? 1 : 0,
            'trust' => $trust,
            'verified_at' => $verifiedAt,
            'updated_at' => $timestamp,
        ]);

        return 1;
    }

    public function deleteLink(int $contactId, int $parishId): int
    {
        if ($this->findLink($contactId, $parishId) === null) {
            return 0;
        }

        unset($this->rows[$contactId]);

        return 1;
    }

    public function setTrustForEmail(
        string $email,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): int {
        $updated = 0;

        foreach ($this->rows as $id => $row) {
            if ($row['email'] === $email) {
                $this->rows[$id]['trust'] = $trust;
                $this->rows[$id]['verified_at'] = $verifiedAt;
                $this->rows[$id]['updated_at'] = $timestamp;
                ++$updated;
            }
        }

        return $updated;
    }
}

final class ChangingParishContactStore extends ParishContactRepository
{
    public function __construct()
    {
    }

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $rows = [];

    public int $findByEmailCalls = 0;

    public function findByEmail(string $email): array
    {
        ++$this->findByEmailCalls;

        if ($this->findByEmailCalls === 1) {
            return [];
        }

        return [[
            'id' => 99,
            'parish_id' => 12,
            'email' => $email,
            'display_name' => 'Office',
            'role_label' => 'Secretary',
            'trust' => SenderTrust::VERIFIED,
            'verified_at' => '2026-09-24 22:00:00',
            'receives_reminders' => 1,
            'created_at' => '2026-09-24 22:00:00',
            'updated_at' => '2026-09-24 22:00:00',
        ]];
    }

    public function savePendingSender(
        string $email,
        ?int $suggestedParishId,
        ?string $source,
        string $timestamp
    ): void {
        throw new \LogicException('This race fixture must not save a pending sender.');
    }

    public function findLink(int $contactId, int $parishId): ?array
    {
        return null;
    }

    public function findForParish(int $parishId): array
    {
        return [];
    }

    public function saveLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): void {
        $this->rows[] = compact(
            'parishId',
            'email',
            'displayName',
            'roleLabel',
            'receivesReminders',
            'trust',
            'verifiedAt',
            'timestamp'
        );
    }

    public function savePendingLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $timestamp
    ): int {
        return 0;
    }

    public function updateLink(
        int $contactId,
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): int {
        return 0;
    }

    public function deleteLink(int $contactId, int $parishId): int
    {
        return 0;
    }

    public function setTrustForEmail(
        string $email,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): int {
        return 0;
    }
}

final class RacingParishContactStore extends FakeParishContactStore
{
    public function savePendingLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $timestamp
    ): int {
        $this->rows[1] = [
            'id' => 1,
            'parish_id' => $parishId,
            'email' => $email,
            'display_name' => 'Trusted office',
            'role_label' => 'Secretary',
            'receives_reminders' => 1,
            'trust' => SenderTrust::VERIFIED,
            'verified_at' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];

        return 0;
    }
}

final class FixedContactClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-09-25 00:00:00', new DateTimeZone('Africa/Johannesburg'));
    }
}
