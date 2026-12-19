<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Public;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Publish\Events\EventListingGeneration;
use DateTimeImmutable;

final class PublicTestDoubles
{
    public static function term(int $id, string $name, string $slug): \WP_Term
    {
        $term = new \WP_Term();
        $term->term_id = $id;
        $term->name = $name;
        $term->slug = $slug;

        return $term;
    }

    /** A post as get_posts() returns it, with the GMT columns the feed reads. */
    public static function post(int $id, string $title): \stdClass
    {
        return (object) [
            'ID' => $id,
            'post_title' => $title,
            'post_content' => '',
            'post_excerpt' => '',
            'post_status' => 'publish',
            'post_type' => 'adct_event',
            'post_modified_gmt' => '2026-11-30 10:00:00',
            'post_date_gmt' => '2026-11-01 10:00:00',
        ];
    }

    public static function wpPost(int $id, string $title, string $status = 'publish'): \WP_Post
    {
        $post = new \WP_Post($id);
        $post->post_title = $title;
        $post->post_status = $status;

        return $post;
    }
}

final class PublicFixedClock implements ClockInterface
{
    public function __construct(private string $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->now);
    }
}

final class PublicFixedGeneration extends EventListingGeneration
{
    public function current(): string
    {
        return '0';
    }
}

/** Records prepared SQL and answers get_results() by the first matching SQL fragment. */
final class PublicFakeWpdb
{
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $term_relationships = 'wp_term_relationships';
    public string $term_taxonomy = 'wp_term_taxonomy';
    public string $last_error = '';
    /** @var list<array{0: string, 1: list<mixed>}> */
    public array $queries = [];
    /** @var list<array<string, mixed>> Default answer. */
    public array $rows = [];
    /** @var array<string, list<array<string, mixed>>> SQL fragment => answer. */
    public array $answers = [];

    public function prepare(string $sql, mixed ...$args): string
    {
        $this->queries[] = [$sql, $args];

        return $sql;
    }

    public function get_results(string $sql, string $output = 'OBJECT'): array
    {
        foreach ($this->answers as $fragment => $rows) {
            if (str_contains($sql, $fragment)) {
                return $rows;
            }
        }

        return $this->rows;
    }
}
