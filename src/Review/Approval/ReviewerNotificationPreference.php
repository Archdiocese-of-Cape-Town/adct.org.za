<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Auth\Capabilities;

/** A reviewer's approval-email frequency and reminder switch, on their WordPress profile. */
final class ReviewerNotificationPreference
{
    private const NONCE_ACTION_PREFIX = 'adct_pi_notify_mode_';

    public function registerHooks(): void
    {
        add_action('show_user_profile', [$this, 'render']);
        add_action('edit_user_profile', [$this, 'render']);
        add_action('personal_options_update', [$this, 'save']);
        add_action('edit_user_profile_update', [$this, 'save']);
    }

    public function render(\WP_User $user): void
    {
        if (! current_user_can('edit_user', $user->ID) || ! user_can($user, Capabilities::REVIEW)) {
            return;
        }
        $digest = get_user_meta($user->ID, ApprovalRecipients::REVIEWER_MODE_META_KEY, true) === 'digest';
        $reminders = ApprovalRecipients::remindersOn(get_user_meta($user->ID, ApprovalRecipients::REVIEWER_REMINDERS_META_KEY, true));
        echo '<h2>' . esc_html__('Event approval emails', 'adct-parish-intake') . '</h2>'
            . '<p><label for="adct_pi_notify_mode">'
            . esc_html__('How often should approval requests be emailed?', 'adct-parish-intake')
            . '</label> <select id="adct_pi_notify_mode" name="adct_pi_notify_mode">'
            . '<option value="each"' . selected(! $digest, true, false) . '>'
            . esc_html__('As events arrive', 'adct-parish-intake') . '</option>'
            . '<option value="digest"' . selected($digest, true, false) . '>'
            . esc_html__('Daily digest', 'adct-parish-intake') . '</option></select></p>'
            . '<p><label for="adct_pi_approval_reminders">'
            . '<input type="checkbox" id="adct_pi_approval_reminders" name="adct_pi_approval_reminders" value="1"'
            . checked($reminders, true, false) . ' /> '
            . esc_html__('Email me a reminder when an event has been waiting for a decision for several days.', 'adct-parish-intake')
            . '</label></p>';
        wp_nonce_field(self::NONCE_ACTION_PREFIX . $user->ID, 'adct_pi_notify_nonce');
    }

    public function save(int $userId): void
    {
        if (! isset($_POST['adct_pi_notify_mode']) && ! isset($_POST['adct_pi_notify_nonce'])) {
            return;
        }
        if (! current_user_can('edit_user', $userId) || ! user_can($userId, Capabilities::REVIEW)
            || ! is_string($_POST['adct_pi_notify_nonce'] ?? null)
            || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['adct_pi_notify_nonce'])), self::NONCE_ACTION_PREFIX . $userId)) {
            wp_die(esc_html__('Approval notification settings could not be verified.', 'adct-parish-intake'), '', ['response' => 403]);
        }
        $mode = isset($_POST['adct_pi_notify_mode']) ? sanitize_text_field(wp_unslash($_POST['adct_pi_notify_mode'])) : '';
        if (! in_array($mode, ['each', 'digest'], true)) {
            wp_die(esc_html__('Choose per-item notices or a daily digest.', 'adct-parish-intake'), '', ['response' => 400]);
        }
        // An unticked checkbox is absent from the POST, so absence means "off". Each write is read back.
        foreach ([
            [ApprovalRecipients::REVIEWER_MODE_META_KEY, $mode,
                esc_html__('The approval notification setting could not be saved.', 'adct-parish-intake')],
            [ApprovalRecipients::REVIEWER_REMINDERS_META_KEY, isset($_POST['adct_pi_approval_reminders']) ? '1' : '0',
                esc_html__('The approval reminder setting could not be saved.', 'adct-parish-intake')],
        ] as [$key, $value, $failure]) {
            update_user_meta($userId, $key, $value);
            if ((string) get_user_meta($userId, $key, true) !== $value) {
                wp_die($failure, '', ['response' => 503]);
            }
        }
    }
}
