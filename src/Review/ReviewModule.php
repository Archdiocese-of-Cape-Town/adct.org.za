<?php

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Context;
use ADCT\ParishIntake\Module;
use ADCT\ParishIntake\Review\Attachments\AttachmentImageEndpoint;
use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
use ADCT\ParishIntake\Review\Portal\ParishPortal;

final class ReviewModule extends Module
{
    public function register(Context $c): void
    {
        $page = $c->reviewQueuePage(...);
        $queue = $c->frontEndApprovalQueue(...);
        $login = $c->magicLinkLoginRequestPage(...);
        $portal = $c->parishPortal(...);

        $c->reviewerNotificationPreference()->registerHooks();
        self::hook('admin_enqueue_scripts', $page, 'enqueueDetailAssets');
        self::hook('admin_enqueue_scripts', $page, 'enqueueDetailOcrAssets');
        foreach ([
            'adct_pi_review_bulk' => 'handleBulk',
            'adct_pi_candidate_save' => 'handleSave',
            'adct_pi_candidate_raw_message' => 'handleRawMessage',
            'adct_pi_candidate_attachment' => 'handleAttachment',
            ReviewQueuePage::PROMOTE_SOURCE_ACTION => 'handlePromoteSource',
            ReviewQueuePage::CREATE_MANUAL_ACTION => 'handleCreateManual',
            ReviewQueuePage::RESOLVE_MATCH_ACTION => 'handleResolveMatch',
            ReviewQueuePage::RESEND_CONFIRMATION_ACTION => 'handleResendConfirmation',
        ] as $action => $handler) {
            self::hook('admin_post_' . $action, $page, $handler);
        }

        // #72: deans use the queue on the front end (ADR 0007), never wp-admin.
        self::hook('init', $queue, 'register', 11);
        self::hook('admin_post_' . FrontEndApprovalQueue::BULK_ACTION, $queue, 'handleBulk');
        self::hook('admin_post_' . FrontEndApprovalQueue::SAVE_ACTION, $queue, 'handleSave');
        self::hook('admin_post_' . FrontEndApprovalQueue::REVERT_ACTION, $queue, 'handleRevertRequest');
        self::hook('admin_post_' . FrontEndApprovalQueue::POSTER_ACTION, $queue, 'handlePoster');
        self::hook('init', $login, 'register', 11);
        self::hook('admin_post_' . MagicLinkLoginRequestPage::ACTION, $login, 'handleRequest');
        // Signed-out deans are the point: admin-post.php runs only the nopriv hook for them.
        self::hook('admin_post_nopriv_' . MagicLinkLoginRequestPage::ACTION, $login, 'handleRequest');
        // E9 / ADR 0028: My events for signed-in parish contacts; signed-out posts get no handler.
        self::hook('init', $portal, 'register', 11);
        self::hook('admin_post_' . ParishPortal::SUBMIT_ACTION, $portal, 'handleSubmit');
        self::hook('admin_post_' . ParishPortal::CANCEL_ACTION, $portal, 'handleCancel');
        self::hook('admin_post_' . AttachmentImageEndpoint::ACTION, $c->attachmentImageEndpoint(...), 'handleRequest');
    }
}
