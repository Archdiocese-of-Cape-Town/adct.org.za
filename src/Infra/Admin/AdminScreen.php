<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Admin;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use DateTimeZone;

/**
 * Request, URL, guard and pagination helpers shared by the wp-admin screens.
 *
 * A screen sets PAGE_SLUG (its menu slug) and, when its handlers share one gate, CAPABILITY and DENIED.
 */
abstract class AdminScreen
{
    protected const PAGE_SLUG = '';
    protected const CAPABILITY = '';
    protected const DENIED = 'You do not have permission to access this page.';

    /** Ends the request with a 403 unless the user holds the capability (default: the screen's own). */
    protected function requireCapability(?string $capability = null, ?string $message = null): void
    {
        if (! current_user_can($capability ?? static::CAPABILITY)) {
            wp_die(esc_html__($message ?? static::DENIED, 'adct-parish-intake'), '', ['response' => 403]);
        }
    }

    /** A scalar query argument, unslashed; '' when missing or an array. */
    protected function getText(string $key): string
    {
        return self::scalar($_GET[$key] ?? '');
    }

    /** A scalar posted field, unslashed; '' when missing or an array. */
    protected function postText(string $key): string
    {
        return self::scalar($_POST[$key] ?? '');
    }

    /** The 1-based `paged` query argument. */
    protected function queryPage(): int
    {
        return max(1, absint($this->getText('paged')));
    }

    /** @param array<string, mixed> $arguments */
    protected function pageUrl(array $arguments = []): string
    {
        return add_query_arg(array_merge(['page' => static::PAGE_SLUG], $arguments), admin_url('admin.php'));
    }

    /** @param array<string, mixed> $arguments */
    protected function redirect(array $arguments = []): never
    {
        wp_safe_redirect($this->pageUrl($arguments));
        exit;
    }

    /** The clock's now as a UTC `Y-m-d H:i:s` database timestamp. */
    protected static function utcTimestamp(ClockInterface $clock): string
    {
        return $clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** `needs_review` / `needs-review` as "Needs Review". */
    protected static function label(string $value): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $value));
    }

    /**
     * paginate_links() row for a list of $total rows; filters that are '' or 0 stay out of the links.
     *
     * @param array<string, mixed> $filters
     */
    protected function renderPageLinks(array $filters, int $page, int $total, int $pageSize): void
    {
        $pages = (int) ceil($total / $pageSize);

        if ($pages <= 1) {
            return;
        }

        $links = paginate_links([
            'base' => $this->pageUrl(['paged' => '%#%'] + array_filter(
                $filters,
                static fn (mixed $value): bool => $value !== '' && $value !== 0
            )),
            'format' => '',
            'current' => $page,
            'total' => $pages,
            'type' => 'plain',
        ]);

        if (is_string($links)) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post($links) . '</div></div>';
        }
    }

    /**
     * Previous / "Page n of m" / Next row; $count is the already-worded total, e.g. "12 entries".
     *
     * @param array<string, mixed> $arguments query arguments every link keeps
     */
    protected function renderPrevNext(array $arguments, int $page, int $totalPages, string $count): void
    {
        if ($totalPages <= 1) {
            return;
        }
        ?>
        <div class="tablenav">
            <div class="tablenav-pages">
                <span class="displaying-num"><?php echo esc_html($count); ?></span>
                <span class="pagination-links">
                    <?php if ($page > 1) : ?>
                        <a class="prev-page" href="<?php echo esc_url($this->pageUrl($arguments + ['paged' => $page - 1])); ?>">Previous</a>
                    <?php else : ?>
                        <span class="tablenav-pages-navspan">Previous</span>
                    <?php endif; ?>
                    <span class="paging-input"><?php echo esc_html(sprintf('Page %d of %d', $page, $totalPages)); ?></span>
                    <?php if ($page < $totalPages) : ?>
                        <a class="next-page" href="<?php echo esc_url($this->pageUrl($arguments + ['paged' => $page + 1])); ?>">Next</a>
                    <?php else : ?>
                        <span class="tablenav-pages-navspan">Next</span>
                    <?php endif; ?>
                </span>
            </div>
        </div>
        <?php
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) wp_unslash((string) $value) : '';
    }
}
