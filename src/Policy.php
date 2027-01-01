<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle;

/**
 * What Uplift may do on its own, read from the environment:
 *
 *   UPLIFT_ENABLED       0 or 1; at 0, uplift:apply changes nothing (default 0)
 *   UPLIFT_PHP           off|patch|minor|major, for the PHP the project targets (default patch)
 *   UPLIFT_SYMFONY       off|patch|minor|major, for the symfony/* packages that follow the framework (default patch)
 *   UPLIFT_PACKAGES      off|patch|minor|major, for every other package (default patch)
 *   UPLIFT_SECURITY      off|patch|minor: how far a package with a published flaw (composer audit)
 *                        may move to the release that fixes it, whatever the levels above say,
 *                        packages you do not require yourself included. Never a major (default off)
 *   UPLIFT_PHP_MAX       a PHP branch never to go above, e.g. 8.1 (default: none)
 *   UPLIFT_OWN_VENDOR    vendors you publish yourself, comma-separated (default: none)
 *   UPLIFT_TEST_COMMAND  the command that says the upgrade works (default vendor/bin/phpunit)
 *   UPLIFT_ALLOW_UNTESTED  0 (default): without a single test, nothing is applied, the plan is
 *                        only reported; 1: the moves are applied and marked "untested"
 *   UPLIFT_ADOPT         off|propose|apply, for the new features of the installed versions (default propose)
 *   UPLIFT_ADOPT_SKIP    adoption ids never to propose, comma-separated (default: none)
 *   UPLIFT_ADOPT_OPT_IN  opt-in adoption ids to look for, comma-separated (default: none),
 *                        e.g. readonly-promotion (experimental, off by default)
 *   UPLIFT_HUMAN_VALIDATION  1: an upgrade whose tests passed waits for a person (a pull
 *                        request, Rehearsal's Validate); 0: the job that runs Uplift merges it
 *                        and deploys, and rolls back if the site breaks (default 1)
 *   UPLIFT_SHELTER       off|critical|high: the published flaws (composer audit, without the development
 *                        packages) that make the site read-only until they are fixed, when
 *                        uplift:shelter check runs (default off)
 *   UPLIFT_SHELTER_PHP   off|frankenphp|fpm|apache|cgi: what serves the site. Other than off, the flaws of PHP
 *                        itself count too, the ones of another server or of an extension that is not
 *                        loaded left out (default off)
 *   UPLIFT_SHELTER_URL   the public address of the site, for uplift:shelter prepare (default: none)
 *   UPLIFT_SHELTER_VIA   where uplift:shelter prepare reaches the site when that is not its public
 *                        address, e.g. http://app:80 from another container (default: none)
 *   UPLIFT_SKIP          releases never to move to, comma-separated package@version, e.g.
 *                        symfony@7.4.18,twig/twig@3.21.1 ("symfony" for the framework's packages):
 *                        a release that was shipped and rolled back. A newer one is tried again.
 *
 * A move above its level is proposed in the report, never applied.
 *
 * Own vendors: their packages move automatically up to a minor, whatever
 * UPLIFT_PACKAGES says (or further if UPLIFT_PACKAGES allows more). Below 1.0 a minor
 * is the breaking level (0.3 -> 0.4), so own 0.x packages follow their releases fully:
 * you write both sides and release them together. From 1.0 on, a major is a
 * deliberate break of a stable API, so it waits for someone to read its upgrade notes.
 */
final class Policy
{
    public const OWN_VENDOR_FLOOR = Level::Minor;
    public const ADOPT = ['off', 'propose', 'apply'];
    public const SHELTER = ['off', 'critical', 'high'];
    public const SHELTER_PHP = ['off', 'frankenphp', 'fpm', 'apache', 'cgi'];
    public const VARIABLES = ['UPLIFT_ENABLED', 'UPLIFT_PHP', 'UPLIFT_SYMFONY', 'UPLIFT_PACKAGES', 'UPLIFT_SECURITY', 'UPLIFT_PHP_MAX', 'UPLIFT_OWN_VENDOR', 'UPLIFT_TEST_COMMAND', 'UPLIFT_ALLOW_UNTESTED', 'UPLIFT_ADOPT', 'UPLIFT_ADOPT_SKIP', 'UPLIFT_ADOPT_OPT_IN', 'UPLIFT_SKIP', 'UPLIFT_HUMAN_VALIDATION', 'UPLIFT_SHELTER', 'UPLIFT_SHELTER_PHP', 'UPLIFT_SHELTER_URL', 'UPLIFT_SHELTER_VIA'];

