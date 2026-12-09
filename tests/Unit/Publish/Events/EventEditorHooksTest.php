<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Publish\Events;

use ADCT\ParishIntake\Publish\Events\EventEditor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The source-material forms post to admin-post.php, which only runs `admin_post_<action>`.
 * Both handlers were hooked under the bare action name, so adding or removing a file from
 * the event screen did nothing on a real site.
 */
final class EventEditorHooksTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function handlers(): iterable
    {
        yield 'promote' => ['handlePromoteSourceMaterial', 'PROMOTE_SOURCE_MATERIAL_ACTION'];
        yield 'remove' => ['handleRemoveSourceMaterial', 'REMOVE_SOURCE_MATERIAL_ACTION'];
    }

    #[DataProvider('handlers')]
    public function testEachSourceMaterialHandlerIsHookedUnderAdminPost(string $handler, string $constant): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/WordPress/LegacyModule.php');

        self::assertTrue(method_exists(EventEditor::class, $handler));
        self::assertSame(1, preg_match('/\$this->hook\(([^;]*?), \$editor, \'' . $handler . '\'\);/', $source, $hook), $handler . ' is not hooked.');
        self::assertSame("'admin_post_' . EventEditor::" . $constant, $hook[1]);
    }
}
