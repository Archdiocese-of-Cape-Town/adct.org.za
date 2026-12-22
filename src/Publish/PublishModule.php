<?php

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Context;
use ADCT\ParishIntake\Module;
use ADCT\ParishIntake\Publish\Events\EventEditor;
use ADCT\ParishIntake\Publish\Events\EventPostType;

final class PublishModule extends Module
{
    public function register(Context $c): void
    {
        $postType = $c->eventPostType(...);
        $editor = $c->eventEditor(...);
        $occurrences = $c->eventOccurrenceHooks(...);
        $keywords = $c->eventTypeKeywords(...);
        $taxonomy = EventPostType::TAXONOMY;

        self::hook('init', $postType, 'register', 5);
        self::hook($taxonomy . '_add_form_fields', $keywords, 'renderAddField');
        self::hook($taxonomy . '_edit_form_fields', $keywords, 'renderEditField');
        self::hook('created_' . $taxonomy, $keywords, 'save');
        self::hook('edited_' . $taxonomy, $keywords, 'save');
        self::hook('add_meta_boxes_adct_event', $editor, 'registerMetaBox');
        self::hook('add_meta_boxes_' . EventPostType::POST_TYPE, $c->changeHistoryBox(...), 'register');
        self::hook('save_post_adct_event', $editor, 'handleSavePost', 10, 3);
        self::hook('save_post_adct_event', $occurrences, 'handleSavePost', 20, 3);
        self::hook('rest_after_insert_adct_event', $occurrences, 'handleRestAfterInsert', 10, 3);
        self::hook('transition_post_status', $occurrences, 'handleStatusTransition', 10, 3);
        self::hook('before_delete_post', $occurrences, 'handleBeforeDeletePost', 10, 2);
        self::hook('rest_request_before_callbacks', $occurrences, 'beginRestWrite', 10, 3);
        self::hook('rest_request_after_callbacks', $occurrences, 'endRestWrite', 10, 3);
        self::hook('rest_post_dispatch', $occurrences, 'filterRestResponse', 10, 3);
        self::hook('admin_notices', $postType, 'renderSetupNotice');
        self::hook('admin_notices', $editor, 'renderValidationNotice');
        self::hook('admin_notices', $occurrences, 'renderFailureNotice');
        self::hook('manage_adct_event_posts_columns', $editor, 'filterColumns');
        self::hook('manage_adct_event_posts_custom_column', $editor, 'renderColumn', 10, 2);
        self::hook('restrict_manage_posts', $editor, 'renderListFilters');
        self::hook('pre_get_posts', $editor, 'filterListQuery');
        // A real [object, method] pair: tests/Integration/verify-plugin.php swaps it out by instance.
        add_filter('posts_where', [$c->eventEditor(), 'filterNextDateWhere'], 10, 2);
        self::hook('rest_pre_insert_adct_event', $editor, 'validateRestRequest', 10, 2);
        self::hook('rest_after_insert_adct_event', $editor, 'markRestFeaturedChoice', 10, 2);
        // Issue #172: promoting source material is its own action and nonce, never a bulk one.
        self::hook('admin_post_' . EventEditor::PROMOTE_SOURCE_MATERIAL_ACTION, $editor, 'handlePromoteSourceMaterial');
        self::hook('admin_post_' . EventEditor::REMOVE_SOURCE_MATERIAL_ACTION, $editor, 'handleRemoveSourceMaterial');
    }
}
