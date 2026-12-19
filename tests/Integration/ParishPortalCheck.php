<?php

declare(strict_types=1);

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

            // 3. Edit: a pending change in the approval queue, the event untouched until approved.
            $event = $context->portalRepository()->event($eventId, [$parish]);
            $check($event !== null, 'the event must be readable in the contact\'s scope.');
            $_POST = ['event_id' => (string) $eventId, ParishPortal::NONCE => wp_create_nonce(ParishPortal::SUBMIT_ACTION)]
                + self::form(CandidateFieldSet::fromFields($event['fields'] ?? [], $event['recurrence'] ?? [])->toInputs());
            $_POST['title'] = self::TITLE . $suffix . ' (changed)';
            $check(str_contains(self::redirected(static fn () => $portal->handleSubmit(), $fail), 'adct_pi_portal_done=change'),
                'an edit must be sent for approval.');
            $check((string) get_post($eventId)?->post_title === self::TITLE . $suffix, 'an edit must not publish before approval.');
            $change = self::queued($queue, $reviewer, $suffix, 'update', $eventId);
            $check($change !== null, 'the change must reach the approval queue as a portal update of the event.');
            $check(($change['confirmed_by'] ?? '') === $user->user_email, 'the submission must count as the contact\'s confirmation.');
            $check((int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$prefix}audit_log WHERE subject_type = 'event_candidate' AND subject_id = %d AND action = 'submitter_confirmed'",
                (int) ($change['id'] ?? 0)
            )) === 1, 'the confirmation must be in the audit log.');
            $check($queue->decide((int) ($change['id'] ?? 0), 'approve', $reviewer->ID, $reviewer->user_email, true) === 'decided'
                && $context->candidatePublisher()->publish((int) $change['id']) === $eventId,
                'an approver must be able to approve and publish the change.');
            clean_post_cache($eventId);
            $check((string) get_post($eventId)?->post_title === self::TITLE . $suffix . ' (changed)', 'the approved change must be live.');

            // 4. Cancel likewise: requested here, decided in the queue, then shown as cancelled.
            $_POST = ['event_id' => (string) $eventId, 'reason' => 'Fictional reason', ParishPortal::NONCE => wp_create_nonce(ParishPortal::CANCEL_ACTION)];
            $check(str_contains(self::redirected(static fn () => $portal->handleCancel(), $fail), 'adct_pi_portal_done=cancel'),
                'a cancellation must be sent for approval.');
            $check(get_post_meta($eventId, 'status_flag', true) !== 'cancelled', 'a cancellation must wait for approval.');
            $cancel = self::queued($queue, $reviewer, $suffix, 'cancellation', $eventId);
            $check($cancel !== null, 'the cancellation must reach the approval queue.');
            $check($queue->decide((int) ($cancel['id'] ?? 0), 'approve', $reviewer->ID, $reviewer->user_email, true) === 'decided'
                && $context->candidatePublisher()->publish((int) $cancel['id']) === $eventId,
                'an approver must be able to approve the cancellation.');
            $check(get_post_meta($eventId, 'status_flag', true) === 'cancelled', 'an approved cancellation must mark the event cancelled.');
            $_GET = [];
            $_POST = [];
            $check(str_contains($portal->render(), 'Cancelled'), 'My events must show the event as cancelled.');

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
            $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$prefix}event_candidates WHERE parish_id = %d", $parish));
            foreach ($ids as $id) {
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
