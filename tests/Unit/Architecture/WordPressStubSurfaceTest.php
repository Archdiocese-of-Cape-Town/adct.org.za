<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Architecture;

use ADCT\ParishIntake\Tests\Support\StubSurface;
use PHPUnit\Framework\TestCase;

/**
 * Pins the WordPress surface the shared stub files provide, so a future feature
 * cannot widen it by accident.
 *
 * The failure this exists to prevent (#216): the shared stubs are a mutable
 * surface with no owner, and a new stub that answers permissively — a
 * `current_user_can()` that returns true, an `is_email()` that accepts
 * everything — shapes the behaviour of every unrelated suite that happens to
 * load the same file, and does so silently. Nothing in a normal test run
 * notices, because the tests that would notice are the ones the stub was never
 * meant to serve.
 *
 * So the surface itself is a test subject. Each stub file's own declarations
 * are listed below and asserted exactly:
 *
 *  - Adding a function is a visible diff against this list. That is the point:
 *    it forces the author to state what the new stub answers and why.
 *  - Removing one is a visible diff too, so a stub cannot quietly disappear and
 *    leave a test passing for the wrong reason.
 *  - Renaming or re-namespacing one is a visible diff, which is what makes the
 *    later surface-by-surface split reviewable one move at a time.
 *
 * The lists are read per file rather than as one union, because a shared file's
 * union is exactly the thing that grew unchecked: if the whole surface were
 * pinned as one list, adding to any file would look like an unrelated edit
 * somewhere far away. Per file, the diff says which surface gained the stub.
 *
 * `StubSurface` tokenises the file rather than loading it, because every test
 * file is included into one process before any test runs; asking what is
 * defined at runtime would report the union of load order, not this file's
 * contribution.
 */
final class WordPressStubSurfaceTest extends TestCase
{
    /**
     * The files under tests/Support. A new file here has to be listed, so the
     * shared directory cannot grow by silence.
     *
     * @var list<string>
     */
    private const STUB_FILES = [
        'AdminWordPressStubs.php',
        'DelegatingTokenStore.php',
        'DirectoryWordPressStubs.php',
        'EmailFixtureLoader.php',
        'EmailFixtureResult.php',
        'FixtureComparator.php',
        'FixtureDirectorySnapshotLoader.php',
        'FrontQueueWordPressStubs.php',
        'IntakeWordPressStubs.php',
        'MailQueueWordPressStubs.php',
        'NotifyModeFakes.php',
        'OpsWordPressStubs.php',
        'PdfFixtureIntegrity.php',
        'ReviewAttachmentStubs.php',
        'ReviewWordPressStubs.php',
        'StubSurface.php',
        'WordPressAuthDoubles.php',
                'WordPressCapabilityStubs.php',
                'WordPressEventEditorStubs.php',
                'WordPressMediaStubs.php',
                'WordPressOptionsStubs.php',
                'WordPressPublicEventStubs.php',
                'WordPressStubs.php',
            ];

