<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Source;

use Acencyril\UpliftBundle\Semver\Constraint;
use Acencyril\UpliftBundle\Semver\Version;

/**
 * What `composer audit --locked --format=json` said: the published flaws of every locked
 * package, the ones the project does not require itself included.
 */
final class AuditReport
{
    /** @param array<string, list<array{id: string, title: string, severity: string, affected: string}>> $packages */
    private function __construct(private readonly array $packages)
    {
    }

    /**
     * Null when the output is not an audit (no network, a composer error): the caller must
     * then say that nothing was checked, never that nothing was found. The exit code does not
     * tell: composer audit fails both when it finds a flaw and when it cannot run.
     */
    public static function fromOutput(string $output): ?self
    {
        // composer may print warnings around the JSON
        $start = strpos($output, '{');
        $end = strrpos($output, '}');
        $data = false === $start || false === $end ? null : json_decode(substr($output, $start, $end - $start + 1), true);
        if (!\is_array($data) || !\is_array($data['advisories'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($data['advisories'] as $name => $items) {
            foreach (\is_array($items) ? $items : [] as $a) {
                if (!\is_array($a)) {
                    continue;
                }
                $out[strtolower((string) $name)][] = [
                    'id' => (string) ($a['cve'] ?? $a['advisoryId'] ?? '?'),
                    'title' => (string) ($a['title'] ?? ''),
                    'severity' => strtolower((string) ($a['severity'] ?? '')),
                    'affected' => (string) ($a['affectedVersions'] ?? ''),
                ];
            }
        }
        ksort($out);

        return new self($out);
    }

    /** @return list<string> */
    public function packages(): array
    {
        return array_keys($this->packages);
    }

    public function count(): int
    {
        return array_sum(array_map('count', $this->packages));
    }

    /** @return list<string> the CVE (or Packagist's id) of each flaw of a package */
    public function ids(string $package): array
    {
        return array_values(array_unique(array_column($this->packages[strtolower($package)] ?? [], 'id')));
    }

    /** The worst severity published for a package, "" when none is given. */
    public function severity(string $package): string
    {
        $all = array_column($this->packages[strtolower($package)] ?? [], 'severity');
        foreach (['critical', 'high', 'medium', 'low'] as $s) {
            if (\in_array($s, $all, true)) {
                return $s;
            }
        }

        return '';
    }

    /**
     * The flaws published with one of these severities, as "package|id". One published without a severity is not
     * in: nobody said how serious it is.
     *
     * @param list<string> $severities
     *
     * @return list<string>
     */
    public function having(array $severities): array
    {
        $out = [];
        foreach ($this->packages as $package => $flaws) {
            foreach ($flaws as $f) {
                if (\in_array($f['severity'], $severities, true)) {
                    $out[] = $package.'|'.$f['id'];
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** Whether a version is out of reach of every flaw listed. A range that cannot be read counts as reached. */
    public function safe(string $package, Version $version): bool
    {
        foreach ($this->packages[strtolower($package)] ?? [] as $a) {
            $range = Constraint::parse($a['affected']);
            if (null === $range || $range->accepts($version)) {
                return false;
            }
        }

        return true;
    }
}
