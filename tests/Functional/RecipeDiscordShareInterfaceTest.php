<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecipeDiscordShareInterfaceTest extends TestCase
{
    #[Test]
    public function recipePageProvidesClipboardControlsForSingleAndMultipleMessages(): void
    {
        $projectDirectory = dirname(__DIR__, 2);
        $template = file_get_contents($projectDirectory.'/templates/recipe/show.html.twig');
        $javascript = file_get_contents($projectDirectory.'/public/js/recipe-discord-share.js');

        self::assertIsString($template);
        self::assertIsString($javascript);
        self::assertStringContainsString('data-discord-share-button', $template);
        self::assertStringContainsString('data-discord-copy-message', $template);
        self::assertStringContainsString('Message {{ loop.index }}/{{ loop.length }}', $template);
        self::assertStringContainsString('navigator.clipboard.writeText', $javascript);
        self::assertStringContainsString('messageSections.length > 1', $javascript);
        self::assertStringContainsString('shareDialog.showModal()', $javascript);
        self::assertStringContainsString('✓ Copié pour Discord', $javascript);
    }
}
