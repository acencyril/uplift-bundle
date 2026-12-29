<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Tests;

use Acencyril\UpliftBundle\Apply\Applier;
use Acencyril\UpliftBundle\Apply\ApplyResult;
use Acencyril\UpliftBundle\Composer\ComposerProject;
use Acencyril\UpliftBundle\Plan\Move;
use Acencyril\UpliftBundle\Plan\Plan;
use Acencyril\UpliftBundle\Plan\Planner;
use Acencyril\UpliftBundle\Policy;
use Acencyril\UpliftBundle\Report\ReportWriter;
use Acencyril\UpliftBundle\Runner\RunResult;
use Acencyril\UpliftBundle\Semver\Version;
use Acencyril\UpliftBundle\Source\AuditReport;
use Acencyril\UpliftBundle\Tests\Fixtures\FakeRunner;
use Acencyril\UpliftBundle\Tests\Fixtures\FixedPhpSource;
use Acencyril\UpliftBundle\Tests\Fixtures\FixedReleaseSource;
use PHPUnit\Framework\TestCase;

/** UPLIFT_SECURITY: the published flaws (composer audit), whatever the other levels say. */
final class SecurityTest extends TestCase
{
    private const CLEAN = '{"advisories": [], "abandoned": {}}';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/uplift-sec-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $json = json_decode((string) file_get_contents(__DIR__.'/Fixtures/site/composer.json'), true);
        $lock = json_decode((string) file_get_contents(__DIR__.'/Fixtures/site/composer.lock'), true);
        $lock['packages'][] = ['name' => 'egulias/email-validator', 'version' => '4.0.5']; // brought by another package
        $lock['packages'][] = ['name' => 'acme/zero', 'version' => '0.3.1'];
        file_put_contents($this->dir.'/composer.json', json_encode($json, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
        file_put_contents($this->dir.'/composer.lock', json_encode($lock, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    /** @param array<string, string> $flaws package => affected versions */
    private static function audit(array $flaws): string
    {
        $out = [];
        foreach ($flaws as $package => $affected) {
            $out[$package] = [['advisoryId' => 'PKSA-1', 'cve' => 'CVE-'.strtoupper(basename($package)), 'title' => 'x', 'severity' => 'high', 'affectedVersions' => $affected]];
        }

        return (string) json_encode(['advisories' => $out, 'abandoned' => []]);
    }

    private static function releases(): FixedReleaseSource
    {
        return new FixedReleaseSource([
            'symfony/framework-bundle' => ['7.4.1' => '>=8.2', '7.4.8' => '>=8.2'],
            'symfony/yaml' => ['7.4.1' => '>=8.2', '7.4.7' => '>=8.2', '7.4.8' => '>=8.2', '8.0.5' => '>=8.4'],
            'twig/twig' => ['3.21.0' => '>=8.1', '3.21.1' => '>=8.1', '3.22.0' => '>=8.1', '3.22.4' => '>=8.1', '3.23.0' => '>=8.1', '4.0.0' => '>=8.2'],
            'egulias/email-validator' => ['4.0.5' => '>=8.1', '4.0.7' => '>=8.1'],
            'acme/zero' => ['0.3.1' => null, '0.4.0' => null],
        ]);
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $flaws
     */
    private function plan(array $env, array $flaws): Plan
    {
        $policy = Policy::fromEnv($env + ['UPLIFT_ENABLED' => '1', 'UPLIFT_PHP' => 'off', 'UPLIFT_SYMFONY' => 'off', 'UPLIFT_PACKAGES' => 'off', 'UPLIFT_SECURITY' => 'minor']);

        return (new Planner(self::releases(), new FixedPhpSource()))->plan(new ComposerProject($this->dir), $policy, null, '8.3.12', AuditReport::fromOutput(self::audit($flaws)));
    }

    /** @return array<string, string> package => "to decision" */
    private static function moves(Plan $plan): array
    {
        $out = [];
        foreach ($plan->moves as $m) {
            if ([] !== $m->fixes) {
                $out[$m->package] = $m->to.' '.$m->decision;
            }
        }

        return $out;
    }

    public function testAnAuditIsReadAroundComposersWarningsAndSilenceIsNotClean(): void
    {
        $report = AuditReport::fromOutput("Warning: slow\n".self::audit(['twig/twig' => '>=3.0.0,<3.22.0|>=2.0.0,<3.0.0'])."\nFound 1 advisory");
        self::assertNotNull($report);
        self::assertSame(['twig/twig'], $report->packages());
        self::assertSame(['CVE-TWIG'], $report->ids('twig/twig'));
        self::assertFalse($report->safe('twig/twig', Version::of('3.21.1')));
        self::assertTrue($report->safe('twig/twig', Version::of('3.22.0')));
        self::assertNull(AuditReport::fromOutput('curl error 6: could not resolve host'), 'no answer is not a clean bill');
        self::assertSame(0, AuditReport::fromOutput(self::CLEAN)?->count());
        self::assertFalse(AuditReport::fromOutput(self::audit(['a/b' => 'something new']))?->safe('a/b', Version::of('9.0.0')), 'a range nobody can read reaches every version');
    }

    public function testAFixInAMinorIsTakenWhateverThePackagesLevelAndNoFurther(): void
    {
        $plan = $this->plan([], ['twig/twig' => '<3.22.0']);
        self::assertSame(['twig/twig' => '3.22.4 apply'], self::moves($plan), 'the latest release of the nearest line that fixes, not 3.23');
        self::assertSame(['CVE-TWIG'], $plan->toApply()[0]->fixes);
        self::assertStringContainsString('fixes CVE-TWIG (high)', $plan->toApply()[0]->reason);
    }

    public function testAPackageTheProjectDoesNotRequireIsFixedToo(): void
    {
        $move = $this->plan([], ['egulias/email-validator' => '<4.0.7'])->toApply()[0];
        self::assertSame(['egulias/email-validator', '4.0.7', null], [$move->package, (string) $move->to, $move->constraintTo], 'composer.json is left alone');
    }

    public function testTheFrameworksComponentsStayOnTheirLine(): void
    {
        self::assertSame(['symfony/yaml' => '7.4.8 apply'], self::moves($this->plan([], ['symfony/yaml' => '<7.4.7'])));
        $plan = $this->plan([], ['symfony/yaml' => '<8.0.0']);
        self::assertSame([], self::moves($plan));
        self::assertStringContainsString('symfony/yaml 7.4.1 has a published flaw (CVE-YAML): only 8.0.5 fixes it', implode("\n", $plan->notes));
    }

    public function testNeverAMajorNorABreakingMinorBelowOne(): void
    {
        $plan = $this->plan([], ['twig/twig' => '<4.0.0', 'acme/zero' => '<0.4.0']);
        self::assertSame([], $plan->toApply());
        self::assertStringContainsString('only 4.0.0 fixes it', implode("\n", $plan->notes));
        self::assertStringContainsString('only 0.4.0 fixes it', implode("\n", $plan->notes));
        $this->expectException(\InvalidArgumentException::class);
        Policy::fromEnv(['UPLIFT_SECURITY' => 'major']);
    }

    public function testOffAndPatchPropose(): void
    {
        self::assertSame(['twig/twig' => '3.22.4 propose'], self::moves($this->plan(['UPLIFT_SECURITY' => ''], ['twig/twig' => '<3.22.0'])), 'off by default: said, not done');
        self::assertSame(['egulias/email-validator' => '4.0.7 apply', 'twig/twig' => '3.22.4 propose'],
            self::moves($this->plan(['UPLIFT_SECURITY' => 'patch'], ['twig/twig' => '<3.22.0', 'egulias/email-validator' => '<4.0.7'])));
    }

    public function testAnAllowedMoveThatAlreadyFixesIsKeptAndOneThatDoesNotIsReplaced(): void
    {
        $flaws = ['symfony/yaml' => '<7.4.8', 'twig/twig' => '<3.22.0'];
        $plan = $this->plan(['UPLIFT_SYMFONY' => 'patch', 'UPLIFT_PACKAGES' => 'patch'], $flaws);
        self::assertSame(['symfony/*' => '7.4.8 apply', 'twig/twig' => '3.22.4 apply'], self::moves($plan), 'symfony/yaml goes with the framework; twig 3.21.1 is still flawed');
        self::assertCount(1, array_filter($plan->toApply(), static fn (Move $m) => 'twig/twig' === $m->package), 'one move per package');
    }

    public function testARolledBackReleaseIsNotTakenAgain(): void
    {
        self::assertSame(['egulias/email-validator' => '4.0.7 apply'], self::moves($this->plan([], ['egulias/email-validator' => '<4.0.6'])));
        $plan = $this->plan(['UPLIFT_SKIP' => 'egulias/email-validator@4.0.7'], ['egulias/email-validator' => '<4.0.6']);
        self::assertSame([], $plan->toApply());
        self::assertStringContainsString('no release fixes it yet', implode("\n", $plan->notes));
    }

    /** @param array<string, string> $env */
    private function apply(array $env, FakeRunner $runner): ApplyResult
    {
        $plan = $this->plan($env, ['twig/twig' => '<3.22.0', 'egulias/email-validator' => '<4.0.7']);

        return (new Applier($runner))->apply(new ComposerProject($this->dir), $plan);
    }

    public function testOnlyTheFlawedPackagesAreUpdatedThenAuditedAgain(): void
    {
        $runner = new FakeRunner(['composer audit' => new RunResult(0, self::CLEAN)]);
        $result = $this->apply([], $runner);
        self::assertSame('passed', $result->status);
        self::assertSame([
            'composer update egulias/email-validator twig/twig --with egulias/email-validator:4.0.7 --with twig/twig:3.22.4 --with-dependencies --no-interaction --no-progress',
            'vendor/bin/phpunit',
            'composer audit --locked --format=json --no-interaction',
        ], $runner->commands);
        self::assertSame([], $result->flawsLeft);
        self::assertContains('composer audit after the move: no published flaw left.', $result->notes);
    }

    public function testWhenTheTestsRefuseTheWholeTheFixesAreTriedAlone(): void
    {
        $runner = new FakeRunner(['vendor/bin/phpunit' => [1, 0], 'composer audit' => new RunResult(1, self::audit(['a/b' => '*']))]);
        $result = $this->apply(['UPLIFT_SYMFONY' => 'patch'], $runner);
        self::assertSame('passed', $result->status);
        self::assertSame(['egulias/email-validator', 'twig/twig'], array_map(static fn (Move $m) => $m->package, $result->applied));
        self::assertSame(['symfony/*'], array_map(static fn (Move $m) => $m->package, $result->dropped));
        self::assertSame('failed', $result->steps['tests_all_moves']['status']);
        $updates = json_decode((string) file_get_contents($this->dir.'/composer.lock'), true)['_updated'];
        self::assertCount(1, $updates, 'composer.lock was put back before the second try');
        self::assertStringNotContainsString('symfony', $updates[0]);
        self::assertSame(['a/b'], $result->flawsLeft);
    }

    public function testWhenComposerRefusesTheWholeTheFixesAreTriedAlone(): void
    {
        $runner = new FakeRunner(['composer update symfony' => 1]);
        $result = $this->apply(['UPLIFT_SYMFONY' => 'patch'], $runner);
        self::assertSame('passed', $result->status);
        self::assertSame(['symfony/*'], array_map(static fn (Move $m) => $m->package, $result->dropped));
        self::assertNull($result->flawsLeft, 'the second audit gave no answer');
        self::assertStringContainsString('was NOT checked', implode("\n", $result->notes));
    }

    public function testASiblingComposerKeepsLockedIsNamedAndTheUpdateAskedAgain(): void
    {
        $refusal = "Your requirements could not be resolved to an installable set of packages.\n\n  Problem 1\n    - egulias/lexer-extra is locked to version v7.14.0 and an update of this package was not requested.\n";
        $runner = new FakeRunner(['composer update' => [new RunResult(2, $refusal), 0], 'composer audit' => new RunResult(0, self::CLEAN)]);
        $result = $this->apply([], $runner);
        self::assertSame('passed', $result->status);
        self::assertCount(2, $result->applied, 'both fixes are kept');
        self::assertStringStartsWith('composer update egulias/lexer-extra egulias/email-validator twig/twig --with ', $runner->commands[1]);
        self::assertContains('Moved along because composer needed it: egulias/lexer-extra.', $result->notes);
    }

    public function testComposerRefusingAgainAndAgainStops(): void
    {
        $refusal = new RunResult(2, "    - a/b is locked to version 1.0 and an update of this package was not requested.\n");
        $runner = new FakeRunner(['composer update' => $refusal]);
        $lock = file_get_contents($this->dir.'/composer.lock');
        $result = $this->apply([], $runner);
        self::assertSame('composer_failed', $result->status);
        self::assertSame($lock, file_get_contents($this->dir.'/composer.lock'));
        self::assertLessThan(10, \count($runner->commands));
    }

    public function testOnePackageComposerRefusesDoesNotHoldBackTheOtherFixes(): void
    {
        $runner = new FakeRunner(['twig/twig' => 1, 'composer audit' => new RunResult(1, self::audit(['twig/twig' => '*']))]);
        $result = $this->apply([], $runner);
        self::assertSame('passed', $result->status);
        self::assertSame(['egulias/email-validator'], array_map(static fn (Move $m) => $m->package, $result->applied));
        self::assertSame(['twig/twig'], array_map(static fn (Move $m) => $m->package, $result->dropped));
        self::assertContains('Composer refused these fixes, to look at by hand: twig/twig.', $result->notes);
        self::assertSame(['twig/twig'], $result->flawsLeft);
    }

    public function testAFixWhoseTestsFailIsNotCalledPassed(): void
    {
        $result = $this->apply([], new FakeRunner(['vendor/bin/phpunit' => 1]));
        self::assertSame('tests_failed', $result->status);
        self::assertCount(2, $result->applied);
    }

    public function testTheReportNamesTheFixes(): void
    {
        $plan = $this->plan([], ['twig/twig' => '<3.22.0']);
        $md = ReportWriter::markdown($plan, null, new \DateTimeImmutable('2026-12-29'));
        self::assertStringContainsString('security minor', $md);
        self::assertStringContainsString('fixes CVE-TWIG (high)', $md);
        $moves = array_column(ReportWriter::data($plan, null, new \DateTimeImmutable())['moves'], 'fixes', 'to');
        self::assertSame(['CVE-TWIG'], $moves['3.22.4']);
    }
}
