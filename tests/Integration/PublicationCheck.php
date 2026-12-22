<?php

declare(strict_types=1);

use ADCT\ParishIntake\Intake\EventCandidateRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Publish\Events\EventListingGeneration;
use ADCT\ParishIntake\Publish\Events\EventEditor;
use ADCT\ParishIntake\Plugin;

final class PublicationCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;

        $candidates = new EventCandidateRepository(new DatabaseConnection());
        $publisher = Plugin::context()->candidatePublisher();
        $generation = new EventListingGeneration();
        $initialGeneration = $generation->current();
        $date = (new DateTimeImmutable('tomorrow', new DateTimeZone('Africa/Johannesburg')))
            ->format('Y-m-d');
        $now = gmdate('Y-m-d H:i:s');
        $candidateIds = [];
        $eventId = null;
        $make = static function (
            string $kind,
            ?int $match,
            ?string $via = 'reviewer',
            string $title = 'Sample parish event',
            ?string $eventType = 'social',
            bool $automaticType = false,
            ?bool $featured = null
        ) use (
            $candidates, $date, $now, &$candidateIds
        ): int {
            $fields = [
                'title' => $title,
                'description' => 'Synthetic details only.',
                'event_date' => $date,
                'event_time' => '09:00',
                'event_end_time' => '10:00',
            ];
            if ($eventType !== null) {
                $fields['event_type'] = $eventType;
                if ($automaticType) {
                    $fields['event_type_source'] = 'keyword';
                    $fields['event_type_confidence'] = 0.85;
                }
            }
            if ($featured !== null) {
                $fields['featured'] = $featured;
            }
            $id = $candidates->insert([
                'block_index' => 0,
                'fields' => wp_json_encode($fields),
                'recurrence' => '{}',
                'match_kind' => $kind,
                'match_event_id' => $match,
                'status' => 'awaiting_approval',
                'approved_by' => $via === null ? null : 'reviewer@example.test',
                'approved_at' => $via === null ? null : $now,
                'approved_via' => $via,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $candidateIds[] = $id;
            return $id;
        };
        $changes = $wpdb->prefix . 'adct_pi_event_changes';
        $occurrences = $wpdb->prefix . 'adct_pi_occurrences';
        $audit = $wpdb->prefix . 'adct_pi_audit_log';
        $count = static fn (string $table, int $id): int => (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE event_id = %d", $id
        ));

        try {
            $unapproved = $make('new', null, null);
            try {
                $publisher->publish($unapproved);
                $fail('A confirmed but unapproved candidate was published.');
            } catch (DomainException $expected) {
                // The trust boundary is intentionally closed.
            }
            $contact = $make('update', 12345, 'contact_change');
            try {
                $publisher->publish($contact);
                $fail('A caller-set contact_change label bypassed verification.');
            } catch (DomainException $expected) {
            }

            // WordPress would save this post: it has a description, and the title is only empty once stripped.
            $markup = $make('new', null, 'reviewer', '<img alt="Retreat">');
            $posts = static fn (): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'adct_event'");
            $postsBefore = $posts();
            try {
                wp_delete_post($publisher->publish($markup), true);
                $fail('A candidate whose title is only markup was published without a title.');
            } catch (DomainException $expected) {
            }
            if ($posts() !== $postsBefore || $candidates->findById($markup)['status'] !== 'awaiting_approval') {
                $fail('A refused markup-only title left a post or changed its candidate.');
            }

            $create = $make('new', null, 'reviewer', 'Sample parish event', 'social', true);
            $stale = $make('update', null);
            $eventId = $publisher->publish($create);
            $candidates->update($stale, ['match_event_id' => $eventId]);
            $newer = $make('update', $eventId);
            $social = get_term_by('slug', 'social', 'adct_event_type');
            $initialOccurrenceType = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT event_type_term_id FROM {$occurrences} WHERE event_id = %d LIMIT 1",
                $eventId
            ));
            if (
                get_post($eventId)?->post_status !== 'publish'
                || get_post_meta($eventId, 'source_candidate_id', true) != $create
                || $count($occurrences, $eventId) !== 1
                || ! has_term('social', 'adct_event_type', $eventId)
                || ! $social instanceof \WP_Term
                || $initialOccurrenceType !== $social->term_id
                || $generation->current() === $initialGeneration
                || $publisher->publish($create) !== $eventId
                || $count($changes, $eventId) !== 0
            ) {
                $fail('Creation did not publish exactly once with a linked candidate and occurrence.');
            }
            $publisher->publish($newer);
            try {
                $publisher->publish($stale);
                $fail('An older approved candidate overwrote a newer publication.');
            } catch (DomainException $expected) {
            }
            if (get_post_meta($eventId, 'source_candidate_id', true) != $newer) {
                $fail('A stale candidate changed the current event source.');
            }
            $withoutType = $make('update', $eventId, 'reviewer', 'No new event type', null);
            $publisher->publish($withoutType);
            if (! has_term('social', 'adct_event_type', $eventId)) {
                $fail('An update without an event_type removed the existing event type.');
            }
            $publisher->publish($make(
                'update',
                $eventId,
                'reviewer',
                'Featured suggestion',
                null,
                featured: true
            ));
            if (! in_array(get_post_meta($eventId, 'featured', true), [true, 1, '1'], true)) {
                $fail('A reviewed featured suggestion was not published.');
            }
            update_post_meta($eventId, 'featured', false);
            update_post_meta($eventId, EventEditor::FEATURED_OVERRIDE_META, '1');
            $publisher->publish($make(
                'update',
                $eventId,
                'reviewer',
                'Keep admin choice',
                null,
                featured: true
            ));
            if (get_post_meta($eventId, 'featured', true) !== '') {
                $fail('A parser suggestion overrode an explicit admin unfeatured choice.');
            }
            update_post_meta($eventId, 'featured', true);
            $publisher->publish($make(
                'update',
                $eventId,
                'reviewer',
                'Keep admin featured',
                null,
                featured: false
            ));
            if (! in_array(get_post_meta($eventId, 'featured', true), [true, 1, '1'], true)) {
                $fail('A routine parser update removed an explicit admin featured choice.');
            }

            foreach ([
                'update' => ['scheduled', 'update'],
                'cancellation' => ['cancelled', 'cancel'],
                'postponement' => ['postponed', 'postpone'],
            ] as $kind => [$status, $changeKind]) {
                $oldSource = (int) get_post_meta($eventId, 'source_candidate_id', true);
                $candidate = $make($kind, $eventId);
                if ($publisher->publish($candidate) !== $eventId
                    || get_post_meta($eventId, 'status_flag', true) !== $status
                    || get_post_meta($eventId, 'source_candidate_id', true) != $candidate
                    || $candidates->findById($oldSource)['status'] !== 'superseded'
                    || $count($occurrences, $eventId) !== 1
                    || (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT is_cancelled FROM {$occurrences} WHERE event_id = %d LIMIT 1",
                        $eventId
                    )) !== (int) ($status === 'cancelled')
                    || $publisher->publish($candidate) !== $eventId
                ) {
                    $fail('Publishing ' . $kind . ' did not preserve one linked event and refreshed occurrence.');
                }
                $change = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$changes} WHERE candidate_id = %d LIMIT 1", $candidate
                ), ARRAY_A);
                $before = json_decode($change['before_payload'] ?? '', true);
                $after = json_decode($change['after_payload'] ?? '', true);
                if (
                    $change === null || $change['kind'] !== $changeKind
                    || ($before['meta']['source_candidate_id'] ?? null) != $oldSource
                    || ($after['meta']['source_candidate_id'] ?? null) != $candidate
                    || ($after['meta']['status_flag'] ?? null) !== $status
                ) {
                    $fail('The ' . $kind . ' change has no complete before/after revision.');
                }
            }

            $previousSource = (int) get_post_meta($eventId, 'source_candidate_id', true);
            $previousChanges = $count($changes, $eventId);
            $failed = $make('update', $eventId, 'reviewer', 'Rollback occurrence candidate', 'spiritual');
            $inject = static function (string $query) use ($occurrences): string {
                // The store may quote the table name, so match it with or without backticks.
                return preg_match('/\AINSERT INTO `?' . preg_quote($occurrences, '/') . '`? /', $query) === 1
                    ? 'INSERT INTO adct_publication_intentional_failure VALUES (1)'
                    : $query;
            };
            add_filter('query', $inject);
            $wpdb->suppress_errors(true);
            try {
                $publisher->publish($failed);
                $fail('A failed occurrence insert was not reported.');
            } catch (RuntimeException $expected) {
            } finally {
                remove_filter('query', $inject);
                $wpdb->suppress_errors(false);
            }
            if (
                $candidates->findById($failed)['status'] !== 'awaiting_approval'
                || $candidates->findById($previousSource)['status'] !== 'published'
                || get_post_meta($eventId, 'source_candidate_id', true) != $previousSource
                || get_post($eventId)?->post_title !== 'Sample parish event'
                || ! has_term('social', 'adct_event_type', $eventId)
                || has_term('spiritual', 'adct_event_type', $eventId)
                || $count($changes, $eventId) !== $previousChanges
                || $count($occurrences, $eventId) !== 1
            ) {
                $fail('A failed occurrence refresh left a partially published event or candidate.');
            }
            if ($publisher->publish($failed) !== $eventId
                || get_post($eventId)?->post_title !== 'Rollback occurrence candidate'
                || ! has_term('spiritual', 'adct_event_type', $eventId)) {
                $fail('A failed publication could not be retried.');
            }

            $previousSource = $failed;
            $previousChanges = $count($changes, $eventId);
            // A notice that does not state a status leaves the live one alone (NoticeOverlay), so the event is
            // still postponed from the loop above; the rollback must leave whatever it was untouched.
            $statusBefore = get_post_meta($eventId, 'status_flag', true);
            $failedHistory = $make('cancellation', $eventId, 'reviewer', 'Rollback history candidate', 'social');
            $breakHistory = static function (string $query) use ($changes): string {
                // The store may quote the table name, so match it with or without backticks.
                return preg_match('/\AINSERT INTO `?' . preg_quote($changes, '/') . '`? /', $query) === 1
                    ? 'INSERT INTO adct_publication_intentional_failure VALUES (1)'
                    : $query;
            };
            add_filter('query', $breakHistory);
            $wpdb->suppress_errors(true);
            try {
                $publisher->publish($failedHistory);
                $fail('A failed revision insert was not reported.');
            } catch (RuntimeException $expected) {
            } finally {
                remove_filter('query', $breakHistory);
                $wpdb->suppress_errors(false);
            }
            if (
                $candidates->findById($failedHistory)['status'] !== 'awaiting_approval'
                || $candidates->findById($previousSource)['status'] !== 'published'
                || get_post_meta($eventId, 'source_candidate_id', true) != $previousSource
                || get_post($eventId)?->post_title !== 'Rollback occurrence candidate'
                || ! has_term('spiritual', 'adct_event_type', $eventId)
                || has_term('social', 'adct_event_type', $eventId)
                || get_post_meta($eventId, 'status_flag', true) !== $statusBefore
                || $count($changes, $eventId) !== $previousChanges
                || $count($occurrences, $eventId) !== 1
            ) {
                $fail('A failed revision insert left a partial cancellation: ' . wp_json_encode([
                    'candidate' => $candidates->findById($failedHistory)['status'],
                    'previous_source' => $candidates->findById($previousSource)['status'],
                    'source_candidate_id' => get_post_meta($eventId, 'source_candidate_id', true),
                    'expected_source' => $previousSource,
                    'title' => get_post($eventId)?->post_title,
                    'spiritual' => has_term('spiritual', 'adct_event_type', $eventId),
                    'social' => has_term('social', 'adct_event_type', $eventId),
                    'status_flag' => get_post_meta($eventId, 'status_flag', true),
                    'status_before' => $statusBefore,
                    'changes' => [$count($changes, $eventId), $previousChanges],
                    'occurrences' => $count($occurrences, $eventId),
                ]));
            }

            $beforeGeneration = $generation->current();
            $beforeChanges = $count($changes, $eventId);
            $cacheFailure = $make('update', $eventId, 'reviewer', 'Committed before cache failure');
            $freezeGeneration = static fn (mixed $newValue, mixed $oldValue): mixed => $oldValue;
            add_filter('pre_update_option_' . EventListingGeneration::OPTION, $freezeGeneration, 10, 2);
            try {
                $publisher->publish($cacheFailure);
                $fail('A post-commit cache write failure was reported as success.');
            } catch (RuntimeException $expected) {
                if (! str_contains($expected->getMessage(), 'was committed')) {
                    $fail('The cache error did not explain that the event was already committed.');
                }
            } finally {
                remove_filter('pre_update_option_' . EventListingGeneration::OPTION, $freezeGeneration, 10);
            }
            if (
                $candidates->findById($cacheFailure)['status'] !== 'published'
                || get_post($eventId)?->post_title !== 'Committed before cache failure'
                || $count($changes, $eventId) !== $beforeChanges + 1
                || $generation->current() !== $beforeGeneration
            ) {
                $fail('The cache failure did not retain the committed publication for repair.');
            }
            if (
                $publisher->publish($cacheFailure) !== $eventId
                || $generation->current() === $beforeGeneration
                || $count($changes, $eventId) !== $beforeChanges + 1
            ) {
                $fail('Retry did not repair the listing cache generation without a duplicate revision.');
            }

            $youth = get_term_by('slug', 'youth', 'adct_event_type');
            wp_set_object_terms($eventId, [$youth->term_id], 'adct_event_type');
            $automaticUpdate = $make('update', $eventId, 'reviewer', 'Automatically typed update', 'social', true);
            $publisher->publish($automaticUpdate);
            $occurrenceType = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT event_type_term_id FROM {$occurrences} WHERE event_id = %d LIMIT 1", $eventId
            ));
            if (! has_term('youth', 'adct_event_type', $eventId)
                || $occurrenceType !== $youth->term_id) {
                $fail('An automatic type overwrote an intentionally selected published event type.');
            }

            // Every successful publication is a change to something the public
            // can see, so each one leaves exactly one audit row. Republishing the
            // same candidate is not a new change and must not add a second row.
            $auditRows = static fn (int $id): array => $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$audit} WHERE subject_type = %s AND subject_id = %d ORDER BY id ASC",
                'event',
                $id
            ), ARRAY_A);
            $published = $make('update', $eventId, 'reviewer', 'Audited publication');
            $beforeRows = count($auditRows($eventId));
            $publisher->publish($published);
            $rows = $auditRows($eventId);
            $details = json_decode((string) ($rows[$beforeRows]['details'] ?? ''), true);
            if (
                count($rows) !== $beforeRows + 1
                || ($rows[$beforeRows]['action'] ?? '') !== 'event_published'
                || ($rows[$beforeRows]['actor'] ?? '') !== 'reviewer@example.test'
                || ($details['candidate_id'] ?? null) != $published
                || ($details['kind'] ?? '') !== 'update'
            ) {
                $fail('A publication did not leave exactly one attributable audit row.');
            }
            $beforeRows = count($auditRows($eventId));
            if ($publisher->publish($published) !== $eventId
                || count($auditRows($eventId)) !== $beforeRows
            ) {
                $fail('Republishing the same candidate added a duplicate audit row.');
            }
        } finally {
            if ($eventId !== null) {
                wp_delete_post($eventId, true);
                $wpdb->delete($occurrences, ['event_id' => $eventId], ['%d']);
                $wpdb->delete($changes, ['event_id' => $eventId], ['%d']);
                $wpdb->delete($audit, ['subject_type' => 'event', 'subject_id' => $eventId], ['%s', '%d']);
            }
            foreach ($candidateIds as $id) {
                $candidates->delete($id);
            }
        }
    }
}
