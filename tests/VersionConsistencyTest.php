<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Tests;

use Acencyril\UpliftBundle\Report\ReportWriter;
use PHPUnit\Framework\TestCase;

final class VersionConsistencyTest extends TestCase
{
    private const ROOT = __DIR__.'/..';

    public function testTheVersionIsTheSameEverywhere(): void
    {
        $version = ReportWriter::VERSION;

        self::assertSame($version, self::changelogVersion(), 'CHANGELOG.md newest version heading');
        self::assertSame(self::branchAlias($version), self::composerBranchAlias(), 'composer.json extra.branch-alias');
    }

    public function testAPreReleaseGoesWithItsBranchAlias(): void
    {
        self::assertSame('0.7.x-dev', self::branchAlias('0.7.0-beta1'));
        self::assertSame('0.7.x-dev', self::branchAlias('0.7.0'));
        self::assertSame('1.2.x-dev', self::branchAlias('1.2.3'));
    }

    private static function changelogVersion(): string
    {
        $changelog = (string) file_get_contents(self::ROOT.'/CHANGELOG.md');
        preg_match_all('/^## \[([^\]]+)\]/m', $changelog, $matches);
        foreach ($matches[1] as $heading) {
            if ('Unreleased' !== $heading) {
                return $heading;
            }
        }
        self::fail('CHANGELOG.md has no version heading');
    }

    private static function composerBranchAlias(): string
    {
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, 512, \JSON_THROW_ON_ERROR);

        return $composer['extra']['branch-alias']['dev-main'];
    }

    private static function branchAlias(string $version): string
    {
        $core = explode('-', $version, 2)[0];
        [$major, $minor] = explode('.', $core);

        return $major.'.'.$minor.'.x-dev';
    }
}