    /**
     * The free-function WordPress surface each file declares.
     *
     * Namespace-qualified names are what production code actually resolves at a
     * call site: `ADCT\ParishIntake\Review\Approval\current_user_can()` is a
     * different declaration from the Admin-namespace one, and a test in one
     * namespace cannot be shaped by the other. Global names are bare, because
     * production calling unqualified `esc_url()` from a namespace resolves
     * through the file's `use` statements to the global one.
     *
     * @var array<string, list<string>>
     */
    private const FUNCTION_SURFACE = [
        'AdminWordPressStubs.php' => [
            'ADCT\ParishIntake\Infra\Admin\absint',
            'ADCT\ParishIntake\Infra\Admin\add_query_arg',
            'ADCT\ParishIntake\Infra\Admin\admin_url',
            'ADCT\ParishIntake\Infra\Admin\current_user_can',
            'ADCT\ParishIntake\Infra\Admin\esc_html',
            'ADCT\ParishIntake\Infra\Admin\esc_html__',
            'ADCT\ParishIntake\Infra\Admin\esc_url',
            'ADCT\ParishIntake\Infra\Admin\screen_stub',
            'ADCT\ParishIntake\Infra\Admin\wp_die',
            'ADCT\ParishIntake\Infra\Admin\wp_safe_redirect',
            'ADCT\ParishIntake\Infra\Admin\wp_unslash',
            'ADCT\ParishIntake\Tests\Doubles\Admin\absint',
            'ADCT\ParishIntake\Tests\Doubles\Admin\add_query_arg',
            'ADCT\ParishIntake\Tests\Doubles\Admin\admin_url',
            'ADCT\ParishIntake\Tests\Doubles\Admin\error_log',
            'ADCT\ParishIntake\Tests\Doubles\Admin\esc_attr',
            'ADCT\ParishIntake\Tests\Doubles\Admin\esc_html',
            'ADCT\ParishIntake\Tests\Doubles\Admin\esc_html__',
                        'ADCT\ParishIntake\Tests\Doubles\Admin\esc_textarea',
                        'ADCT\ParishIntake\Tests\Doubles\Admin\esc_url',
                        'ADCT\ParishIntake\Tests\Doubles\Admin\esc_url_raw',
                        'ADCT\ParishIntake\Tests\Doubles\Admin\sanitize_email',
                                                'ADCT\ParishIntake\Tests\Doubles\Admin\sanitize_key',
                                                'ADCT\ParishIntake\Tests\Doubles\Admin\sanitize_text_field',
                        'ADCT\ParishIntake\Tests\Doubles\Admin\selected',
                        'ADCT\ParishIntake\Tests\Doubles\Admin\wp_unslash',
                    ],
                    'EmailFixtureLoader.php' => [],
        'DirectoryWordPressStubs.php' => [
            'ADCT\ParishIntake\Directory\absint',
            'ADCT\ParishIntake\Directory\add_query_arg',
            'ADCT\ParishIntake\Directory\admin_url',
            'ADCT\ParishIntake\Directory\check_admin_referer',
            'ADCT\ParishIntake\Directory\checked',
            'ADCT\ParishIntake\Directory\delete_transient',
            'ADCT\ParishIntake\Directory\directory_stub',
            'ADCT\ParishIntake\Directory\disabled',
            'ADCT\ParishIntake\Directory\error_log',
            'ADCT\ParishIntake\Directory\esc_attr',
            'ADCT\ParishIntake\Directory\esc_html',
            'ADCT\ParishIntake\Directory\esc_html__',
            'ADCT\ParishIntake\Directory\esc_textarea',
            'ADCT\ParishIntake\Directory\esc_url',
            'ADCT\ParishIntake\Directory\esc_url_raw',
            'ADCT\ParishIntake\Directory\get_current_user_id',
            'ADCT\ParishIntake\Directory\get_option',
            'ADCT\ParishIntake\Directory\get_transient',
            'ADCT\ParishIntake\Directory\sanitize_key',
            'ADCT\ParishIntake\Directory\sanitize_text_field',
            'ADCT\ParishIntake\Directory\sanitize_textarea_field',
            'ADCT\ParishIntake\Directory\sanitize_title',
            'ADCT\ParishIntake\Directory\selected',
            'ADCT\ParishIntake\Directory\set_transient',
            'ADCT\ParishIntake\Directory\submit_button',
            'ADCT\ParishIntake\Directory\wp_cache_delete',
            'ADCT\ParishIntake\Directory\wp_die',
            'ADCT\ParishIntake\Directory\wp_nonce_field',
            'ADCT\ParishIntake\Directory\wp_nonce_url',
        ],
        'EmailFixtureResult.php' => [],
        'DelegatingTokenStore.php' => [],
        'FixtureComparator.php' => [],
        'FixtureDirectorySnapshotLoader.php' => [],
        'FrontQueueWordPressStubs.php' => [
            'ADCT\ParishIntake\Review\Approval\__',
            'ADCT\ParishIntake\Review\Approval\absint',
            'ADCT\ParishIntake\Review\Approval\add_query_arg',
            'ADCT\ParishIntake\Review\Approval\add_shortcode',
            'ADCT\ParishIntake\Review\Approval\admin_url',
            'ADCT\ParishIntake\Review\Approval\current_user_can',
            'ADCT\ParishIntake\Review\Approval\esc_attr',
            'ADCT\ParishIntake\Review\Approval\esc_html',
            'ADCT\ParishIntake\Review\Approval\esc_html__',
            'ADCT\ParishIntake\Review\Approval\esc_url',
            'ADCT\ParishIntake\Review\Approval\home_url',
            'ADCT\ParishIntake\Review\Approval\is_user_logged_in',
            'ADCT\ParishIntake\Review\Approval\remove_query_arg',
            'ADCT\ParishIntake\Review\Approval\sanitize_key',
            'ADCT\ParishIntake\Review\Approval\sanitize_text_field',
            'ADCT\ParishIntake\Review\Approval\sanitize_textarea_field',
            'ADCT\ParishIntake\Review\Approval\wp_get_current_user',
            'ADCT\ParishIntake\Review\Approval\wp_get_referer',
            'ADCT\ParishIntake\Review\Approval\wp_nonce_field',
            'ADCT\ParishIntake\Review\Approval\wp_safe_redirect',
            'ADCT\ParishIntake\Review\Approval\wp_unslash',
            'ADCT\ParishIntake\Review\Approval\wp_verify_nonce',
        ],
        'MailQueueWordPressStubs.php' => [
            'ADCT\ParishIntake\Infra\Mail\add_action',
            'ADCT\ParishIntake\Infra\Mail\get_option',
            'ADCT\ParishIntake\Infra\Mail\remove_action',
            'ADCT\ParishIntake\Infra\Mail\wp_mail',
        ],
        'NotifyModeFakes.php' => [],
        'IntakeWordPressStubs.php' => [
            'ADCT\ParishIntake\Intake\Admin\absint',
            'ADCT\ParishIntake\Intake\Admin\add_query_arg',
            'ADCT\ParishIntake\Intake\Admin\add_submenu_page',
            'ADCT\ParishIntake\Intake\Admin\admin_url',
            'ADCT\ParishIntake\Intake\Admin\check_admin_referer',
            'ADCT\ParishIntake\Intake\Admin\checked',
            'ADCT\ParishIntake\Intake\Admin\current_user_can',
            'ADCT\ParishIntake\Intake\Admin\disabled',
            'ADCT\ParishIntake\Intake\Admin\error_log',
            'ADCT\ParishIntake\Intake\Admin\esc_attr',
            'ADCT\ParishIntake\Intake\Admin\esc_html',
            'ADCT\ParishIntake\Intake\Admin\esc_html__',
            'ADCT\ParishIntake\Intake\Admin\esc_url',
            'ADCT\ParishIntake\Intake\Admin\intake_stub',
            'ADCT\ParishIntake\Intake\Admin\number_format_i18n',
            'ADCT\ParishIntake\Intake\Admin\sanitize_key',
            'ADCT\ParishIntake\Intake\Admin\sanitize_text_field',
            'ADCT\ParishIntake\Intake\Admin\selected',
            'ADCT\ParishIntake\Intake\Admin\submit_button',
            'ADCT\ParishIntake\Intake\Admin\wp_die',
            'ADCT\ParishIntake\Intake\Admin\wp_nonce_field',
            'ADCT\ParishIntake\Intake\Admin\wp_safe_redirect',
            'ADCT\ParishIntake\Intake\Admin\wp_unslash',
        ],
        'OpsWordPressStubs.php' => [
            'ADCT\ParishIntake\Ops\__',
            'ADCT\ParishIntake\Ops\absint',
            'ADCT\ParishIntake\Ops\add_action',
            'ADCT\ParishIntake\Ops\add_menu_page',
            'ADCT\ParishIntake\Ops\add_query_arg',
            'ADCT\ParishIntake\Ops\add_submenu_page',
            'ADCT\ParishIntake\Ops\admin_url',
            'ADCT\ParishIntake\Ops\check_admin_referer',
            'ADCT\ParishIntake\Ops\checked',
            'ADCT\ParishIntake\Ops\current_user_can',
            'ADCT\ParishIntake\Ops\error_log',
            'ADCT\ParishIntake\Ops\esc_attr',
            'ADCT\ParishIntake\Ops\esc_html',
            'ADCT\ParishIntake\Ops\esc_html__',
            'ADCT\ParishIntake\Ops\esc_textarea',
            'ADCT\ParishIntake\Ops\esc_url',
            'ADCT\ParishIntake\Ops\esc_url_raw',
            'ADCT\ParishIntake\Ops\get_current_screen',
            'ADCT\ParishIntake\Ops\is_admin',
            'ADCT\ParishIntake\Ops\is_email',
            'ADCT\ParishIntake\Ops\ops_checked',
            'ADCT\ParishIntake\Ops\ops_stub',
            'ADCT\ParishIntake\Ops\plugins_url',
            'ADCT\ParishIntake\Ops\sanitize_email',
            'ADCT\ParishIntake\Ops\sanitize_key',
            'ADCT\ParishIntake\Ops\sanitize_text_field',
            'ADCT\ParishIntake\Ops\sanitize_textarea_field',
            'ADCT\ParishIntake\Ops\selected',
            'ADCT\ParishIntake\Ops\submit_button',
            'ADCT\ParishIntake\Ops\wp_die',
            'ADCT\ParishIntake\Ops\wp_json_encode',
            'ADCT\ParishIntake\Ops\wp_nonce_field',
            'ADCT\ParishIntake\Ops\wp_nonce_url',
            'ADCT\ParishIntake\Ops\wp_safe_redirect',
            'ADCT\ParishIntake\Ops\wp_unslash',
        ],
        'PdfFixtureIntegrity.php' => [],
        'ReviewWordPressStubs.php' => [
            'ADCT\ParishIntake\Review\__',
            'ADCT\ParishIntake\Review\absint',
            'ADCT\ParishIntake\Review\add_menu_page',
            'ADCT\ParishIntake\Review\add_query_arg',
            'ADCT\ParishIntake\Review\add_shortcode',
            'ADCT\ParishIntake\Review\add_submenu_page',
            'ADCT\ParishIntake\Review\admin_url',
            'ADCT\ParishIntake\Review\check_admin_referer',
            'ADCT\ParishIntake\Review\checked',
            'ADCT\ParishIntake\Review\current_user_can',
            'ADCT\ParishIntake\Review\error_log',
            'ADCT\ParishIntake\Review\esc_attr',
            'ADCT\ParishIntake\Review\esc_html',
            'ADCT\ParishIntake\Review\esc_html__',
            'ADCT\ParishIntake\Review\esc_textarea',
            'ADCT\ParishIntake\Review\esc_url',
            'ADCT\ParishIntake\Review\get_current_screen',
            'ADCT\ParishIntake\Review\get_current_user_id',
            'ADCT\ParishIntake\Review\get_option',
            'ADCT\ParishIntake\Review\get_post_meta',
            'ADCT\ParishIntake\Review\home_url',
            'ADCT\ParishIntake\Review\is_admin',
            'ADCT\ParishIntake\Review\is_user_logged_in',
            'ADCT\ParishIntake\Review\nocache_headers',
            'ADCT\ParishIntake\Review\plugins_url',
            'ADCT\ParishIntake\Review\register_block_type',
            'ADCT\ParishIntake\Review\remove_query_arg',
            'ADCT\ParishIntake\Review\review_fallback',
            'ADCT\ParishIntake\Review\review_stub',
            'ADCT\ParishIntake\Review\sanitize_email',
            'ADCT\ParishIntake\Review\sanitize_key',
            'ADCT\ParishIntake\Review\sanitize_text_field',
            'ADCT\ParishIntake\Review\sanitize_textarea_field',
            'ADCT\ParishIntake\Review\selected',
            'ADCT\ParishIntake\Review\wp_die',
            'ADCT\ParishIntake\Review\wp_enqueue_script',
            'ADCT\ParishIntake\Review\wp_enqueue_style',
            'ADCT\ParishIntake\Review\wp_get_current_user',
            'ADCT\ParishIntake\Review\wp_get_referer',
            'ADCT\ParishIntake\Review\wp_nonce_field',
            'ADCT\ParishIntake\Review\wp_safe_redirect',
            'ADCT\ParishIntake\Review\wp_unslash',
            'ADCT\ParishIntake\Review\wp_verify_nonce',
        ],
        'StubSurface.php' => [],
        'WordPressAuthDoubles.php' => [
            'ADCT\ParishIntake\Review\Approval\get_user_by',
            'ADCT\ParishIntake\Tests\Doubles\Auth\__',
            'ADCT\ParishIntake\Tests\Doubles\Auth\esc_attr',
            'ADCT\ParishIntake\Tests\Doubles\Auth\esc_html',
            'ADCT\ParishIntake\Tests\Doubles\Auth\esc_html__',
                        'ADCT\ParishIntake\Tests\Doubles\Auth\esc_textarea',
                                    'ADCT\ParishIntake\Tests\Doubles\Auth\esc_url',
            'ADCT\ParishIntake\Tests\Doubles\Auth\get_user_by',
            'ADCT\ParishIntake\Tests\Doubles\Auth\is_email',
            'ADCT\ParishIntake\Tests\Doubles\Auth\sanitize_email',
            'ADCT\ParishIntake\Tests\Doubles\Auth\sanitize_key',
            'ADCT\ParishIntake\Tests\Doubles\Auth\sanitize_text_field',
            'ADCT\ParishIntake\Tests\Doubles\Auth\user_can',
            'ADCT\ParishIntake\Tests\Doubles\Auth\wp_set_auth_cookie',
            'ADCT\ParishIntake\Tests\Doubles\Auth\wp_unslash',
            'register_block_type',
        ],
        'WordPressCapabilityStubs.php' => [
            'ADCT\ParishIntake\Review\Approval\current_user_can',
            'ADCT\ParishIntake\Review\Approval\get_user_meta',
            'ADCT\ParishIntake\Review\Approval\get_userdata',
            'ADCT\ParishIntake\Review\Approval\get_users',
            'ADCT\ParishIntake\Review\Approval\update_user_meta',
            'ADCT\ParishIntake\Review\Approval\user_can',
            'ADCT\ParishIntake\Tests\Doubles\Admin\current_user_can',
            'wp_get_current_user',
        ],
                                    'WordPressEventEditorStubs.php' => [
                                                                            'ADCT\ParishIntake\Publish\Events\__',
                                                                            'ADCT\ParishIntake\Publish\Events\absint',
                                                                            'ADCT\ParishIntake\Publish\Events\add_meta_box',
                                                                            'ADCT\ParishIntake\Publish\Events\admin_url',
                                                                            'ADCT\ParishIntake\Publish\Events\check_admin_referer',
                                                                            'ADCT\ParishIntake\Publish\Events\current_user_can',
                                                                            'ADCT\ParishIntake\Publish\Events\error_log',
                                                                            'ADCT\ParishIntake\Publish\Events\esc_attr',
                                                                            'ADCT\ParishIntake\Publish\Events\esc_html',
                                                                            'ADCT\ParishIntake\Publish\Events\esc_html__',
                                                                            'ADCT\ParishIntake\Publish\Events\esc_html_e',
                                                                            'ADCT\ParishIntake\Publish\Events\esc_textarea',
                                                                            'ADCT\ParishIntake\Publish\Events\esc_url',
                                                                            'ADCT\ParishIntake\Publish\Events\get_current_user_id',
                                                                            'ADCT\ParishIntake\Publish\Events\get_post_meta',
                                                                            'ADCT\ParishIntake\Publish\Events\get_post_type',
                                                                            'ADCT\ParishIntake\Publish\Events\get_transient',
                                                                            'ADCT\ParishIntake\Publish\Events\remove_meta_box',
                                                                            'ADCT\ParishIntake\Publish\Events\selected',
                                                                            'ADCT\ParishIntake\Publish\Events\wp_die',
                                                                            'ADCT\ParishIntake\Publish\Events\wp_nonce_field',
                                                                            'ADCT\ParishIntake\Publish\Events\wp_safe_redirect',
                                                                        ],
                                                                        'WordPressMediaStubs.php' => [
                                                                            'delete_post_meta',
                                                                            'delete_post_thumbnail',
                                                                            'get_attached_file',
                                                                            'get_post_meta',
                                                                            'get_post_thumbnail_id',
                                                                            'set_post_thumbnail',
                                                                            'update_post_meta',
                                                                            'wp_check_filetype_and_ext',
                                                                            'wp_delete_attachment',
                                                                            'wp_delete_file',
                                                                            'wp_generate_attachment_metadata',
                                                                            'wp_get_attachment_url',
                                                                            'wp_handle_sideload',
                                                                            'wp_insert_attachment',
                                                                            'wp_update_attachment_metadata',
                                                                            'wp_update_post',
                                                                        ],
                                                                        'WordPressOptionsStubs.php' => [
                    // OcrSettings (Intake\Ocr) and CallGate (Infra\Http) forward to the same store.
                    'ADCT\ParishIntake\Infra\Http\get_option',
                    'ADCT\ParishIntake\Infra\Http\update_option',
                    'ADCT\ParishIntake\Infra\Jobs\get_option',
                    'ADCT\ParishIntake\Infra\Jobs\update_option',
                    'ADCT\ParishIntake\Intake\Ocr\get_option',
                    'ADCT\ParishIntake\Ops\add_option',
            'ADCT\ParishIntake\Ops\delete_option',
            'ADCT\ParishIntake\Ops\get_option',
            'ADCT\ParishIntake\Ops\update_option',
            'new_options_database',
        ],
        'ReviewAttachmentStubs.php' => [
            'ADCT\ParishIntake\Review\Attachments\esc_attr',
            'ADCT\ParishIntake\Review\Attachments\esc_html',
            'ADCT\ParishIntake\Review\Attachments\esc_html__',
            'ADCT\ParishIntake\Review\Attachments\esc_url',
        ],
        'WordPressPublicEventStubs.php' => [
            // `get_children` is stubbed so a test can prove the event page never calls it (#172).
            'ADCT\ParishIntake\Public\absint',
            'ADCT\ParishIntake\Public\add_query_arg',
            'ADCT\ParishIntake\Public\checked',
            'ADCT\ParishIntake\Public\esc_attr',
            'ADCT\ParishIntake\Public\esc_html',
            'ADCT\ParishIntake\Public\esc_url',
            'ADCT\ParishIntake\Public\esc_url_raw',
            'ADCT\ParishIntake\Public\get_post',
            'ADCT\ParishIntake\Public\get_post_meta',
            'ADCT\ParishIntake\Public\get_posts',
            'ADCT\ParishIntake\Public\get_term_by',
            'ADCT\ParishIntake\Public\get_terms',
            'ADCT\ParishIntake\Public\get_the_title',
            'ADCT\ParishIntake\Public\get_transient',
            'ADCT\ParishIntake\Public\home_url',
            'ADCT\ParishIntake\Public\is_wp_error',
            'ADCT\ParishIntake\Public\remove_query_arg',
            'ADCT\ParishIntake\Public\rest_url',
            'ADCT\ParishIntake\Public\sanitize_text_field',
            'ADCT\ParishIntake\Public\selected',
            'ADCT\ParishIntake\Public\set_transient',
            'ADCT\ParishIntake\Public\update_meta_cache',
            'ADCT\ParishIntake\Public\wp_get_object_terms',
            'ADCT\ParishIntake\Public\wp_parse_url',
            'ADCT\ParishIntake\Public\wp_unslash',
            'get_children',
            'get_permalink',
            'has_post_thumbnail',
            'sanitize_email',
            'wp_get_attachment_image_src',
            'wp_kses_post',
            'wp_strip_all_tags',
        ],
        'WordPressStubs.php' => [
            'ADCT\ParishIntake\Infra\Tokens\__',
            'ADCT\ParishIntake\Infra\Tokens\add_query_arg',
            'ADCT\ParishIntake\Infra\Tokens\error_log',
            'ADCT\ParishIntake\Infra\Tokens\esc_attr',
            'ADCT\ParishIntake\Infra\Tokens\esc_html',
            'ADCT\ParishIntake\Infra\Tokens\esc_html__',
            'ADCT\ParishIntake\Infra\Tokens\esc_textarea',
            'ADCT\ParishIntake\Infra\Tokens\esc_url',
            'ADCT\ParishIntake\Infra\Tokens\home_url',
            'ADCT\ParishIntake\Infra\Tokens\wp_create_nonce',
            'ADCT\ParishIntake\Infra\Tokens\wp_verify_nonce',
            'ADCT\ParishIntake\Review\Approval\__',
            'ADCT\ParishIntake\Review\Approval\add_action',
            'ADCT\ParishIntake\Review\Approval\checked',
            'ADCT\ParishIntake\Review\Approval\esc_html',
            'ADCT\ParishIntake\Review\Approval\esc_html__',
            'ADCT\ParishIntake\Review\Approval\selected',
            'ADCT\ParishIntake\Review\Approval\wp_die',
            'ADCT\ParishIntake\Review\Approval\wp_nonce_field',
            'ADCT\ParishIntake\Review\Approval\wp_unslash',
            'ADCT\ParishIntake\Review\Approval\wp_verify_nonce',
            'ADCT\ParishIntake\Tests\Doubles\Admin\__',
            'ADCT\ParishIntake\Tests\Doubles\Admin\add_action',
            'ADCT\ParishIntake\Tests\Doubles\Admin\add_query_arg',
            'ADCT\ParishIntake\Tests\Doubles\Admin\admin_url',
            'ADCT\ParishIntake\Tests\Doubles\Admin\check_admin_referer',
            'ADCT\ParishIntake\Tests\Doubles\Admin\esc_html__',
            'ADCT\ParishIntake\Tests\Doubles\Admin\get_current_screen',
            'ADCT\ParishIntake\Tests\Doubles\Admin\is_admin',
            'ADCT\ParishIntake\Tests\Doubles\Admin\wp_die',
            'ADCT\ParishIntake\Tests\Doubles\Admin\wp_unslash',
            'ADCT\ParishIntake\Tests\Doubles\Auth\add_query_arg',
            'ADCT\ParishIntake\Tests\Doubles\Auth\home_url',
            'absint',
            'esc_attr',
            'esc_html',
            'esc_url',
            'plugins_url',
            'sanitize_text_field',
            'wp_enqueue_script',
            'wp_enqueue_style',
            'wp_nonce_field',
            'wp_safe_redirect',
        ],
    ];

