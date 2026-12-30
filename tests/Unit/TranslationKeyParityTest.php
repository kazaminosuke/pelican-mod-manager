<?php

namespace Kazaminosuke\ModManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class TranslationKeyParityTest extends TestCase
{
    public function test_supported_translation_files_have_the_same_leaf_keys(): void
    {
        $root = dirname(__DIR__, 2).'/lang';
        $keys = [];

        foreach (['en', 'ja', 'de'] as $locale) {
            $keys[$locale] = $this->leafKeys(require $root.'/'.$locale.'/strings.php');
        }

        self::assertSame($keys['en'], $keys['ja']);
        self::assertSame($keys['en'], $keys['de']);
        self::assertNotContains('server_mod_manager.enabled', $keys['en']);
        self::assertNotContains('server_mod_manager.enabled_helper', $keys['en']);
    }

    public function test_every_egg_resolution_source_has_a_label(): void
    {
        $root = dirname(__DIR__, 2);
        $resolved = (string) file_get_contents($root.'/src/Support/ResolvedEggProfile.php');
        self::assertSame(1, preg_match('/@param ([\'a-z_|]+) \$source/', $resolved, $match));
        $sources = array_map(static fn (string $source): string => trim($source, "'"), explode('|', $match[1]));
        self::assertContains('server_jar', $sources);

        foreach (['en', 'ja', 'de'] as $locale) {
            $page = (require $root.'/lang/'.$locale.'/strings.php')['page'];
            foreach ($sources as $source) {
                self::assertArrayHasKey('resolved_by_'.$source, $page, "$locale lacks a label for $source");
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private function leafKeys(array $values, string $prefix = ''): array
    {
        $keys = [];

        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $keys = [...$keys, ...$this->leafKeys($value, $path)];
            } else {
                $keys[] = $path;
            }
        }

        sort($keys);

        return $keys;
    }
}
