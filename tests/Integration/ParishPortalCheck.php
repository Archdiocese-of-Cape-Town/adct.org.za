<?php

declare(strict_types=1);

use ADCT\ParishIntake\Core\Ingestion\PreparedEmailAttachment;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Core\Support\SystemClock;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRenewalService;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Plugin;
use ADCT\ParishIntake\Review\Login\LoginHandler;
use ADCT\ParishIntake\Review\Portal\ParishPortal;
use ADCT\ParishIntake\Review\Portal\PosterUpload;

/**
 * E9 exit criterion (ADR 0028): a contact logs in by link, sees their event, edits it, and the change reaches
 * the approval queue; cancel likewise. Runs against the installed plugin and cleans up after itself.
 */
final class ParishPortalCheck
{
    /** The harness clears event posts titled "Fictional " before seeding, so a killed run leaves nothing behind. */
    private const TITLE = 'Fictional Portal event ';

    public static function run(callable $fail): void
    {
        global $wpdb;
        $suffix = bin2hex(random_bytes(6));
        $stamp = gmdate('Y-m-d H:i:s');
        $tomorrow = new DateTimeImmutable('tomorrow', new DateTimeZone('Africa/Johannesburg'));
        $prefix = $wpdb->prefix . 'adct_pi_';
        $context = Plugin::context();
        $portal = $context->parishPortal();
        $queue = $context->reviewQueue();
        $check = static function (bool $condition, string $message) use ($fail): void {
            if (! $condition) {
                $fail('My events: ' . $message);
            }
        };
        $users = [];
        $posts = [];
        $files = [];
        $parish = 0;
        $originalUser = get_current_user_id();
        try {
            $parish = self::insert($prefix . 'parishes', [
                'name' => 'Fictional Portal Parish ' . $suffix, 'slug' => 'portal-parish-' . $suffix,
                'status' => 'active', 'created_at' => $stamp, 'updated_at' => $stamp,
            ], $fail);
            $user = self::person('parish_contact', 'contact', $suffix, $users, $fail);
            $reviewer = self::person('adct_pi_intake_reviewer', 'reviewer', $suffix, $users, $fail);
            $contactRow = self::insert($prefix . 'parish_contacts', [
                'parish_id' => $parish, 'email' => $user->user_email, 'wp_user_id' => $user->ID, 'trust' => 'verified',
                'verified_at' => $stamp, 'created_at' => $stamp, 'updated_at' => $stamp,
            ], $fail);
            $check(has_action('admin_post_' . ParishPortal::SUBMIT_ACTION) !== false
                && has_action('admin_post_' . ParishPortal::CANCEL_ACTION) !== false
                && shortcode_exists(ParishPortal::SHORTCODE), 'the portal handlers and shortcode must be registered.');

            // A published event of the contact's parish.
            $seed = self::insert($prefix . 'event_candidates', [
                'parish_id' => $parish, 'status' => 'awaiting_approval', 'match_kind' => 'new', 'confidence' => 1.0,
                'fields' => wp_json_encode([
                    'title' => self::TITLE . $suffix, 'event_date' => $tomorrow->format('Y-m-d'), 'event_time' => '09:00',
                    'event_end_time' => '10:00', 'description' => 'Fictional description.', 'parish_id' => $parish,
                ]), 'recurrence' => '{}', 'notes' => '[]',
                'approved_by' => $reviewer->user_email, 'approved_at' => $stamp, 'approved_via' => 'reviewer',
                'created_at' => $stamp, 'updated_at' => $stamp,
            ], $fail);
            $eventId = $context->candidatePublisher()->publish($seed);
            $posts[] = $eventId;

            // 1. Sign in by emailed link: a GET shows a page, the POST signs in.
            $check(LoginHandler::portalUser($user->user_email, $user->ID) instanceof WP_User, 'a parish contact must be allowed to sign in by link.');
            set_error_handler(static fn (int $severity, string $message): bool => str_contains($message, 'headers already sent'));
            try {
                $tokens = $context->actionTokenService();
                $endpoint = new ActionTokenEndpoint($tokens, $context->actionTokenHandlers(), new ActionTokenRenewalService(
                    $tokens,
                    new ActionTokenRateLimiter(new ActionTokenRateLimitStore(new DatabaseConnection()), new SystemClock(), wp_salt('auth')),
                    $context->mailer()
                ));
                $secret = $tokens->issue(new ActionTokenBinding(ActionTokenPurpose::LOGIN, 'user', $user->ID, $user->user_email))->token();
                $get = $endpoint->respond('GET', $secret, '', '', '', '203.0.113.91');
                preg_match('/name="' . ActionTokenEndpoint::NONCE_FIELD . '" value="([^"]+)"/', $get->body, $nonce);
                $post = $endpoint->respond('POST', '', $secret, 'perform', $nonce[1] ?? '', '203.0.113.91');
                $check($post->statusCode === 200 && str_contains(wp_strip_all_tags($post->body), 'signed in'),
                    'the emailed link must sign the contact in: ' . wp_strip_all_tags($post->body));
                wp_clear_auth_cookie();
            } finally {
                restore_error_handler();
            }

            // 2. The browser now carries the session; the list shows the event.
            wp_set_current_user($user->ID);
            $_GET = [];
            $html = $portal->render();
            $check(str_contains($html, self::TITLE . $suffix) && str_contains($html, 'event=' . $eventId),
                'the contact must see their parish event with its actions.');

            // 3. Edit (ADR 0036): a verified contact's change to a published event goes live at once, with a
            // revision on the trail that notifies the approvers and lets them revert it.
            $event = $context->portalRepository()->event($eventId, [$parish]);
            $check($event !== null, 'the event must be readable in the contact\'s scope.');
            $_POST = ['event_id' => (string) $eventId, ParishPortal::NONCE => wp_create_nonce(ParishPortal::SUBMIT_ACTION)]
                + self::form(CandidateFieldSet::fromFields($event['fields'] ?? [], $event['recurrence'] ?? [])->toInputs());
            $_POST['title'] = self::TITLE . $suffix . ' (changed)';
            $check(str_contains(self::redirected(static fn () => $portal->handleSubmit(), $fail), 'adct_pi_portal_done=published'),
                'a verified contact\'s edit must publish at once.');
            clean_post_cache($eventId);
            $check((string) get_post($eventId)?->post_title === self::TITLE . $suffix . ' (changed)', 'the verified contact\'s edit must be live.');
            $change = $wpdb->get_row($wpdb->prepare(
                "SELECT c.approved_via, c.approved_by, c.status, ch.kind, ch.notified_at FROM {$prefix}event_candidates c "
                . "INNER JOIN {$prefix}event_changes ch ON ch.candidate_id = c.id WHERE c.match_event_id = %d AND c.source = 'portal' "
                . 'ORDER BY c.id DESC LIMIT 1',
                $eventId
            ), ARRAY_A);
            $check(is_array($change) && $change['approved_via'] === 'contact_change' && $change['approved_by'] === $user->user_email
                && $change['status'] === 'published' && $change['kind'] === 'update' && $change['notified_at'] === null,
                'the instant change must be recorded as the contact\'s own, with a change row waiting to notify the approvers.');
            $check(self::queued($queue, $reviewer, $suffix, 'update', $eventId) === null, 'a published contact change must not wait in the approval queue.');

            // 3b. ADR 0037: a poster uploaded with a new event stays private until a person approves that event.
            $storage = $context->storage();
            $posters = new PosterUpload($storage);
            $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
            $row = $posters->store(new PreparedEmailAttachment('Fictional poster.png', 'image/png', strlen($png), hash('sha256', $png), 'pending', 'png', $png));
            $files[] = (string) $row['storage_path'];
            $new = $context->portalRepository()->submit($parish, [
                'title' => self::TITLE . $suffix . ' (poster)', 'event_date' => $tomorrow->format('Y-m-d'), 'event_time' => '11:00',
                'description' => 'Fictional description.', 'parish_id' => $parish,
            ], [], 'new', null, $user->user_email, false, [], $row);
            $shown = $context->posterImages()->forCandidate($new);
            $check(count($shown) === 1 && $shown[0]->goesLiveWithItsEvent(), 'the uploaded poster must be shown to whoever decides the event.');
            $changed = $wpdb->update($prefix . 'event_candidates', [
                'approved_by' => $reviewer->user_email, 'approved_at' => $stamp, 'approved_via' => 'reviewer',
            ], ['id' => $new]);
            $check($changed === 1, 'the poster fixture must be approvable.');
            $withPoster = $context->candidatePublisher()->publish($new);
            $posts[] = $withPoster;
            $media = (int) get_post_thumbnail_id($withPoster);
            if ($media > 0) {
                $posts[] = $media;
            }
            $check($media > 0 && is_file((string) get_attached_file($media)), 'approving the event must publish its poster.');
            $check(is_file($storage->resolveAttachmentPath((string) $row['storage_path'])), 'the stored original must outlive the published copy.');
            $check((string) $wpdb->get_var($wpdb->prepare(
                "SELECT actor FROM {$prefix}audit_log WHERE action = 'source_material_promoted' AND subject_id = %d",
                $withPoster
            )) === $reviewer->user_email, 'the audit trail must name the approver of the poster.');
            $context->sourceMaterialStore()->remove($withPoster, $media);
            $context->candidatePublisher()->publish($new);
            $check(get_post_thumbnail_id($withPoster) === 0, 'using the approval link again must not put back a poster staff removed.');

            // 4. Cancel likewise: live at once, shown as cancelled.
            $_POST = ['event_id' => (string) $eventId, 'reason' => 'Fictional reason', ParishPortal::NONCE => wp_create_nonce(ParishPortal::CANCEL_ACTION)];
            $check(str_contains(self::redirected(static fn () => $portal->handleCancel(), $fail), 'adct_pi_portal_done=published'),
                'a verified contact\'s cancellation must publish at once.');
            $check(get_post_meta($eventId, 'status_flag', true) === 'cancelled', 'the cancellation must mark the event cancelled.');
            $_GET = [];
            $_POST = [];
            $check(str_contains($portal->render(), 'Cancelled'), 'My events must show the event as cancelled.');

            // 4b. Verification is read live: a contact whose trust is withdrawn has no parish here any more, so
            // nothing they sent could publish (CandidatePublisher re-resolves the sender again at publication).
            $wpdb->update($prefix . 'parish_contacts', ['trust' => 'pending'], ['id' => $contactRow]);
            $check($context->portalRepository()->parishesFor($user->ID, $user->user_email) === [],
                'a contact whose verification is withdrawn must lose the parish.');
            $wpdb->update($prefix . 'parish_contacts', ['trust' => 'verified'], ['id' => $contactRow]);

            // 5. Review fixes: staff who also hold a portal role keep the WordPress session length, and a contact
            // row edited to a new address no longer gives the old account the parish.
            $reviewer->add_role('parish_contact');
            $check((int) apply_filters('auth_cookie_expiration', 172800, $reviewer->ID, true) === 172800,
                'a reviewer who is also a parish contact must keep the WordPress session length.');
            $check((int) apply_filters('auth_cookie_expiration', 172800, $user->ID, true) === 365 * DAY_IN_SECONDS,
                'a parish contact must keep the long session.');
            // A portal-only account cannot move itself onto another contact's address (REST, profile.php, wp_update_user).
            wp_set_current_user($user->ID);
            wp_update_user(['ID' => $user->ID, 'user_email' => 'portal-taken-' . $suffix . '@example.test']);
            clean_user_cache($user->ID);
            $check(get_userdata($user->ID)?->user_email === $user->user_email,
                'a portal-only account must not be able to change its own email address.');
            $context->contactService()->updateLink($contactRow, $parish, 'portal-new-' . $suffix . '@example.test', '', '', false);
            $check($context->portalRepository()->parishesFor($user->ID, $user->user_email) === [],
                'the old account must lose the parish once its contact address is changed.');
        } finally {
            wp_set_current_user($originalUser);
            $_GET = [];
            $_POST = [];
            foreach ($posts as $postId) {
                $wpdb->delete($prefix . 'event_changes', ['event_id' => $postId]);
                wp_delete_post($postId, true);
            }
            foreach ($files as $file) {
                $context->storage()->delete($file);
            }
            $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$prefix}event_candidates WHERE parish_id = %d", $parish));
            foreach ($ids as $id) {
                $wpdb->delete($prefix . 'attachments', ['message_id' => 0, 'candidate_id' => (int) $id]);
                $wpdb->delete($prefix . 'audit_log', ['subject_type' => 'event_candidate', 'subject_id' => (int) $id]);
                $wpdb->delete($prefix . 'event_candidates', ['id' => (int) $id]);
            }
            $wpdb->delete($prefix . 'parish_contacts', ['parish_id' => $parish]);
            $wpdb->delete($prefix . 'parishes', ['id' => $parish]);
            foreach ($users as $id) {
                wp_delete_user($id);
            }
        }
    }

    /** @param array<string, mixed> $inputs the edit form's inputs, as the browser posts them */
    private static function form(array $inputs): array
    {
        $post = [];
        foreach ($inputs as $key => $value) {
            if ($key === 'contact') {
                foreach (['name', 'email', 'phone'] as $part) {
                    $post['contact_' . $part] = (string) ($value[$part] ?? '');
                }
            } elseif (is_array($value)) {
                $post[$key] = implode("\n", array_map('strval', $value));
            } elseif (is_bool($value)) {
                if ($value) {
                    $post[$key] = '1';
                }
            } else {
                $post[$key] = (string) $value;
            }
        }

        return $post;
    }

    /** @return array<string, mixed>|null */
    private static function queued(object $queue, WP_User $reviewer, string $suffix, string $kind, int $eventId): ?array
    {
        foreach ($queue->find('awaiting_approval', $reviewer->ID, $reviewer->user_email, true, $suffix, 50, 0) as $row) {
            if (($row['source'] ?? '') === 'portal' && $row['match_kind'] === $kind && (int) $row['match_event_id'] === $eventId
                && ($row['category'] ?? '') === 'approval') {
                return $row;
            }
        }

        return null;
    }

    private static function redirected(callable $handler, callable $fail): string
    {
        $redirect = static function ($location): never {
            throw new ParishPortalRedirect((string) $location);
        };
        $refusal = static fn (): callable => static function ($message) use ($fail): never {
            $fail('My events: a handler refused: ' . wp_strip_all_tags((string) $message));
            throw new ParishPortalRedirect('');
        };
        add_filter('wp_redirect', $redirect, 1);
        add_filter('wp_die_handler', $refusal);
        try {
            $handler();
        } catch (ParishPortalRedirect $caught) {
            return $caught->getMessage();
        } finally {
            remove_filter('wp_redirect', $redirect, 1);
            remove_filter('wp_die_handler', $refusal);
        }

        return '';
    }

    /** @param array<string, mixed> $values */
    private static function insert(string $table, array $values, callable $fail): int
    {
        global $wpdb;
        if ($wpdb->insert($table, $values) !== 1) {
            $fail('My events fixture could not be inserted into ' . $table . ': ' . $wpdb->last_error);
        }

        return (int) $wpdb->insert_id;
    }

    /** @param list<int> $users */
    private static function person(string $role, string $label, string $suffix, array &$users, callable $fail): WP_User
    {
        $login = 'portal-' . $label . '-' . $suffix;
        $id = wp_create_user($login, wp_generate_password(28), $login . '@example.test');
        if (is_wp_error($id)) {
            $fail('My events test user could not be created.');
        }
        $users[] = (int) $id;
        $user = new WP_User((int) $id);
        $user->set_role($role);

        return $user;
    }
}

/** Stands in for the exit after a portal redirect. */
final class ParishPortalRedirect extends RuntimeException
{
}