    /**
     * @param list<string> $ownVendors
     * @param list<string> $adoptSkip
     * @param list<string> $adoptOptIn
     * @param list<string> $skip       "package@version", lower case, "symfony" for the framework
     */
    public function __construct(
        public readonly bool $enabled = false,
        public readonly Level $php = Level::Patch,
        public readonly Level $symfony = Level::Patch,
        public readonly Level $packages = Level::Patch,
        public readonly ?string $phpMax = null,
        public readonly array $ownVendors = [],
        public readonly string $testCommand = 'vendor/bin/phpunit',
        public readonly string $adopt = 'propose',
        public readonly array $adoptSkip = [],
        public readonly array $adoptOptIn = [],
        public readonly array $skip = [],
        public readonly bool $humanValidation = true,
        public readonly Level $security = Level::Off,
        public readonly bool $allowUntested = false,
        public readonly string $shelter = 'off',
        public readonly string $shelterUrl = '',
        public readonly string $shelterPhp = 'off',
        public readonly string $shelterVia = '',
    ) {
        if (!\in_array($shelterPhp, self::SHELTER_PHP, true)) {
            throw new \InvalidArgumentException(sprintf('UPLIFT_SHELTER_PHP must be off, frankenphp, fpm, apache or cgi, "%s" given.', $shelterPhp));
        }
        if (!\in_array($shelter, self::SHELTER, true)) {
            throw new \InvalidArgumentException(sprintf('UPLIFT_SHELTER must be off, critical or high, "%s" given.', $shelter));
        }
        if (Level::Major === $security) {
            throw new \InvalidArgumentException('UPLIFT_SECURITY must be off, patch or minor: a major is never taken on its own.');
        }
        if (!\in_array($adopt, self::ADOPT, true)) {
            throw new \InvalidArgumentException(sprintf('UPLIFT_ADOPT must be off, propose or apply, "%s" given.', $adopt));
        }
        if (null !== $phpMax && !preg_match('/^\d+\.\d+$/', $phpMax)) {
            throw new \InvalidArgumentException(sprintf('UPLIFT_PHP_MAX must be a PHP branch such as 8.1, "%s" given.', $phpMax));
        }
    }

