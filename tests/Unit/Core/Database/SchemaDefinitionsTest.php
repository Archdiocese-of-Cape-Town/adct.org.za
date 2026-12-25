<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Database;

use ADCT\ParishIntake\Core\Database\SchemaDefinitions;
use PHPUnit\Framework\TestCase;

final class SchemaDefinitionsTest extends TestCase
{
    private const TABLES = [
        'adct_pi_deaneries',
        'adct_pi_deanery_approvers',
        'adct_pi_parishes',
        'adct_pi_venues',
        'adct_pi_parish_contacts',
        'adct_pi_sources',
        'adct_pi_inbound_messages',
        'adct_pi_attachments',
        'adct_pi_event_candidates',
        'adct_pi_source_items',
        'adct_pi_occurrences',
        'adct_pi_event_changes',
        'adct_pi_action_tokens',
        'adct_pi_follow_ups',
        'adct_pi_audit_log',
        'adct_pi_mail_queue',
        'adct_pi_mailboxes',
        'adct_pi_processed_mail_ownership',
        'adct_pi_action_token_rate_limits',
        'adct_pi_approval_notices',
        'adct_pi_provider_usage',
    ];

    public function testSchemaVersionIsTheFoldedBaseline(): void
    {
        self::assertSame(20, SchemaDefinitions::VERSION);
    }

    public function testDataModelAnnouncesTheCurrentSchemaVersion(): void
    {
        $dataModel = (string) file_get_contents(dirname(__DIR__, 4) . '/docs/data-model.md');

        self::assertStringContainsString(
            '**Current schema version: ' . SchemaDefinitions::VERSION . '.**',
            $dataModel
        );
    }

    public function testEveryDocumentedCustomTableHasADefinition(): void
    {
        self::assertSame(self::TABLES, array_keys(SchemaDefinitions::statements()));
    }

    public function testGeneratedStatementsFollowDbDeltaShape(): void
    {
        foreach (SchemaDefinitions::statements() as $table => $sql) {
            self::assertStringStartsWith(
                'CREATE TABLE {table_prefix}' . $table . ' (',
                $sql,
                $table
            );
            self::assertStringEndsWith(') {charset_collate};', $sql, $table);
            self::assertSame(1, substr_count($sql, '{charset_collate}'), $table);
            self::assertMatchesRegularExpression('/\n    PRIMARY KEY  \(\w+\),\n/', $sql, $table);
            self::assertSame(0, preg_match('/,\s*\)/', $sql), $table);
        }
    }

    public function testCandidateDefinitionIncludesApprovalStateAndAuditFields(): void
    {
        $candidate = SchemaDefinitions::statements()['adct_pi_event_candidates'];

        foreach ([
            "status varchar(32) NOT NULL DEFAULT 'draft'",
            'confirmed_by varchar(191) NULL',
            'confirmed_at datetime NULL',
            'approved_by varchar(191) NULL',
            'approved_at datetime NULL',
            'approved_via varchar(32) NULL',
        ] as $column) {
            self::assertStringContainsString($column, $candidate);
        }
    }

    public function testFreshOccurrenceDefinitionAllowsEventsWithoutAParish(): void
    {
        $occurrences = SchemaDefinitions::statements()['adct_pi_occurrences'];

        self::assertStringContainsString('parish_id bigint(20) unsigned NULL,', $occurrences);
    }

    public function testFreshMailQueueDefinitionHasNullableCompositeIdempotencyKey(): void
    {
        $mailQueue = SchemaDefinitions::statements()['adct_pi_mail_queue'];

        self::assertStringContainsString('recipient varchar(191) NOT NULL,', $mailQueue);
        self::assertStringContainsString('group_key varchar(191) NULL,', $mailQueue);
        self::assertStringContainsString(
            'UNIQUE KEY recipient_group (recipient,group_key)',
            $mailQueue
        );
    }

    public function testVenueDefinitionCarriesAliasesDefaultsAndOutstationLinks(): void
    {
        $venues = SchemaDefinitions::statements()['adct_pi_venues'];

        foreach ([
            'source_parish_id bigint(20) unsigned NULL,',
            'aliases longtext NULL,',
            'is_default tinyint(1) NOT NULL DEFAULT 0,',
            "status varchar(20) NOT NULL DEFAULT 'active',",
            'UNIQUE KEY source_parish_id (source_parish_id),',
            'KEY parish_status_default (parish_id,status,is_default)',
        ] as $fragment) {
            self::assertStringContainsString($fragment, $venues);
        }
    }

    public function testFollowUpsAllowAReminderWithoutAParish(): void
    {
        self::assertStringContainsString(
            'parish_id bigint(20) unsigned NULL,',
            SchemaDefinitions::statements()['adct_pi_follow_ups']
        );
    }

    public function testConfirmationThreadingAndFollowUpColumns(): void
    {
        $statements = SchemaDefinitions::statements();

        self::assertStringContainsString('message_id varchar(191) NULL,', $statements['adct_pi_mail_queue']);
        self::assertStringContainsString('KEY message_id (message_id)', $statements['adct_pi_mail_queue']);
        self::assertStringContainsString('confirmation_sent_at datetime NULL,', $statements['adct_pi_inbound_messages']);
        self::assertStringContainsString('confirmation_reminded_at datetime NULL,', $statements['adct_pi_inbound_messages']);
    }

    public function testParishesRecordWhenTheyWereLastHeardFrom(): void
    {
        self::assertStringContainsString('last_received_at datetime NULL,', SchemaDefinitions::statements()['adct_pi_parishes']);
    }

    public function testFeedSourcesHaveTrustCandidateLinksAndItems(): void
    {
        $statements = SchemaDefinitions::statements();

        self::assertStringContainsString('trusted tinyint(1) NOT NULL DEFAULT 0,', $statements['adct_pi_sources']);
        self::assertStringContainsString('source_id bigint(20) unsigned NULL,', $statements['adct_pi_event_candidates']);
        self::assertStringContainsString('KEY source_status (source_id,status),', $statements['adct_pi_event_candidates']);
        self::assertStringContainsString('UNIQUE KEY source_item (source_id,item_key),', $statements['adct_pi_source_items']);
        self::assertStringContainsString('last_start_at datetime NULL,', $statements['adct_pi_source_items']);
    }

    /** ADR 0032: one row per day, service, provider and model; the unique key stays under the 767-byte limit. */
    public function testProviderUsageIsCountedPerDayAndModel(): void
    {
        $sql = SchemaDefinitions::statements()['adct_pi_provider_usage'];

        self::assertStringContainsString('UNIQUE KEY day_provider (usage_date,service,provider,model)', $sql);
        foreach (['calls', 'failures', 'timeouts', 'rate_limited', 'cap_hits', 'cooldown_skips'] as $counter) {
            self::assertStringContainsString($counter . ' int(10) unsigned NOT NULL DEFAULT 0,', $sql);
        }
    }
}