    /**
     * The fake classes each file declares.
     *
     * Pinned by name because `WP_User` is what the approval guards type-check
     * against, and a test asserting on a different user object proves nothing.
     *
     * @var array<string, list<string>>
     */
    private const CLASS_SURFACE = [
        'AdminWordPressStubs.php' => [],
        'DelegatingTokenStore.php' => ['ADCT\ParishIntake\Tests\Support\DelegatingTokenStore'],
        'DirectoryWordPressStubs.php' => [],
        'EmailFixtureLoader.php' => ['ADCT\ParishIntake\Tests\Support\EmailFixtureLoader'],
        'EmailFixtureResult.php' => [
            'ADCT\ParishIntake\Tests\Support\EmailFixtureResult',
            'ADCT\ParishIntake\Tests\Support\FixturePublicationStore',
        ],
        'FixtureComparator.php' => ['ADCT\ParishIntake\Tests\Support\FixtureComparator'],
        'FixtureDirectorySnapshotLoader.php' => [
            'ADCT\ParishIntake\Tests\Support\FixtureDirectorySnapshotLoader',
            'ADCT\ParishIntake\Tests\Support\FixtureDirectorySnapshotProvider',
        ],
        'FrontQueueWordPressStubs.php' => ['FrontQueueRedirected'],
        'MailQueueWordPressStubs.php' => ['ADCT\ParishIntake\Infra\Mail\MailQueueWordPressFixture'],
        'NotifyModeFakes.php' => [
            'ADCT\ParishIntake\Tests\Support\NotifyModeClock',
            'ADCT\ParishIntake\Tests\Support\NotifyModeDatabase',
        ],
        'IntakeWordPressStubs.php' => [],
        'OpsWordPressStubs.php' => [],
        'PdfFixtureIntegrity.php' => ['ADCT\ParishIntake\Tests\Support\PdfFixtureIntegrity'],
        'ReviewAttachmentStubs.php' => [],
        'ReviewWordPressStubs.php' => [],
        'StubSurface.php' => ['ADCT\ParishIntake\Tests\Support\StubSurface'],
        'WordPressAuthDoubles.php' => ['WP_User'],
                'WordPressCapabilityStubs.php' => ['WP_User'],
                        // The editor gateway's source-material controls reject uploads that arrive
                        // as WP_Error, and render a REST request body, so those two fakes are
                        // declared here rather than by whichever suite reaches for them first.
                        'WordPressEventEditorStubs.php' => ['WP_Error', 'WP_Post', 'WP_REST_Request'],
                        'WordPressOptionsStubs.php' => ['FakeWordPressOptionsDatabase'],
                        // The promotion gateway declares no fake classes of its own: the
                        // `WP_Post` and `WP_Error` it reads come from the editor stubs above.
                        'WordPressMediaStubs.php' => [],
                        // Same WP_Post shape as the editor stubs, so either may load first.
                        'WordPressPublicEventStubs.php' => ['WP_Post', 'WP_REST_Response', 'WP_Term'],
                        'WordPressStubs.php' => [
                    'AdctTestNonceRefused',
                    'AdctTestRedirect',
                    'AdctTestWpDie',
                    'WP_Screen',
        ],
    ];

