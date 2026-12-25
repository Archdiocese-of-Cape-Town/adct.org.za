<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Database;

final class SchemaDefinitions
{
    /**
     * Versions 1-11 were the retired pre-release migration chain; 12 is the folded baseline (ADR 0026).
     * 13 adds inbound_messages.attempts and started_at (processing retry limit).
     * 14 adds event_candidates.source ('email' or 'portal', ADR 0028).
     * 15 adds mail_queue.message_id and inbound_messages.confirmation_sent_at / confirmation_reminded_at (ADR 0029).
     * 16 adds parishes.last_received_at (ADR 0030).
     * 17 adds sources.trusted, event_candidates.source_id and the source_items table (ADR 0031).
     * 18 adds the provider_usage table (AI and OCR usage report, ADR 0032).
     */
    public const VERSION = 20;

    /**
     * @return array<string, string> Map of table suffixes to dbDelta SQL templates.
     */
    public static function statements(): array
    {
        return [
            'adct_pi_deaneries' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_deaneries (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    name varchar(191) NOT NULL,
    slug varchar(191) NOT NULL,
    dean_name varchar(191) NULL,
    vice_dean_name varchar(191) NULL,
    secretary_name varchar(191) NULL,
    status varchar(20) NOT NULL DEFAULT 'active',
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY slug (slug),
    KEY status (status)
) {charset_collate};
SQL,
            'adct_pi_deanery_approvers' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_deanery_approvers (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    deanery_id bigint(20) unsigned NOT NULL,
    wp_user_id bigint(20) unsigned NOT NULL,
    email varchar(191) NOT NULL,
    label varchar(191) NOT NULL DEFAULT '',
    notify_mode varchar(20) NOT NULL DEFAULT 'each',
    reminders_enabled tinyint(1) NOT NULL DEFAULT 1,
    active tinyint(1) NOT NULL DEFAULT 1,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY deanery_user (deanery_id,wp_user_id),
    KEY deanery_active (deanery_id,active),
    KEY email (email)
) {charset_collate};
SQL,
            'adct_pi_parishes' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_parishes (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    name varchar(191) NOT NULL,
    slug varchar(191) NOT NULL,
    area varchar(191) NULL,
    church varchar(191) NULL,
    kind varchar(30) NOT NULL DEFAULT 'parish',
    parent_parish_id bigint(20) unsigned NULL,
    deanery_id bigint(20) unsigned NULL,
    address text NULL,
    suburb varchar(191) NULL,
    latitude decimal(9,6) NULL,
    longitude decimal(9,6) NULL,
    website varchar(255) NULL,
    phone varchar(50) NULL,
    official_source_id bigint(20) unsigned NULL,
    expected_cadence_days smallint(5) unsigned NULL,
    reminders_enabled tinyint(1) NOT NULL DEFAULT 1,
    last_received_at datetime NULL,
    status varchar(20) NOT NULL DEFAULT 'active',
    notes longtext NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY slug (slug),
    KEY parent_parish_id (parent_parish_id),
    KEY deanery_id (deanery_id),
    KEY official_source_id (official_source_id),
    KEY status (status)
) {charset_collate};
SQL,
            'adct_pi_venues' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_venues (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    parish_id bigint(20) unsigned NOT NULL,
    source_parish_id bigint(20) unsigned NULL,
    name varchar(191) NOT NULL,
    aliases longtext NULL,
    address text NULL,
    suburb varchar(191) NULL,
    latitude decimal(9,6) NULL,
    longitude decimal(9,6) NULL,
    is_default tinyint(1) NOT NULL DEFAULT 0,
    status varchar(20) NOT NULL DEFAULT 'active',
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY source_parish_id (source_parish_id),
    KEY parish_id (parish_id),
    KEY parish_name (parish_id,name),
    KEY parish_status_default (parish_id,status,is_default)
) {charset_collate};
SQL,
            'adct_pi_parish_contacts' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_parish_contacts (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    parish_id bigint(20) unsigned NOT NULL,
    email varchar(191) NOT NULL,
    display_name varchar(191) NULL,
    role_label varchar(191) NULL,
    trust varchar(20) NOT NULL DEFAULT 'unknown',
    suggested_parish_id bigint(20) unsigned NULL,
    suggestion_source varchar(20) NULL,
    verified_at datetime NULL,
    wp_user_id bigint(20) unsigned NULL,
    last_seen_at datetime NULL,
    receives_reminders tinyint(1) NOT NULL DEFAULT 0,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY parish_email (parish_id,email),
    KEY trust (trust),
    KEY wp_user_id (wp_user_id)
) {charset_collate};
SQL,
            'adct_pi_sources' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_sources (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    parish_id bigint(20) unsigned NULL,
    type varchar(32) NOT NULL,
    identifier varchar(191) NOT NULL,
    role varchar(20) NOT NULL DEFAULT 'monitored',
    status varchar(20) NOT NULL DEFAULT 'active',
    trusted tinyint(1) NOT NULL DEFAULT 0,
    poll_interval_minutes int(10) unsigned NULL,
    checkpoint longtext NULL,
    last_checked_at datetime NULL,
    last_success_at datetime NULL,
    last_item_at datetime NULL,
    consecutive_failures smallint(5) unsigned NOT NULL DEFAULT 0,
    last_error text NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY parish_type_identifier (parish_id,type,identifier),
    KEY status (status)
) {charset_collate};
SQL,
            'adct_pi_inbound_messages' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_inbound_messages (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    source_id bigint(20) unsigned NOT NULL,
    external_id varchar(191) NULL,
    content_hash char(64) NULL,
    sender_email varchar(191) NULL,
    sender_name varchar(191) NULL,
    subject text NULL,
    received_at datetime NOT NULL,
    raw_path varchar(255) NULL,
    body_text longtext NULL,
    auth_results longtext NULL,
    is_auto_reply tinyint(1) NOT NULL DEFAULT 0,
    status varchar(20) NOT NULL DEFAULT 'received',
    error text NULL,
    attempts smallint(5) unsigned NOT NULL DEFAULT 0,
    started_at datetime NULL,
    retention_until datetime NULL,
    confirmation_status varchar(16) NULL,
    confirmation_reason varchar(64) NULL,
    confirmation_sent_at datetime NULL,
    confirmation_reminded_at datetime NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY source_external (source_id,external_id),
    UNIQUE KEY source_content (source_id,content_hash),
    KEY received_at (received_at),
    KEY status (status),
    KEY confirmation_sent_at (confirmation_sent_at)
) {charset_collate};
SQL,
            'adct_pi_attachments' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_attachments (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    message_id bigint(20) unsigned NOT NULL,
    candidate_id bigint(20) unsigned NULL,
    filename varchar(191) NOT NULL,
    mime_type varchar(100) NOT NULL DEFAULT 'application/octet-stream',
    size_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
    storage_path varchar(255) NOT NULL,
    content_hash char(64) NULL,
    extracted_text longtext NULL,
    extraction_method varchar(32) NOT NULL DEFAULT 'none',
    status varchar(20) NOT NULL DEFAULT 'pending',
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY message_id (message_id),
    KEY candidate_id (candidate_id),
    KEY content_hash (content_hash)
) {charset_collate};
SQL,
            'adct_pi_event_candidates' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_event_candidates (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    message_id bigint(20) unsigned NULL,
    block_index int(10) unsigned NOT NULL DEFAULT 0,
    parish_id bigint(20) unsigned NULL,
    fields longtext NULL,
    recurrence longtext NULL,
    confidence decimal(4,3) NOT NULL DEFAULT 0.000,
    parser_version varchar(50) NOT NULL DEFAULT '',
    strategies longtext NULL,
    notes longtext NULL,
    ai_used tinyint(1) NOT NULL DEFAULT 0,
    ai_provider varchar(100) NULL,
    ai_model varchar(191) NULL,
    match_event_id bigint(20) unsigned NULL,
    match_kind varchar(20) NOT NULL DEFAULT 'new',
    source varchar(20) NOT NULL DEFAULT 'email',
    source_id bigint(20) unsigned NULL,
    status varchar(32) NOT NULL DEFAULT 'draft',
    confirmed_by varchar(191) NULL,
    confirmed_at datetime NULL,
    approved_by varchar(191) NULL,
    approved_at datetime NULL,
    approved_via varchar(32) NULL,
    decided_by varchar(191) NULL,
    decided_at datetime NULL,
    decision_note text NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY message_block (message_id,block_index),
    KEY parish_status (parish_id,status),
    KEY match_event_id (match_event_id),
    KEY source_status (source_id,status),
    KEY status (status)
) {charset_collate};
SQL,
            // ADR 0031: one row per calendar-feed item (UID, plus RECURRENCE-ID for a moved instance).
            'adct_pi_source_items' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_source_items (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    source_id bigint(20) unsigned NOT NULL,
    item_key char(64) NOT NULL,
    uid varchar(191) NOT NULL,
    content_hash char(64) NOT NULL,
    sequence int(10) unsigned NOT NULL DEFAULT 0,
    last_start_at datetime NULL,
    status varchar(16) NOT NULL DEFAULT 'active',
    candidate_id bigint(20) unsigned NULL,
    event_id bigint(20) unsigned NULL,
    last_seen_at datetime NOT NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY source_item (source_id,item_key),
    KEY source_status (source_id,status)
) {charset_collate};
SQL,
            'adct_pi_occurrences' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_occurrences (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    event_id bigint(20) unsigned NOT NULL,
    start_utc datetime NOT NULL,
    end_utc datetime NULL,
    start_local_date date NOT NULL,
    parish_id bigint(20) unsigned NULL,
    event_type_term_id bigint(20) unsigned NULL,
    latitude decimal(9,6) NULL,
    longitude decimal(9,6) NULL,
    is_cancelled tinyint(1) NOT NULL DEFAULT 0,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY event_start (event_id,start_utc),
    KEY start_utc (start_utc),
    KEY parish_start (parish_id,start_utc),
    KEY event_type_term_id (event_type_term_id)
) {charset_collate};
SQL,
            'adct_pi_event_changes' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_event_changes (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    event_id bigint(20) unsigned NOT NULL,
    candidate_id bigint(20) unsigned NULL,
    actor varchar(191) NOT NULL,
    kind varchar(20) NOT NULL,
    before_payload longtext NULL,
    after_payload longtext NULL,
    notified_at datetime NULL,
    reverted_by varchar(191) NULL,
    reverted_at datetime NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY event_created (event_id,created_at),
    KEY candidate_id (candidate_id)
) {charset_collate};
SQL,
            'adct_pi_action_tokens' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_action_tokens (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    token_hash char(64) NOT NULL,
    purpose varchar(32) NOT NULL,
    subject_type varchar(32) NOT NULL,
    subject_id bigint(20) unsigned NOT NULL,
    email varchar(191) NULL,
    expires_at datetime NOT NULL,
    used_at datetime NULL,
    created_ip varchar(45) NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY token_hash (token_hash),
    KEY subject (subject_type,subject_id),
    KEY expires_at (expires_at),
    KEY purpose (purpose)
) {charset_collate};
SQL,
            'adct_pi_follow_ups' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_follow_ups (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    parish_id bigint(20) unsigned NULL,
    kind varchar(32) NOT NULL,
    channel varchar(20) NOT NULL,
    sent_at datetime NULL,
    outcome varchar(32) NULL,
    note text NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY parish_kind (parish_id,kind),
    KEY sent_at (sent_at)
) {charset_collate};
SQL,
            'adct_pi_audit_log' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_audit_log (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    actor varchar(191) NOT NULL,
    action varchar(64) NOT NULL,
    subject_type varchar(32) NOT NULL,
    subject_id bigint(20) unsigned NULL,
    details longtext NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY actor (actor),
    KEY subject (subject_type,subject_id),
    KEY created_at (created_at)
) {charset_collate};
SQL,
            'adct_pi_mail_queue' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_mail_queue (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    recipient varchar(191) NOT NULL,
    subject varchar(255) NOT NULL,
    body_html longtext NULL,
    body_text longtext NULL,
    priority tinyint(3) unsigned NOT NULL DEFAULT 2,
    group_key varchar(191) NULL,
    thread_headers longtext NULL,
    payload_fingerprint char(64) NULL,
    message_id varchar(191) NULL,
    status varchar(20) NOT NULL DEFAULT 'queued',
    attempts smallint(5) unsigned NOT NULL DEFAULT 0,
    next_attempt_at datetime NULL,
    sent_at datetime NULL,
    error text NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    KEY queue_order (status,priority,next_attempt_at),
    KEY group_key (group_key),
    UNIQUE KEY recipient_group (recipient,group_key),
    KEY message_id (message_id),
    KEY sent_at (sent_at)
) {charset_collate};
SQL,
            'adct_pi_mailboxes' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_mailboxes (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    source_id bigint(20) unsigned NOT NULL,
    label varchar(191) NOT NULL,
    host varchar(253) NOT NULL,
    port smallint(5) unsigned NOT NULL DEFAULT 993,
    encryption varchar(20) NOT NULL DEFAULT 'ssl',
    username varchar(191) NOT NULL,
    inbox_folder varchar(191) NOT NULL DEFAULT 'INBOX',
    processed_folder varchar(191) NOT NULL DEFAULT 'Processed',
    max_message_size_bytes bigint(20) unsigned NOT NULL DEFAULT 31457280,
    active tinyint(1) NOT NULL DEFAULT 1,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY source_id (source_id),
    KEY active (active)
) {charset_collate};
SQL,
            'adct_pi_processed_mail_ownership' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_processed_mail_ownership (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    source_id bigint(20) unsigned NOT NULL,
    mailbox_identity char(64) NOT NULL,
    processed_folder varchar(191) NOT NULL,
    uid_validity bigint(20) unsigned NOT NULL,
    uid bigint(20) unsigned NOT NULL,
    internal_date datetime NOT NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY owned_message (source_id,mailbox_identity,uid_validity,uid),
    KEY retention_lookup (source_id,mailbox_identity,uid_validity,internal_date,uid)
) {charset_collate};
SQL,
            'adct_pi_action_token_rate_limits' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_action_token_rate_limits (
    scope_hash char(64) NOT NULL,
    window_started_at datetime NOT NULL,
    hit_count int(10) unsigned NOT NULL DEFAULT 0,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (scope_hash),
    KEY window_started_at (window_started_at)
) {charset_collate};
SQL,
            'adct_pi_approval_notices' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_approval_notices (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    candidate_id bigint(20) unsigned NOT NULL,
    recipient varchar(191) NOT NULL,
    group_key varchar(191) NOT NULL,
    notify_mode varchar(20) NOT NULL,
    queued_at datetime NULL,
    created_at datetime NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY candidate_recipient (candidate_id,recipient),
    KEY pending_group (queued_at,group_key)
) {charset_collate};
SQL,
            'adct_pi_provider_usage' => <<<'SQL'
CREATE TABLE {table_prefix}adct_pi_provider_usage (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    usage_date date NOT NULL,
    service varchar(10) NOT NULL,
    provider varchar(50) NOT NULL DEFAULT '',
    model varchar(100) NOT NULL DEFAULT '',
    calls int(10) unsigned NOT NULL DEFAULT 0,
    failures int(10) unsigned NOT NULL DEFAULT 0,
    timeouts int(10) unsigned NOT NULL DEFAULT 0,
    rate_limited int(10) unsigned NOT NULL DEFAULT 0,
    cap_hits int(10) unsigned NOT NULL DEFAULT 0,
    cooldown_skips int(10) unsigned NOT NULL DEFAULT 0,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY day_provider (usage_date,service,provider,model)
) {charset_collate};
SQL,
        ];
    }
}
