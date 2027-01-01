<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Source;

use Acencyril\UpliftBundle\Semver\Version;

/** One flaw of PHP, as the PHP project publishes it. */
final class PhpFlaw
{
    /**
     * @param string                                                      $severity critical, high, medium, low or ""
     * @param string                                                      $vector   its CVSS vector, "" when none is given
     * @param list<array{part: string, affected: string, patched: string}> $parts    "ext-soap (PHP)", ">= 8.5.0, < 8.5.13", "8.5.13"
     */
    public function __construct(
        public readonly string $id,
        public readonly string $severity,
        public readonly string $vector,
        public readonly array $parts,
    ) {
    }

    /** Anybody can use it from the network: no account, no help from a visitor, no rare circumstance. */
    public function open(): bool
    {
        return 1 === preg_match('#^CVSS:[34]\.\d/(?=.*\bAV:N\b)(?=.*\bAC:L\b)(?=.*\bPR:N\b)(?=.*\bUI:N\b)(?!.*\bAT:P\b)#', $this->vector);
    }

    /**
     * Whether this PHP has it. Null: it has it, but its branch gets no fix any more.
     *
     * @param string       $server     fpm, frankenphp, apache, cgi: what serves the site
     * @param list<string> $extensions the loaded ones, in lower case
     */
    public function touches(Version $php, string $server, array $extensions): ?bool
    {
        $forgotten = false;
        foreach ($this->parts as $p) {
            if (!self::used($p['part'], $server, $extensions) || !self::in($php, $p['affected'])) {
                continue;
            }
            preg_match_all('/\d+\.\d+\.\d+/', $p['patched'], $m);
            $branches = array_map(static fn (string $v): string => Version::of($v)->branch(), $m[0]);
            // one row per branch, or one for all: the range says it has the flaw, the fixes say which branches are followed
            if ([] === $m[0] || \in_array($php->branch(), $branches, true)) {
                return true;
            }
            $forgotten = true;
        }

        return $forgotten ? null : false;
    }

    /** "ext-soap (PHP)" counts when soap is loaded, "sapi-fpm (PHP)" when FPM serves the site, the rest always. @param list<string> $extensions */
    private static function used(string $part, string $server, array $extensions): bool
    {
        if (preg_match('/^ext-([\w-]+)/i', $part, $m)) {
            $name = strtolower($m[1]);

            return \in_array($name, $extensions, true) || \in_array(str_replace('-', '_', $name), $extensions, true) || ('opcache' === $name && \in_array('zend opcache', $extensions, true));
        }
        if (preg_match('/^sapi-([\w-]+)/i', $part, $m)) {
            $known = ['fpm' => 'fpm', 'fpm-fcgi' => 'fpm', 'cgi' => 'cgi', 'cgi-fcgi' => 'cgi', 'apache' => 'apache', 'apache2handler' => 'apache', 'mod_php' => 'apache', 'cli' => 'cli', 'cli-server' => 'cli', 'phpdbg' => 'cli', 'litespeed' => 'litespeed', 'embed' => 'frankenphp'];
            $name = strtolower($m[1]);

            // a name nobody knows here counts: better a site at rest than a flaw let through in silence
            return !isset($known[$name]) || $known[$name] === $server;
        }

        return true;
    }

    /** ">= 8.3.0, < 8.3.37", or several of them in a row. What cannot be read counts as in. */
    private static function in(Version $php, string $range): bool
    {
        if (!preg_match_all('/(>=|<=|>|<|=)?\s*v?(\d+(?:\.\d+){0,2})(?:\.\*)?/', $range, $m, \PREG_SET_ORDER)) {
            return true;
        }
        $groups = [[]];
        foreach ($m as [, $op, $v]) {
            $last = array_key_last($groups);
            $has = array_map(static fn (string $o): string => '' === $o ? '' : $o[0], array_column($groups[$last], 0));
            // a new lower bound, or a second upper one, starts another range
            if ([] !== $has && ('' === $op || \in_array($op[0], ['>', '='], true) || \in_array('<', $has, true))) {
                $groups[++$last] = [];
            }
            $groups[$last][] = [$op, $v];
        }
        foreach ($groups as $group) {
            $in = true;
            foreach ($group as [$op, $v]) {
                $c = $php->compare(Version::of($v));
                $in = $in && match ($op) {
                    '>=' => $c >= 0,
                    '>' => $c > 0,
                    '<=' => $c <= 0,
                    '<' => $c < 0,
                    default => str_starts_with($php.'.', $v.'.'),
                };
            }
            if ($in) {
                return true;
            }
        }

        return false;
    }
}
