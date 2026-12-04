<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Services;

/**
 * Works out which Node major a repository asks for: `.nvmrc` or `.node-version` first, then
 * `engines.node` in package.json. The deploy scripts install that major from nodejs.org
 * when it isn't the one provisioning installed.
 */
final class NodeVersion
{
    /** The major provisioning installs (provision.sh). */
    public const SYSTEM = 22;

    /** Majors the deploy scripts may install. */
    public const OLDEST = 18;

    public const LATEST = 26;

    /**
     * @param  array<string, mixed>|null  $package
     * @return array{major: int|null, reason: string}|null null when the repo doesn't say;
     *                                                     major null when it asks for one Upentra can't install
     */
    public function resolve(?string $versionFile, ?array $package): ?array
    {
        $pinned = $this->fromVersionFile($versionFile);

        if ($pinned !== null) {
            return $this->supported($pinned)
                ? ['major' => $pinned, 'reason' => 'the .nvmrc or .node-version file']
                : ['major' => null, 'reason' => "the .nvmrc or .node-version file asks for Node {$pinned}"];
        }

        $range = $package['engines']['node'] ?? null;

        if (! is_string($range) || trim($range) === '') {
            return null;
        }

        $major = $this->forRange($range);

        return $major !== null
            ? ['major' => $major, 'reason' => 'engines.node in package.json']
            : ['major' => null, 'reason' => "engines.node in package.json asks for \"{$range}\""];
    }

    /** `26`, `v26.1.0`, `26.1`: the major. Aliases such as `lts/*` or `node` aren't pinned. */
    public function fromVersionFile(?string $contents): ?int
    {
        $line = trim(strtok((string) $contents, "\n") ?: '');

        return preg_match('/^v?(\d{1,3})(\.|$)/', $line, $m) === 1 ? (int) $m[1] : null;
    }

    /** The major that satisfies a semver range: the server's own when it does, else the newest (LTS majors first). */
    public function forRange(string $range): ?int
    {
        $sets = $this->parse($range);

        if ($sets === null) {
            return null;
        }

        $even = array_filter(range(self::LATEST, self::OLDEST), fn (int $m) => $m % 2 === 0);
        $odd = array_filter(range(self::LATEST, self::OLDEST), fn (int $m) => $m % 2 === 1);

        foreach ([self::SYSTEM, ...$even, ...$odd] as $major) {
            if ($this->majorSatisfies($major, $sets, $range)) {
                return $major;
            }
        }

        return null;
    }

    private function supported(int $major): bool
    {
        return $major >= self::OLDEST && $major <= self::LATEST;
    }

    /** @param list<list<array{string, string}>> $sets */
    private function majorSatisfies(int $major, array $sets, string $range): bool
    {
        $points = ["{$major}.0.0", "{$major}.999.999"];

        // A range like ">=20.11 <20.12" holds only between the versions it names.
        preg_match_all('/\b(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $range, $all, PREG_SET_ORDER);
        foreach ($all as $m) {
            if ((int) $m[1] === $major) {
                $points[] = sprintf('%d.%d.%d', $m[1], $m[2] ?? 0, $m[3] ?? 0);
            }
        }

        foreach ($sets as $comparators) {
            foreach ($points as $point) {
                if (array_all($comparators, fn (array $c) => version_compare($point, $c[1], $c[0]))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * npm's range syntax as OR-ed sets of [operator, x.y.z] comparators; null when it can't be read.
     *
     * @return list<list<array{string, string}>>|null
     */
    private function parse(string $range): ?array
    {
        $sets = [];

        foreach (explode('||', $range) as $part) {
            $part = trim((string) preg_replace('/(>=|<=|>|<|=|\^|~)\s+/', '$1', trim($part)));

            if (preg_match('/^(\S+)\s+-\s+(\S+)$/', $part, $hyphen) === 1) {
                $part = ">={$hyphen[1]} <={$hyphen[2]}";
            }

            $comparators = [];

            $tokens = $part === '' ? ['*'] : (preg_split('/\s+/', $part) ?: []);

            foreach ($tokens as $token) {
                $parsed = $this->comparator($token);

                if ($parsed === null) {
                    return null;
                }

                array_push($comparators, ...$parsed);
            }

            $sets[] = $comparators;
        }

        return $sets;
    }

    /** @return list<array{string, string}>|null */
    private function comparator(string $token): ?array
    {
        if (preg_match('/^(>=|<=|>|<|=|\^|~)?v?(\*|x|X|\d+)(?:\.(\*|x|X|\d+))?(?:\.(\*|x|X|\d+))?(?:[-+][0-9A-Za-z.-]+)?$/', $token, $m) !== 1) {
            return null;
        }

        $op = $m[1];
        $parts = array_values(array_filter([$m[2], $m[3] ?? '', $m[4] ?? ''], fn (string $p) => $p !== '' && ! in_array($p, ['*', 'x', 'X'], true)));
        $given = count($parts);
        $nums = array_map(intval(...), $parts);

        if ($given === 0) {
            return in_array($op, ['<', '>'], true) ? [['<', '0.0.0']] : [];
        }

        $padded = [$nums[0], $nums[1] ?? 0, $nums[2] ?? 0];
        $low = implode('.', $padded);
        // The first version past a partial one: 20 -> 21.0.0, 20.11 -> 20.12.0.
        $next = fn (int $at) => implode('.', array_map(fn (int $i) => $i < $at ? $padded[$i] : ($i === $at ? $padded[$i] + 1 : 0), [0, 1, 2]));

        return match ($op) {
            '^' => [['>=', $low], ['<', ($nums[0] + 1).'.0.0']],
            '~' => [['>=', $low], ['<', $given === 1 ? $next(0) : $next(1)]],
            '>=' => [['>=', $low]],
            '<' => [['<', $low]],
            '>' => $given === 3 ? [['>', $low]] : [['>=', $next($given - 1)]],
            '<=' => $given === 3 ? [['<=', $low]] : [['<', $next($given - 1)]],
            default => $given === 3 ? [['==', $low]] : [['>=', $low], ['<', $next($given - 1)]],
        };
    }
}
