<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use Kazaminosuke\ModManager\Support\CalciteSettingsDocument;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CalciteSettingsDocumentTest extends TestCase
{
    public function test_changes_only_requested_properties_and_keeps_manual_values(): void
    {
        $before = "# operator note\ntrusted-plugins=other,alpha\nwasm-plugins=*\ncustom=value\n";
        $after = CalciteSettingsDocument::setListItem($before, 'trusted-plugins', 'alpha', false);
        $after = CalciteSettingsDocument::setListItem($after, 'trusted-plugins', 'beta', true);
        self::assertSame("# operator note\ntrusted-plugins=other,beta\nwasm-plugins=*\ncustom=value\n", $after);
        self::assertSame(['*'], CalciteSettingsDocument::list($after, 'wasm-plugins'));
    }

    public function test_updates_one_capability_without_rewriting_other_toml_or_comments(): void
    {
        $before = "# hand edited\n[plugins.alpha]\ngrant = [\"files\"] # keep comment\ncustom = 42\n\n[plugins.other]\ndeny = [\"commands\"]\n";
        $after = CalciteSettingsDocument::setCapability($before, 'alpha', 'console', 'grant', true);
        self::assertSame("# hand edited\n[plugins.alpha]\ngrant = [\"files\", \"console\"] # keep comment\ncustom = 42\n\n[plugins.other]\ndeny = [\"commands\"]\n", $after);
        self::assertSame(['files', 'console'], CalciteSettingsDocument::capabilities($after, 'alpha')['grant']);
        self::assertSame(['commands'], CalciteSettingsDocument::capabilities($after, 'other')['deny']);
    }

    public function test_does_not_replace_multiline_operator_settings(): void
    {
        $this->expectException(RuntimeException::class);
        CalciteSettingsDocument::setCapability("[plugins.alpha]\ngrant = [\n  \"files\", # operator note\n]\n", 'alpha', 'console', 'grant', true);
    }

    public function test_empty_changes_leave_missing_settings_untouched(): void
    {
        self::assertSame('', CalciteSettingsDocument::setListItem('', 'wasm-plugins', 'alpha', false));
        self::assertSame('', CalciteSettingsDocument::setCapability('', 'alpha', 'files', 'deny', false));
    }

    public function test_refuses_duplicate_properties(): void
    {
        $this->expectException(RuntimeException::class);
        CalciteSettingsDocument::setListItem("trusted-plugins=a\ntrusted-plugins=b\n", 'trusted-plugins', 'c', true);
    }
}