    /**
     * The shared stub files this test has an opinion about.
     *
     * The fixture helpers are listed above because a new *support* file should
     * also be deliberate, but they declare no WordPress surface: they are
     * ordinary test doubles, guarded by their own tests. The WordPress stand-ins
     * are the shared mutable surface #216 is about.
     *
     * @return array<string, array{0: string}>
     */
    public static function stubFiles(): array
    {
        $cases = [];

        foreach (self::STUB_FILES as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    /**
     * The shared stub files as they exist on disk, matched against the list
     * above. A file that appears without being listed fails here, which is the
     * cheapest moment to make someone state what it stubs.
     */
    public function testEverySupportFileIsAccountedFor(): void
    {
        $this->assertSame(self::STUB_FILES, StubSurface::stubFiles());
    }

    /**
     * @param string $file
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stubFiles')]
    public function testTheWordPressFunctionSurfaceIsPinned(string $file): void
    {
        $this->assertSame(
            self::FUNCTION_SURFACE[$file],
            StubSurface::declaredFunctions($this->path($file)),
            sprintf(
                '%s declares a different WordPress function surface than this test pins. '
                . 'Adding a stub is allowed and often right — but it widens a surface every '
                . 'suite in that namespace shares, so do it deliberately: update the list here '
                . 'in the same commit and say in the commit body what the new stub answers.',
                $file
            )
        );
    }

    /**
     * @param string $file
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stubFiles')]
    public function testTheFakeClassSurfaceIsPinned(string $file): void
    {
        $this->assertSame(
            self::CLASS_SURFACE[$file],
            StubSurface::declaredClasses($this->path($file)),
            $file . ' declares a different fake class surface than this test pins.'
        );
    }

    /**
     * A stub that grants a capability by default is the specific accident that
     * makes a guard test pass for the wrong reason, so it is refused as a
     * standing rule rather than left to review.
     *
     * The rule is about *default* behaviour, not about the function existing:
     * `current_user_can()` legitimately reads a per-test global, because a test
     * has to be able to say who holds a capability. What it must not do is answer
     * `true` when nobody has said so. So the check is that the capability stub's
     * answer is derived from a test-set global rather than a literal.
     */
    public function testNoCapabilityStubAnswersTrueByDefault(): void
    {
        foreach (self::FUNCTION_SURFACE as $file => $functions) {
            foreach ($functions as $function) {
                if (! str_ends_with($function, 'current_user_can') && ! str_ends_with($function, 'user_can')) {
                    continue;
                }

                $source = (string) file_get_contents($this->path($file));

                $this->assertDoesNotMatchRegularExpression(
                    '/function\s+' . preg_quote(basename(str_replace('\\', '/', $function)), '/') . '\s*\([^)]*\)\s*:\s*bool\s*\{\s*return\s+true\s*;/',
                    $source,
                    sprintf(
                        '%s declares %s() returning true unconditionally. A guard test would then '
                        . 'pass because every request was authorised, not because the guard ran.',
                        $file,
                        $function
                    )
                );
            }
        }
    }

    private function path(string $file): string
    {
        return dirname(__DIR__, 2) . '/Support/' . $file;
    }
}
