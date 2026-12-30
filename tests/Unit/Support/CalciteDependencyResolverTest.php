<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use Kazaminosuke\ModManager\Support\CalciteDependencyResolver;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CalciteDependencyResolverTest extends TestCase
{
    public function test_resolves_transitive_dependencies_in_load_order_and_keeps_satisfying_installs(): void
    {
        $plan = (new CalciteDependencyResolver())->plan([
            'root' => [$this->version('root', '2.0.0', ['library' => '^1.0'])],
            'library' => [$this->version('library', '1.2.0', ['base' => '>=2.0, <3']), $this->version('library', '1.0.0')],
            'base' => [$this->version('base', '2.1.0'), $this->version('base', '1.9.0')],
        ], ['base' => ['version_id' => 'installed-base', 'version_number' => '2.0.0']], $this->version('root', '2.0.0', ['library' => '^1.0']));

        self::assertSame(['library', 'root'], array_column($plan, 'project_id'));
        self::assertSame('1.2.0', $plan[0]['version_number']);
    }

    public function test_rejects_missing_versions_conflicts_and_cycles(): void
    {
        $resolver = new CalciteDependencyResolver();
        try {
            $resolver->plan(['root' => [$this->version('root', '1.0.0', ['missing' => '^1'])]], [], $this->version('root', '1.0.0', ['missing' => '^1']));
            self::fail('Missing dependencies must fail closed.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('No compatible', $error->getMessage());
        }

        try {
            $a = $this->version('a', '1.0.0', ['b' => '*']);
            $b = $this->version('b', '1.0.0', ['a' => '*']);
            $resolver->plan(['a' => [$a], 'b' => [$b]], [], $a);
            self::fail('Dependency cycles must fail closed.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('cycle', $error->getMessage());
        }
    }

    public function test_backtracks_when_a_second_dependency_narrows_the_range(): void
    {
        $root = $this->version('root', '1.0.0', ['api' => '^1', 'bridge' => '*']);
        $plan = (new CalciteDependencyResolver())->plan([
            'api' => [$this->version('api', '1.5.0'), $this->version('api', '1.1.0')],
            'bridge' => [$this->version('bridge', '1.0.0', ['api' => '<1.2'])],
        ], [], $root);

        self::assertSame(['api', 'bridge', 'root'], array_column($plan, 'project_id'));
        self::assertSame('1.1.0', $plan[0]['version_number']);
    }

    public function test_protects_constraints_of_unrelated_installed_plugins(): void
    {
        $this->expectExceptionMessage('Installed Calcite plugin [bridge] requires [api]');
        (new CalciteDependencyResolver())->plan([], [
            'bridge' => $this->version('bridge', '1.0.0', ['api' => '^1']),
            'api' => $this->version('api', '1.0.0'),
        ], $this->version('api', '2.0.0'));
    }

    public function test_matches_calcite_semver_bounds_and_prerelease_rules(): void
    {
        self::assertTrue(CalciteDependencyResolver::matches('1.4.2', '^1.2'));
        self::assertFalse(CalciteDependencyResolver::matches('2.0.0', '^1.2'));
        self::assertTrue(CalciteDependencyResolver::matches('2.4.0', '>=2, <3'));
        self::assertTrue(CalciteDependencyResolver::matches('1.2.9', '1.2.*'));
        self::assertFalse(CalciteDependencyResolver::matches('1.2.0-pre.1', '^1.2'));
        self::assertTrue(CalciteDependencyResolver::matches('1.2.0-pre.1', '>=1.2.0-pre.1, <2'));
        self::assertFalse(CalciteDependencyResolver::matches('1.3.0-pre.1', '>=1.2.0-pre.1, <2'));
        self::assertTrue(CalciteDependencyResolver::matches('1.2.9', '=1.2'));
        self::assertFalse(CalciteDependencyResolver::matches('1.2.9', '>1.2'));
        self::assertTrue(CalciteDependencyResolver::matches('0.0.8', '^0.0'));
        self::assertTrue(CalciteDependencyResolver::matches('v1.2.3+build-number', '*'));
    }

    /** @param array<string, string> $dependencies
     * @return array<string, mixed>
     */
    private function version(string $id, string $version, array $dependencies = []): array
    {
        return ['project_id' => $id, 'id' => $id.'-'.$version, 'version_number' => $version, 'calcite_dependencies' => $dependencies];
    }
}
