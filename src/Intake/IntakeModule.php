<?php

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Context;
use ADCT\ParishIntake\Module;

final class IntakeModule extends Module
{
    public function register(Context $c): void
    {
        $mailboxes = $c->mailboxesPage(...);
        self::hook('admin_post_adct_pi_save_mailbox', $mailboxes, 'handleSaveMailbox');
        self::hook('admin_post_adct_pi_test_mailbox', $mailboxes, 'handleTestConnection');
        self::hook('admin_post_adct_pi_create_mailbox_processed_folder', $mailboxes, 'handleCreateProcessedFolder');
        self::hook('admin_post_adct_pi_reprocess_inbound_messages', $c->inboundMessagesPage(...), 'handleReprocess');
        self::hook('admin_post_adct_pi_save_source', $c->sourcesPage(...), 'handleSaveSource');
    }
}
