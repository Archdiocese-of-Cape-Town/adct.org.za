<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Login;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Support\SystemClock;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use Throwable;

/**
 * The shortcode and block where a dean or a parish contact asks for a sign-in link (#72, ADR 0007, ADR 0028). The form posts to
 * admin-post.php, which runs `admin_post_nopriv_` for signed-out visitors. The answer is the same
 * whether or not the address has an account; only a rate limit is told apart, and the limiter runs
 * before the lookup. A portal account's request also issues a token and queues a mail, so it takes a
 * little longer; the per-IP limit bounds how often anyone can sample that difference.
 */
final class MagicLinkLoginRequestPage
{
    public const SHORTCODE = 'adct_approval_queue_login';
    public const BLOCK = 'adct/approval-queue-login';
    public const ACTION = 'adct_pi_request_magic_link';
    public const INVITATION_HOURS = 72;

    public function __construct(
        private ActionTokenService $tokens,
        private ActionTokenRateLimiter $limiter,
        private MailerInterface $mailer,
        private ClockInterface $clock = new SystemClock()
    ) {
    }

    public function register(): void
    {
        add_shortcode(self::SHORTCODE, [$this, 'render']);
        if (function_exists('register_block_type')) {
            register_block_type(self::BLOCK, [
                'api_version' => 2,
                'title' => __('Parish approval queue sign-in', 'adct-parish-intake'),
                'category' => 'widgets',
                'attributes' => [],
                'render_callback' => fn (): string => $this->render(),
            ]);
        }
    }

    /**
     * The form's POST, via admin_post_ and admin_post_nopriv_. No nonce: a signed-out nonce is the same for
     * every visitor, and a page cache would serve it until it expired and broke the form for everyone.
     * Forging this POST only mails a link to the account's own address, which anyone can ask for anyway.
     */
    public function handleRequest(): void
    {
        $email = is_string($_POST['adct_pi_email'] ?? null) ? sanitize_email(wp_unslash($_POST['adct_pi_email'])) : '';
        if ($email !== '' && is_email($email)) {
            $wait = $this->limiter->loginWait($email, ActionTokenRateLimiter::clientAddress($_SERVER));
            if ($wait > 0) {
                wp_die(
                    esc_html(match (true) {
                        $wait === ActionTokenRateLimiter::LOGIN_BUSY_WAIT_SECONDS
                            => __('Many sign-in links have been requested in the last hour. Please try again in a few minutes.', 'adct-parish-intake'),
                        $wait > ActionTokenRateLimiter::LOGIN_COOLDOWN_SECONDS
                            => __('Too many sign-in links have been requested from this device. Please wait an hour and try again.', 'adct-parish-intake'),
                        default => __('A sign-in link was requested for this address a moment ago. Please wait a minute and try again.', 'adct-parish-intake'),
                    }),
                    esc_html__('Please wait', 'adct-parish-intake'),
                    ['response' => 429]
                );
                return;
            }
            $this->send($email);
        }
        wp_die(
            esc_html__(
                'If that address belongs to a deanery approver or a parish contact, a sign-in link is on its way. '
                . 'It works once and expires in 30 minutes. Archdiocese staff sign in with their password.',
                'adct-parish-intake'
            ),
            esc_html__('Check your email', 'adct-parish-intake'),
            ['response' => 200]
        );
    }

    /** Queues the link (ADR 0011); a failure is logged, never shown, so it cannot reveal the account. */
    private function send(string $email): void
    {
        $user = LoginHandler::portalUser($email);
        if ($user === null) {
            return;
        }
        $place = LoginHandler::isApprover($user) ? __('the parish event approval queue', 'adct-parish-intake') : __('My events', 'adct-parish-intake');
        $this->queue(
            $user,
            null,
            LoginHandler::isApprover($user)
                ? __('Your sign-in link for the parish approval queue', 'adct-parish-intake')
                : __('Your sign-in link for My events', 'adct-parish-intake'),
            sprintf(
                /* translators: %s: the approval queue or My events. */
                __('Somebody asked to sign in to %s with this address. If that was you, use the link below. The link works once and expires in 30 minutes.', 'adct-parish-intake'),
                $place
            )
        );
    }

    /**
     * ADR 0029: an administrator's invitation to My events, a single-use sign-in link that lasts 72 hours.
     * Returns false when the account is not a portal account or the email could not be queued.
     */
    public function invite(string $email): bool
    {
        $user = LoginHandler::portalUser($email);

        return $user !== null && $this->queue(
            $user,
            self::INVITATION_HOURS,
            __('You are invited to My events', 'adct-parish-intake'),
            sprintf(
                /* translators: %d: hours the link lasts. */
                __('The archdiocese events team has given you access to My events, where you can see, change and add your parish events. Use the link below to sign in. It works once and expires in %d hours; after that, ask for a new sign-in link on the events website.', 'adct-parish-intake'),
                self::INVITATION_HOURS
            )
        );
    }

    private function queue(\WP_User $user, ?int $hours, string $subject, string $intro): bool
    {
        try {
            $token = $this->tokens->issue(
                new ActionTokenBinding(ActionTokenPurpose::LOGIN, 'user', (int) $user->ID, (string) $user->user_email),
                $hours === null ? null : $this->clock->now()->modify('+' . $hours . ' hours')
            )->token();
            $url = ActionTokenEndpoint::urlForToken($token);
            $result = $this->mailer->enqueue(new OutboundEmail(
                (string) $user->user_email,
                $subject,
                '<p>' . esc_html($intro) . '</p><p><a href="' . esc_url($url) . '">'
                    . esc_html__('Sign in', 'adct-parish-intake') . '</a></p>',
                $intro . "\n\n" . $url,
                MailPriority::LOGIN_OR_CONFIRMATION,
                'magic-link-login:' . hash('sha256', $token)
            ));
            if (! in_array($result->status, [MailQueueStatus::QUEUED, MailQueueStatus::SENDING, MailQueueStatus::SENT], true)) {
                error_log('[ADCT Parish Intake] A sign-in link could not be queued (' . $result->status->value . ').');

                return false;
            }

            return true;
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] A sign-in link could not be sent: ' . $failure->getMessage());

            return false;
        }
    }

    public function render(): string
    {
        $error = is_string($_GET['adct_pi_login_error'] ?? null) ? sanitize_key(wp_unslash($_GET['adct_pi_login_error'])) : '';
        $notice = [
            'expired' => __('That sign-in link has expired. Please request a new one.', 'adct-parish-intake'),
            'used' => __('That sign-in link has already been used. Please request a new one.', 'adct-parish-intake'),
        ][$error] ?? null;

        return '<div class="adct-approval-queue-login">'
            . ($notice === null ? '' : '<p class="adct-notice adct-notice-error">' . esc_html($notice) . '</p>')
            . '<p>' . esc_html__(
                'Enter the email address you use for parish notices and we will send you a sign-in link.',
                'adct-parish-intake'
            ) . '</p>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<p><label for="adct_pi_email">' . esc_html__('Email address', 'adct-parish-intake') . '</label>'
            . '<input type="email" id="adct_pi_email" name="adct_pi_email" required /></p>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '" />'
            . '<p><button type="submit" class="wp-button button">'
            . esc_html__('Send me a sign-in link', 'adct-parish-intake')
            . '</button></p></form></div>';
    }
}
