<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use DomainException;

/**
 * The text of a published event post. Titles and descriptions come from email, calendar feeds, RSS and the
 * portal, so they are untrusted whoever approves them: WordPress only filters post fields on save for a user
 * without `unfiltered_html`, and an administrator or editor approving in wp-admin has it. This is therefore
 * applied in the one place the post is written, whatever the publishing user is. A value identical to what the
 * event already holds is left alone, so a cancellation does not rewrite (or strip) an editor's own markup.
 */
final class PublicationContent
{
    public static function forPost(string $description, ?string $live): string
    {
        return $live !== null && $description === $live ? $description : wp_kses_post($description);
    }

    public static function title(string $title, ?string $live): string
    {
        if ($live !== null && $title === $live) {
            return $title;
        }
        $text = wp_strip_all_tags($title);
        // WordPress saves a post with a description and no title, so a title that was only markup stops here.
        if ($text === '') {
            throw new DomainException('The candidate needs a title before publication.');
        }

        return $text;
    }
}