    /** @param array<string, mixed> $env */
    public static function fromEnv(array $env): self
    {
        $get = static fn (string $k): ?string => isset($env[$k]) && \is_scalar($env[$k]) ? trim((string) $env[$k]) : null;
        $enabled = strtolower((string) $get('UPLIFT_ENABLED'));
        if (!\in_array($enabled, ['', '0', '1', 'true', 'false'], true)) {
            throw new \InvalidArgumentException(sprintf('UPLIFT_ENABLED must be 0 or 1, "%s" given.', $enabled));
        }
        $human = strtolower((string) $get('UPLIFT_HUMAN_VALIDATION'));
        if (!\in_array($human, ['', '0', '1', 'true', 'false'], true)) {
            throw new \InvalidArgumentException(sprintf('UPLIFT_HUMAN_VALIDATION must be 0 or 1, "%s" given.', $human));
        }
        $untested = strtolower((string) $get('UPLIFT_ALLOW_UNTESTED'));
        if (!\in_array($untested, ['', '0', '1', 'true', 'false'], true)) {
            throw new \InvalidArgumentException(sprintf('UPLIFT_ALLOW_UNTESTED must be 0 or 1, "%s" given.', $untested));
        }
        $own = strtolower((string) $get('UPLIFT_OWN_VENDOR'));
        $own = \in_array($own, ['', 'none', 'off'], true) ? [] : array_values(array_filter(array_map('trim', explode(',', $own))));
        $max = $get('UPLIFT_PHP_MAX');
        $test = $get('UPLIFT_TEST_COMMAND');
        $adopt = strtolower((string) $get('UPLIFT_ADOPT'));
        $adoptSkip = array_values(array_filter(array_map('trim', explode(',', strtolower((string) $get('UPLIFT_ADOPT_SKIP'))))));
        $optIn = array_values(array_filter(array_map('trim', explode(',', strtolower((string) $get('UPLIFT_ADOPT_OPT_IN'))))));
        $skip = [];
        foreach (array_filter(array_map('trim', explode(',', strtolower((string) $get('UPLIFT_SKIP'))))) as $item) {
            if (!preg_match('#^([a-z0-9_.-]+(?:/[a-z0-9_.*-]+)?)@v?(\d+(?:\.\d+){0,3})$#', $item, $m)) {
                throw new \InvalidArgumentException(sprintf('UPLIFT_SKIP takes package@version items, "%s" given.', $item));
            }
            $skip[] = ('symfony/*' === $m[1] ? 'symfony' : $m[1]).'@'.$m[2];
        }

        return new self(
            \in_array($enabled, ['1', 'true'], true),
            Level::fromSetting('UPLIFT_PHP', $get('UPLIFT_PHP'), Level::Patch),
            Level::fromSetting('UPLIFT_SYMFONY', $get('UPLIFT_SYMFONY'), Level::Patch),
            Level::fromSetting('UPLIFT_PACKAGES', $get('UPLIFT_PACKAGES'), Level::Patch),
            '' === (string) $max ? null : $max,
            $own,
            null === $test ? 'vendor/bin/phpunit' : $test,
            '' === $adopt ? 'propose' : $adopt,
            $adoptSkip,
            $optIn,
            array_values(array_unique($skip)),
            !\in_array($human, ['0', 'false'], true),
            Level::fromSetting('UPLIFT_SECURITY', $get('UPLIFT_SECURITY'), Level::Off),
            \in_array($untested, ['1', 'true'], true),
            strtolower((string) $get('UPLIFT_SHELTER')) ?: 'off',
            (string) $get('UPLIFT_SHELTER_URL'),
            strtolower((string) $get('UPLIFT_SHELTER_PHP')) ?: 'off',
            (string) $get('UPLIFT_SHELTER_VIA'),
        );
    }

    /** The environment the process runs in: real variables first, then what Dotenv loaded. */
    public static function fromRuntime(): self
    {
        $env = [];
        foreach (self::VARIABLES as $k) {
            $v = $_SERVER[$k] ?? $_ENV[$k] ?? getenv($k);
            if (false !== $v && null !== $v) {
                $env[$k] = $v;
            }
        }

        return self::fromEnv($env);
    }

    public function isOwn(string $package): bool
    {
        return \in_array(strtolower(strtok($package, '/')), $this->ownVendors, true);
    }

    public function levelFor(string $category): Level
    {
        return match ($category) {
            'php' => $this->php,
            'symfony' => $this->symfony,
            'own' => Level::max($this->packages, self::OWN_VENDOR_FLOOR),
            default => $this->packages,
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'php' => $this->php->value,
            'symfony' => $this->symfony->value,
            'packages' => $this->packages->value,
            'security' => $this->security->value,
            'own_vendor' => $this->ownVendors,
            'own_vendor_level' => $this->levelFor('own')->value,
            'php_max' => $this->phpMax,
            'test_command' => $this->testCommand,
            'allow_untested' => $this->allowUntested,
            'adopt' => $this->adopt,
            'adopt_skip' => $this->adoptSkip,
            'adopt_opt_in' => $this->adoptOptIn,
            'skip' => $this->skip,
            'human_validation' => $this->humanValidation,
        ];
    }

    /** Was this release shipped once and rolled back (UPLIFT_SKIP)? $package "symfony" for the framework. */
    public function skips(string $package, string $version): bool
    {
        return \in_array(strtolower($package).'@'.ltrim($version, 'v'), $this->skip, true);
    }
}
