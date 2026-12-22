<?php

namespace ADCT\ParishIntake\Public;

use ADCT\ParishIntake\Context;
use ADCT\ParishIntake\Module;

final class PublicModule extends Module
{
    public function register(Context $c): void
    {
        $listing = $c->publicEventListing(...);
        self::hook('template_redirect', $c->publicIcsFeed(...), 'handleRequest', 1);
        self::hook('init', $c->publicEventPage(...), 'register', 12);
        self::hook('init', $listing, 'register', 10);
        self::hook('rest_api_init', $listing, 'registerRestRoute');
        self::hook('wp_enqueue_scripts', $listing, 'styles');
        self::hook('save_post_adct_event', $listing, 'invalidate', 30);
        self::hook('rest_after_insert_adct_event', $listing, 'invalidateTerms', 30);
        self::hook('transition_post_status', $listing, 'invalidateOnStatus', 30, 3);
        self::hook('before_delete_post', $listing, 'invalidate', 30);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $metaHook) {
            self::hook($metaHook, $listing, 'invalidateMeta', 10, 2);
        }
        self::hook('set_object_terms', $listing, 'invalidateTerms', 10, 1);
    }
}
