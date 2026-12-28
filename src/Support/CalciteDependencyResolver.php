<?php

namespace Kazaminosuke\ModManager\Support;

use RuntimeException;

/** Resolve hard dependencies using Calcite's manifest version requirement rules. */
final class CalciteDependencyResolver
{
    /**
     * @param array<string, list<array<string, mixed>>> $versions
     * @param array<string, array<string, mixed>> $installed
     * @return list<array<string, mixed>> Changed releases, in dependency order.
     */
    public function plan(array $versions, array $installed, array $root): array
    {
        $id = $root['project_id'];
        $candidates = $versions;
        foreach ($installed as $plugin => $current) {
            $current['id'] ??= $current['version_id'];
            $current['project_id'] = $plugin;
            $installed[$plugin] = $current;
            $candidates[$plugin] = [$current, ...($versions[$plugin] ?? [])];
        }
        $candidates[$id] = [$root];
        $attempts = 0;
        $problem = 'Incompatible Calcite dependency requirements.';
        $plan = $this->solve([$id => $root], $candidates, $installed, $attempts, $problem);
        if ($plan === null) {
            throw new RuntimeException($problem);
        }

        return array_values(array_filter($plan, static fn (array $candidate): bool => ($installed[$candidate['project_id']]['id'] ?? null) !== $candidate['id']));
    }

    private function solve(array $selected, array $candidates, array $installed, int &$attempts, string &$problem): ?array
    {
        if (++$attempts > 4096) {
            throw new RuntimeException('Calcite dependency resolution exceeded its search limit.');
        }

        $requirements = [];
        foreach ($selected as $owner => $candidate) {
            foreach ($candidate['calcite_dependencies'] ?? [] as $id => $range) {
                $requirements[$id][$owner] = $range;
            }
        }
        foreach ($requirements as $id => $ranges) {
            if (isset($selected[$id])) {
                if (!$this->accepts($selected[$id], $ranges)) {
                    $problem = "Conflicting Calcite version requirements for [$id]: ".implode(', ', $ranges);

                    return null;
                }

                continue;
            }
            $problem = "No compatible Calcite Store version of [$id] satisfies ".implode(', ', $ranges).'.';
            foreach ($candidates[$id] ?? [] as $candidate) {
                if ($this->accepts($candidate, $ranges)) {
                    $result = $this->solve($selected + [$id => $candidate], $candidates, $installed, $attempts, $problem);
                    if ($result !== null) {
                        return $result;
                    }
                }
            }

            return null;
        }

        // Keep unrelated installed plugins fixed. Their constraints also apply to any dependency we change.
        foreach (array_diff_key($installed, $selected) as $owner => $candidate) {
            foreach (array_intersect_key($candidate['calcite_dependencies'] ?? [], $selected) as $id => $range) {
                if (!$this->accepts($selected[$id], [$range])) {
                    $problem = "Installed Calcite plugin [$owner] requires [$id] ($range).";

                    return null;
                }
            }
        }
        $remaining = $selected + $installed;
        $ordered = [];
        ksort($remaining);
        while ($remaining !== []) {
            $before = count($remaining);
            foreach ($remaining as $id => $candidate) {
                if (array_intersect_key($candidate['calcite_dependencies'] ?? [], $remaining) === []) {
                    $ordered[$id] = $candidate;
                    unset($remaining[$id]);
                }
            }
            if (count($remaining) === $before) {
                $cycle = array_intersect_key($remaining, $selected);
                if ($cycle !== []) {
                    $problem = 'Calcite plugin dependency cycle includes '.implode(', ', array_keys($cycle)).'.';

                    return null;
                }

                break;
            }
        }

        return array_intersect_key($ordered, $selected);
    }

    private function accepts(array $candidate, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (!self::matches($candidate['version_number'], $range)) {
                return false;
            }
        }

        return true;
    }

    public static function matches(string $version, string $requirement): bool
    {
        $actual = self::version($version);
        if ($actual === null) {
            return false;
        }
        [$numbers, $pre] = $actual;
        $eligible = $pre === [];
        $requirement = trim($requirement);
        if (in_array($requirement, ['', '*', 'x', 'X'], true)) {
            return $eligible;
        }
        foreach (explode(',', $requirement) as $part) {
            if (!preg_match('/\A(>=|<=|>|<|=|~|\^)?\s*(\S+)\z/D', trim($part), $match)) {
                return false;
            }
            $operator = $match[1];
            $bound = $match[2];
            if ($bound === '*') {
                continue;
            }
            if (preg_match('/\A(v?\d+(?:\.\d+)?)(?:\.[*xX]){1,2}\z/D', $bound, $wildcard)
                && substr_count($bound, '.') <= 2) {
                $bound = $wildcard[1];
                $operator = $operator ?: '=';
            }
            $parsed = self::version($bound);
            if ($parsed === null) {
                return false;
            }
            [$target, $targetPre, $parts] = $parsed;
            $prefix = $numbers[0] === $target[0] && ($parts < 2 || $numbers[1] === $target[1]);
            $comparison = $parts < 3 && $prefix ? 0 : self::compare($numbers, $pre, $target, $targetPre);
            $exact = $comparison === 0 && $pre === $targetPre;
            $accepted = match ($operator) {
                '=' => $exact,
                '>' => $comparison > 0,
                '<' => $comparison < 0,
                '>=' => $comparison > 0 || $exact,
                '<=' => $comparison < 0 || $exact,
                '~' => $prefix && ($comparison > 0 || $exact),
                default => $comparison >= 0 && $numbers[0] === $target[0]
                    && ($target[0] !== '0' || $parts < 2 || $numbers[1] === $target[1])
                    && ($target[0] !== '0' || $target[1] !== '0' || $parts < 3 || $numbers[2] === $target[2]),
            };
            if (!$accepted) {
                return false;
            }
            $eligible = $eligible || ($parts === 3 && $targetPre !== [] && $numbers === $target);
        }

        return $eligible;
    }

    /** @return array{list<string>, list<string>, int}|null */
    private static function version(string $value): ?array
    {
        if (!preg_match('/\Av?(0|[1-9][0-9]*)(?:\.(0|[1-9][0-9]*))?(?:\.(0|[1-9][0-9]*))?(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', trim($value), $match, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $pre = $match[4] === null ? [] : explode('.', $match[4]);
        foreach ($pre as $identifier) {
            if (ctype_digit($identifier) && strlen($identifier) > 1 && $identifier[0] === '0') {
                return null;
            }
        }

        return [[$match[1], $match[2] ?? '0', $match[3] ?? '0'], $pre, $match[3] !== null ? 3 : ($match[2] !== null ? 2 : 1)];
    }

    private static function compare(array $a, array $aPre, array $b, array $bPre): int
    {
        foreach ($a as $i => $number) {
            $comparison = self::digits($number, $b[$i]);
            if ($comparison !== 0) {
                return $comparison;
            }
        }
        if ($aPre === [] || $bPre === []) {
            return ($bPre !== []) <=> ($aPre !== []);
        }
        foreach ($aPre as $i => $part) {
            if (!isset($bPre[$i])) {
                return 1;
            }
            $other = $bPre[$i];
            $numeric = ctype_digit($part);
            $otherNumeric = ctype_digit($other);
            $comparison = $numeric && $otherNumeric ? self::digits($part, $other)
                : (($otherNumeric <=> $numeric) ?: strcmp($part, $other));
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        return count($aPre) <=> count($bPre);
    }

    private static function digits(string $a, string $b): int
    {
        return (strlen($a) <=> strlen($b)) ?: strcmp($a, $b);
    }
}
