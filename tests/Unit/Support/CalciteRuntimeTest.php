<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use Kazaminosuke\ModManager\Support\CalciteRuntime;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CalciteRuntimeTest extends TestCase
{
    #[TestWith([['plugin.wasm' => 'WASM Sandboxed'], true, 'WASM Sandboxed'])]
    #[TestWith([['plugin.wasm' => 'WASM Sandboxed'], false, null])]
    #[TestWith([['linux-x64' => 'Safe Native Calx'], true, 'Safe Native Calx'])]
    #[TestWith([['linux-arm64' => 'Safe Native Calx'], true, null])]
    #[TestWith([['linux-x64' => 'Safe Native Calx', 'plugin.wasm' => 'WASM Sandboxed'], true, 'WASM Sandboxed'])]
    #[TestWith([['linux-x64' => 'Trusted Native', 'plugin.wasm' => 'WASM Sandboxed'], true, 'Trusted Native'])]
    public function test_matches_the_nodes_target_and_wasm_support(array $targets, bool $wasm, ?string $expected): void
    {
        $runtime = new CalciteRuntime('26.4.1', 779, '1.38.0', 'linux-x64', $wasm, null);
        self::assertSame($expected, $runtime->variant($this->entry($targets)));
    }

    #[TestWith(['26.4', 779, '1.38.0', '1.0.2'])]
    #[TestWith(['26.4.1', 778, '1.38.0', '1.0.2'])]
    #[TestWith(['26.4.1', 779, '1.19.0', '1.0.2'])]
    #[TestWith(['26.4.1', 779, '1.38.0', '1.0.0'])]
    public function test_incompatible_builds_are_excluded(string $minecraft, int $protocol, string $api, string $release): void
    {
        $runtime = new CalciteRuntime($minecraft, $protocol, $api, 'linux-x64', true, $release);
        self::assertNull($runtime->variant($this->entry(['linux-x64' => 'Safe Native Calx'])));
    }

    private function entry(array $targets): array
    {
        return [
            'api_version' => '1.20',
            'targets' => (object) $targets,
            'compatibility' => [(object) [
                'mc_version' => '26.4.1',
                'protocol' => 779,
                'server' => (object) ['calcite_version' => '1.0.1'],
            ]],
        ];
    }
}
