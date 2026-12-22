<?php

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Context;
use ADCT\ParishIntake\Module;

final class DirectoryModule extends Module
{
    public function register(Context $c): void
    {
        foreach ([
            'save_parish' => 'handleSaveParish',
            'bulk_assign_parishes' => 'handleBulkAssign',
            'venue_action' => 'handleVenueAction',
            'venue_backfill' => 'handleVenueBackfill',
            'parish_contact' => 'handleContactAction',
            'directory_import_preview' => 'handleImportPreview',
            'directory_import_confirm' => 'handleImportConfirm',
            'directory_export' => 'handleExport',
        ] as $action => $handler) {
            self::hook('admin_post_adct_pi_' . $action, $c->parishesPage(...), $handler);
        }
        foreach ([
            'save_deanery' => 'handleSaveDeanery',
            'deactivate_deanery' => 'handleDeactivateDeanery',
            'deanery_approver' => 'handleApproverAction',
        ] as $action => $handler) {
            self::hook('admin_post_adct_pi_' . $action, $c->deaneriesPage(...), $handler);
        }
        self::hook('admin_post_adct_pi_sender_action', $c->sendersPage(...), 'handleAction');
    }
}
