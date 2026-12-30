<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Enums;

use Kazaminosuke\ModManager\Enums\MinecraftLoader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class MinecraftLoaderTagsTest extends TestCase
{
    #[TestWith(['pufferfish', MinecraftLoader::Paper])]
    #[TestWith(['leaves', MinecraftLoader::Paper])]
    #[TestWith(['leaf', MinecraftLoader::Paper])]
    #[TestWith(['divinemc', MinecraftLoader::Purpur])]
    #[TestWith(['canvasmc', MinecraftLoader::Folia])]
    public function test_server_fork_tags_map_to_the_plugin_api_they_load(string $tag, MinecraftLoader $expected): void
    {
        self::assertSame($expected, MinecraftLoader::fromTags(['minecraft', $tag]));
    }

    public function test_the_ambiguous_canvas_tag_is_not_guessed(): void
    {
        // Modrinth's "canvas" is a shader loader, not CanvasMC.
        self::assertNull(MinecraftLoader::fromTags(['minecraft', 'canvas']));
    }

    public function test_tags_typed_with_capitals_or_spaces_still_match(): void
    {
        self::assertSame(MinecraftLoader::Paper, MinecraftLoader::fromTags(['Minecraft', ' Paper ']));
        self::assertSame(MinecraftLoader::NeoForge, MinecraftLoader::fromTags(['MINECRAFT', 'NeoForge', 'java']));
        self::assertNull(MinecraftLoader::fromTags(['Paper']));
    }
}
