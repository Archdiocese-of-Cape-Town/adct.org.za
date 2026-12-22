<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Core\Sources\FeedEvent;
use ADCT\ParishIntake\Core\Sources\FoundItems;
use RuntimeException;

/**
 * Reads an RSS or Atom document already fetched by HttpClient (ADR 0033) with the SimplePie copy WordPress
 * ships, so nothing is added to the release zip. SimplePie only parses here: it is given the body, never a
 * URL, and has its cache off. Item text is untrusted and comes back as capped plain text.
 */
final class RssFeedReader
{
    /** Items looked at per document; feeds list the newest first. */
    public const MAX_ITEMS = 50;

    /**
     * $feedUrl is the address the body came from: the base a relative item link resolves against. It is never
     * fetched; without it a relative link has no host and is dropped.
     *
     * @return list<array{key: string, title: string, link: string, text: string, published: int|null}>
     */
    public function read(string $body, string $feedUrl): array
    {
        $feed = self::simplePie();
        $feed->set_raw_data($body);
        $feed->enable_cache(false);
        $feed->enable_order_by_date(false);
        // SimplePie reports a bad document as a user notice as well as error(); the error() text is enough.
        $level = error_reporting(error_reporting() & ~E_USER_NOTICE);
        try {
            $ok = $feed->init();
        } finally {
            error_reporting($level);
        }
        if (! $ok || $feed->error() !== null) {
            throw new RuntimeException('The address did not return an RSS or Atom feed.');
        }
        if (preg_match('~\Ahttps?://~i', $feedUrl) === 1) {
            // Set only after init(), which would otherwise fetch it; links read later resolve against it.
            $feed->feed_url = $feedUrl;
        }
        $items = [];
        foreach ($feed->get_items(0, self::MAX_ITEMS) as $item) {
            $title = FeedEvent::plainText((string) $item->get_title(), 200);
            $link = (string) $item->get_permalink();
            $link = preg_match('~\Ahttps?://~i', $link) === 1 ? mb_substr($link, 0, 500) : '';
            $text = FeedEvent::plainText((string) ($item->get_content() ?? $item->get_description() ?? ''), 8000, true);
            if ($title === '' && $text === '') {
                continue;
            }
            $date = $item->get_date('U');
            $items[] = [
                'key' => FoundItems::key((string) $item->get_id(false), $link, $title),
                'title' => $title,
                'link' => $link,
                'text' => $text,
                'published' => is_numeric($date) ? (int) $date : null,
            ];
        }

        return $items;
    }

    /** WordPress's bundled SimplePie, loaded on first use (the plain or the namespaced class, ADR 0024). */
    private static function simplePie(): object
    {
        if (! class_exists('SimplePie\SimplePie') && ! class_exists('SimplePie') && defined('ABSPATH') && defined('WPINC')) {
            require_once ABSPATH . WPINC . '/class-simplepie.php';
        }
        $class = class_exists('SimplePie\SimplePie') ? 'SimplePie\SimplePie' : (class_exists('SimplePie') ? 'SimplePie' : null);

        return $class !== null ? new $class() : throw new RuntimeException('The feed reader (SimplePie) is not available.');
    }
}
