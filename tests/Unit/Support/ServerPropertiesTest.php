<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use Kazaminosuke\ModManager\Support\ServerProperties;
use PHPUnit\Framework\TestCase;

final class ServerPropertiesTest extends TestCase
{
    public function test_escaped_target_keys_are_updated_without_changing_their_spelling(): void
    {
        $content = "motd=Keep\nresource-pack=https://example.test/first.zip\nresource\\u002dpack : https://example.test/second.zip\nresource\\-pack-sha1=oldhash\nresource\\ pack=unrelated\n";
        self::assertSame([
            'resource-pack' => 'https://example.test/second.zip',
            'resource-pack-sha1' => 'oldhash',
        ], ServerProperties::resourcePackValues($content));

        $cleared = ServerProperties::withResourcePack($content, null, null);
        self::assertSame("motd=Keep\nresource-pack=\nresource\\u002dpack : \nresource\\-pack-sha1=\nresource\\ pack=unrelated\n", $cleared);
        self::assertSame(['resource-pack' => '', 'resource-pack-sha1' => ''], ServerProperties::resourcePackValues($cleared));
    }

    public function test_updates_existing_values_without_reordering_unrelated_lines(): void
    {
        $content = "# Keep this comment\r\nlevel-name=world\r\nresource-pack = old\r\nresource-pack-sha1=oldhash\r\n";

        self::assertSame(
            "# Keep this comment\r\nlevel-name=world\r\nresource-pack = https://example.test/pack.zip\r\nresource-pack-sha1=0123456789abcdef0123456789abcdef01234567\r\n",
            ServerProperties::withResourcePack(
                $content,
                'https://example.test/pack.zip',
                '0123456789abcdef0123456789abcdef01234567',
            ),
        );
    }

    public function test_differently_cased_keys_do_not_replace_the_minecraft_properties(): void
    {
        self::assertSame(
            "Resource-Pack=typo\nRESOURCE-PACK-SHA1=typo\nresource-pack=https://example.test/pack.zip\nresource-pack-sha1=hash\n",
            ServerProperties::withResourcePack("Resource-Pack=typo\nRESOURCE-PACK-SHA1=typo\n", 'https://example.test/pack.zip', 'hash'),
        );
    }

    public function test_updates_existing_colon_and_whitespace_values_without_duplicates(): void
    {
        self::assertSame(
            "resource-pack : https://example.test/pack.zip\nresource-pack-sha1\thash\n",
            ServerProperties::withResourcePack("resource-pack : old\nresource-pack-sha1\toldhash\n", 'https://example.test/pack.zip', 'hash'),
        );
    }

    public function test_does_not_rewrite_a_resource_pack_like_line_inside_another_property(): void
    {
        $motd = "motd=First line\\\r\n resource-pack=literal text\r\n";
        self::assertSame(
            $motd."resource-pack=https://example.test/pack.zip\r\nresource-pack-sha1=hash\r\n",
            ServerProperties::withResourcePack($motd, 'https://example.test/pack.zip', 'hash'),
        );
    }

    public function test_a_final_continuation_does_not_absorb_an_appended_key(): void
    {
        $updated = ServerProperties::withResourcePack('motd=Keep me\\', 'https://example.test/pack.zip', 'hash');

        self::assertSame("motd=Keep me\\\n\nresource-pack=https://example.test/pack.zip\nresource-pack-sha1=hash", $updated);
        self::assertSame('https://example.test/pack.zip', ServerProperties::resourcePackValues($updated)['resource-pack']);
    }

    public function test_reads_and_replaces_a_wrapped_resource_pack_without_leaving_fragments(): void
    {
        $content = "resource-pack=https://example.test/\\\n\tpack.zip\nresource-pack-sha1=oldhash\nmotd=Keep me\n";
        self::assertSame(
            ['resource-pack' => 'https://example.test/pack.zip', 'resource-pack-sha1' => 'oldhash'],
            ServerProperties::resourcePackValues($content),
        );
        self::assertSame(
            "resource-pack=\nresource-pack-sha1=\nmotd=Keep me\n",
            ServerProperties::withResourcePack($content, null, null),
        );
    }

    public function test_adds_missing_values_using_the_existing_newline_style(): void
    {
        self::assertSame(
            "motd=Example\nresource-pack=https://example.test/pack.zip\nresource-pack-sha1=0123456789abcdef0123456789abcdef01234567",
            ServerProperties::withResourcePack(
                'motd=Example',
                'https://example.test/pack.zip',
                '0123456789abcdef0123456789abcdef01234567',
            ),
        );
    }

    public function test_clears_existing_values_without_removing_the_keys(): void
    {
        self::assertSame(
            "resource-pack=\nresource-pack-sha1=\n",
            ServerProperties::withResourcePack(
                "resource-pack=https://example.test/pack.zip\nresource-pack-sha1=0123456789abcdef0123456789abcdef01234567\n",
                null,
                null,
            ),
        );
    }
}
