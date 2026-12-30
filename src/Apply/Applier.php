<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Apply;

use Acencyril\UpliftBundle\Composer\ComposerProject;
use Acencyril\UpliftBundle\Composer\ConstraintRewriter;
use Acencyril\UpliftBundle\Composer\JsonEditor;
use Acencyril\UpliftBundle\Level;
use Acencyril\UpliftBundle\Plan\Move;
use Acencyril\UpliftBundle\Plan\Plan;
use Acencyril\UpliftBundle\Runner\Runner;
use Acencyril\UpliftBundle\Runner\RunResult;
use Acencyril\UpliftBundle\Semver\Version;
use Acencyril\UpliftBundle\Source\AuditReport;

/**
 * Does the moves the policy allows, in the working tree: rewrites composer.json where a
 * move goes past a constraint, runs composer update for the moved packages only, then
 * Rector when the project has it, then the test command.
 *
 * It never pushes and never deploys. With a branch it switches to it first; with
 * --commit it commits there. What happens next (a sandbox, a review, CI) is the
 * project's.
 *
 * If composer cannot resolve every move together, composer.json and composer.lock are
 * put back, and the moves that need no constraint change are tried alone. A security fix
 * is never held back by another move: when composer or the tests refuse the whole, the
 * moves that fix a published flaw are tried by themselves, then one by one when composer
 * still refuses them.
 */
final class Applier
{
    public function __construct(private readonly Runner $runner, private readonly string $composer = 'composer')
    {
    }

    /** @param array{branch?: ?string, commit?: bool, rector?: bool} $options */
    public function apply(ComposerProject $project, Plan $plan, array $options = []): ApplyResult
    {
        $dir = $project->dir;
        if (!$plan->policy->enabled) {
            return new ApplyResult('disabled');
        }
        $moves = $plan->toApply();
        if ([] === $moves) {
            return new ApplyResult('nothing_to_do');
        }
        $result = new ApplyResult();
        if (!$plan->policy->allowUntested && null !== $why = TestSuite::missing($plan->policy->testCommand, $this->runner, $dir)) {
            $result->status = 'no_tests';
            $result->dropped = $moves;
            $result->notes[] = sprintf('%s: nothing would say whether these %d move(s) work, so nothing was changed. Do them by hand, write tests first, or set UPLIFT_ALLOW_UNTESTED=1.', ucfirst($why), \count($moves));

            if (0 < $flaws = \count(array_filter($moves, static fn (Move $m) => [] !== $m->fixes))) {
                $result->notes[] = sprintf('%d of them fix a published flaw: start with these.', $flaws);
            }

            return $result;
        }

        $branch = $options['branch'] ?? null;
        $commit = (bool) ($options['commit'] ?? false);
        if (null !== $branch && (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$#', $branch) || str_contains($branch, '..') || str_ends_with($branch, '.lock'))) {
            $result->status = 'refused';
            $result->notes[] = sprintf('"%s" is not a valid branch name.', $branch);

            return $result;
        }
        if ($commit) {
            $status = $this->runner->run(['git', 'status', '--porcelain'], $dir, 60);
            if (!$status->ok() || '' !== trim($status->output)) {
                $result->status = 'refused';
                $result->notes[] = $status->ok() ? 'The working tree has uncommitted changes: --commit needs a clean tree.' : 'Not a git repository: --commit needs one.';

                return $result;
            }
        }
        if (null !== $branch) {
            $switch = $this->runner->run(['git', 'switch', '-c', $branch], $dir, 60);
            $result->step('branch', $switch->ok() ? 'done' : 'failed', 'git switch -c '.$branch, $switch->exitCode, $switch->tail(20));
            if (!$switch->ok()) {
                $result->status = 'refused';
                $result->notes[] = sprintf('Could not create the branch %s (it may exist already).', $branch);

                return $result;
            }
            $result->branch = $branch;
        }

        $jsonFile = $dir.'/composer.json';
        $lockFile = $dir.'/composer.lock';
        $json = $project->text();
        $lock = is_file($lockFile) ? (string) file_get_contents($lockFile) : null;

        $fixing = array_values(array_filter($moves, static fn (Move $m) => [] !== $m->fixes));
        $ok = $this->attempt($project, $moves, $result);
        if (!$ok) {
            $this->restore($jsonFile, $json, $lockFile, $lock);
            $simple = array_values(array_filter($moves, static fn (Move $m) => !$m->rewrites() && ('php' !== $m->category || Level::Patch === $m->level)));
            if (\count($simple) < \count($moves) && [] !== $simple) {
                $result->notes[] = 'Composer could not resolve every move together: trying the moves that keep the constraints.';
                $result->rewrites = [];
                $ok = $this->attempt($project, $simple, $result);
                if ($ok) {
                    $result->dropped = array_values(array_filter($moves, static fn (Move $m) => !\in_array($m, $simple, true)));
                    $moves = $simple;
                } else {
                    $this->restore($jsonFile, $json, $lockFile, $lock);
                }
            }
        }
        if (!$ok && [] !== $fixing && \count($fixing) < \count($moves)) {
            $result->notes[] = 'Trying the security fixes alone.';
            $result->rewrites = [];
            $ok = $this->attempt($project, $fixing, $result);
            if ($ok) {
                $result->dropped = self::without($moves, $fixing);
                $moves = $fixing;
            } else {
                $this->restore($jsonFile, $json, $lockFile, $lock);
            }
        }
        if (!$ok && \count($fixing) > 1) {
            // One package composer cannot move must not hold back the fixes of all the others.
            $result->notes[] = 'Trying the security fixes one by one.';
            $kept = [];
            foreach ($fixing as $m) {
                $this->restore($jsonFile, $json, $lockFile, $lock);
                $result->rewrites = [];
                if ($this->attempt($project, [...$kept, $m], $result)) {
                    $kept[] = $m;
                }
            }
            if ([] !== $kept) {
                if (\in_array($m, $kept, true)) {
                    $ok = true;
                } else {
                    $this->restore($jsonFile, $json, $lockFile, $lock);
                    $result->rewrites = [];
                    $ok = $this->attempt($project, $kept, $result);
                }
            }
            if ($ok) {
                $result->dropped = self::without($moves, $kept);
                $moves = $kept;
                $refused = array_map(static fn (Move $m) => $m->package, self::without($fixing, $kept));
                if ([] !== $refused) {
                    $result->notes[] = sprintf('Composer refused these fixes, to look at by hand: %s.', implode(', ', $refused));
                }
            } else {
                $this->restore($jsonFile, $json, $lockFile, $lock);
            }
        }
        if (!$ok) {
            $result->status = 'composer_failed';
            $result->rewrites = [];
            $result->notes[] = 'composer.json and composer.lock are back as they were.';

            return $result;
        }
        $result->applied = $moves;
        if (null !== $lock) {
            $result->lockChanges = self::lockDiff($lock, is_file($lockFile) ? (string) file_get_contents($lockFile) : '');
        }

        if (($options['rector'] ?? true) && is_file($dir.'/vendor/bin/rector') && is_file($dir.'/rector.php')) {
            $rector = $this->runner->run(['vendor/bin/rector', 'process', '--no-progress-bar', '--no-ansi'], $dir, 1800);
            $result->step('rector', $rector->ok() ? 'done' : 'failed', 'vendor/bin/rector process', $rector->exitCode, $rector->tail());
            if ($rector->ok()) {
                $result->rector = self::rectorChanges($rector->output);
            }
            if (!$rector->ok()) {
                $result->notes[] = 'Rector failed (see its output in the report): the code was not rewritten for the new versions. Check rector.php.';
            }
        } else {
            $result->step('rector', 'skipped');
        }

        $test = $plan->policy->testCommand;
        if ('' === $test) {
            $result->status = 'untested';
            $result->step('tests', 'not_run');
            $result->notes[] = 'No UPLIFT_TEST_COMMAND: nothing says this upgrade works.';
        } else {
            $run = $this->runner->run($test, $dir, 3600);
            $result->step('tests', $run->ok() ? 'passed' : 'failed', $test, $run->exitCode, $run->tail());
            $result->status = self::verdict($run, $result);
            $kept = array_values(array_filter($moves, static fn (Move $m) => [] !== $m->fixes));
            if (!$run->ok() && [] !== $kept && \count($kept) < \count($moves)) {
                if ([] !== $result->rector['files']) {
                    $result->notes[] = 'The security fixes were not tried alone: Rector had already rewritten files for the other moves.';
                } else {
                    $moves = $this->securityAlone($project, $moves, $kept, $result, $test, [$jsonFile, $json, $lockFile, $lock]);
                }
            }
        }
        if (\in_array($result->status, ['passed', 'untested'], true) && [] !== array_filter($moves, static fn (Move $m) => [] !== $m->fixes)) {
            $left = AuditReport::fromOutput($this->runner->run([$this->composer, 'audit', '--locked', '--format=json', '--no-interaction'], $dir, 300)->output);
            $result->flawsLeft = $left?->packages();
            $result->notes[] = match (true) {
                null === $left => 'composer audit gave no answer after the move: what is left was NOT checked.',
                [] === $left->packages() => 'composer audit after the move: no published flaw left.',
                default => sprintf('composer audit after the move: %d published flaw(s) left in %s.', $left->count(), implode(', ', $left->packages())),
            };
        }
        if (null !== $plan->phpAfter && Version::parse(preg_replace('/[-+].*$/', '', \PHP_VERSION) ?? '')?->branch() !== $plan->phpAfter->branch()) {
            $result->notes[] = sprintf('The project targets PHP %s and these steps ran on PHP %s: run the tests on the target PHP too (and update the runtime image).', $plan->phpAfter->branch(), \PHP_VERSION);
        }

        if ($commit) {
            $add = $this->runner->run(['git', 'add', '-A'], $dir, 60);
            $message = 'Uplift: '.implode(', ', array_map(static fn (Move $m) => $m->package.' '.$m->to->format(), $moves))."\n\nTests: ".$result->status;
            $done = $add->ok() ? $this->runner->run(['git', 'commit', '-q', '-m', $message], $dir, 60) : $add;
            $result->step('commit', $done->ok() ? 'done' : 'failed', 'git commit', $done->exitCode, $done->tail(20));
            if ($done->ok()) {
                $head = $this->runner->run(['git', 'rev-parse', '--short', 'HEAD'], $dir, 60);
                $result->commit = $head->ok() ? trim($head->output) : null;
            }
        }

        return $result;
    }

    /**
     * The tests refused everything together: the other moves are put back and the security
     * fixes get their own run of the tests.
     *
     * @param list<Move>                               $moves
     * @param list<Move>                               $kept
     * @param array{string, string, string, ?string}   $before composer.json and composer.lock: file, text, file, text
     *
     * @return list<Move> what is in place now
     */
    private function securityAlone(ComposerProject $project, array $moves, array $kept, ApplyResult $result, string $test, array $before): array
    {
        $failed = $result->steps['tests'];
        $this->restore(...$before);
        $result->rewrites = [];
        $result->dropped = array_values([...$result->dropped, ...self::without($moves, $kept)]);
        $result->applied = $kept;
        if (!$this->attempt($project, $kept, $result)) {
            $this->restore(...$before);
            $result->status = 'composer_failed';
            $result->applied = $result->rewrites = [];
            $result->notes[] = 'The tests failed with every move, and composer could not take the security fixes alone. composer.json and composer.lock are back as they were.';

            return [];
        }
        if (null !== $before[3]) {
            $result->lockChanges = self::lockDiff($before[3], is_file($before[2]) ? (string) file_get_contents($before[2]) : '');
        }
        $run = $this->runner->run($test, $project->dir, 3600);
        $result->steps['tests_all_moves'] = $failed;
        unset($result->steps['tests']);
        $result->step('tests', $run->ok() ? 'passed' : 'failed', $test, $run->exitCode, $run->tail());
        $result->status = self::verdict($run, $result);
        $result->notes[] = $run->ok()
            ? 'The tests failed with every move together and pass with the security fixes alone: only those are kept.'
            : 'The tests fail with the security fixes alone too.';

        return $kept;
    }

    /** Exit code 0 with no test executed is not a success. */
    private static function verdict(RunResult $run, ApplyResult $result): string
    {
        if (!$run->ok()) {
            return 'tests_failed';
        }
        if (TestSuite::ranNothing($run->output)) {
            $result->steps['tests']['status'] = 'not_run';
            $result->notes[] = 'The test command executed no test: nothing says this upgrade works.';

            return 'untested';
        }

        return 'passed';
    }

    /**
     * @param list<Move> $moves
     * @param list<Move> $kept
     *
     * @return list<Move>
     */
    private static function without(array $moves, array $kept): array
    {
        return array_values(array_filter($moves, static fn (Move $m) => !\in_array($m, $kept, true)));
    }

    /**
     * The packages whose locked version changed between two composer.lock texts.
     *
     * @return array<string, array{from: ?string, to: ?string}>
     */
    public static function lockDiff(string $before, string $after): array
    {
        $versions = static function (string $text): array {
            $lock = json_decode($text, true);
            $out = [];
            foreach (['packages', 'packages-dev'] as $section) {
                foreach (\is_array($lock[$section] ?? null) ? $lock[$section] : [] as $p) {
                    if (isset($p['name'], $p['version']) && \is_string($p['name'])) {
                        $out[$p['name']] = ltrim((string) $p['version'], 'v');
                    }
                }
            }

            return $out;
        };
        $old = $versions($before);
        $new = $versions($after);
        $diff = [];
        foreach ($old + $new as $name => $_) {
            if (($old[$name] ?? null) !== ($new[$name] ?? null)) {
                $diff[$name] = ['from' => $old[$name] ?? null, 'to' => $new[$name] ?? null];
            }
        }
        ksort($diff);

        return $diff;
    }

    /**
     * What "rector process" rewrote, read from its console output: the files ("1) src/X.php:15")
     * and the rules ("Applied rules:" then " * RenameAttributeRector").
     *
     * @return array{rules: list<string>, files: list<string>}
     */
    public static function rectorChanges(string $output): array
    {
        preg_match_all('/^\d+\) (\S+?)(?::\d+)?\s*$/m', $output, $files);
        preg_match_all('/^Applied rules:\s*\R((?:\s*\* \S+\s*\R?)+)/m', $output, $blocks);
        $rules = [];
        foreach ($blocks[1] as $block) {
            preg_match_all('/\* (\S+)/', $block, $m);
            array_push($rules, ...$m[1]);
        }

        return ['rules' => array_values(array_unique($rules)), 'files' => array_values(array_unique($files[1]))];
    }

    /** @param list<Move> $moves */
    private function attempt(ComposerProject $project, array $moves, ApplyResult $result): bool
    {
        $text = $project->text();
        $names = [];
        $with = [];
        foreach ($moves as $m) {
            if ('php' === $m->category) {
                $text = $this->rewritePhp($text, $project, $m, $result);
                continue;
            }
            $packages = 'symfony' === $m->category ? $m->members : [$m->package];
            if ($m->rewrites()) {
                foreach ($packages as $p) {
                    $text = $this->set($text, [(string) $project->section($p), $p], (string) $m->constraintTo, $result);
                }
                if ('symfony' === $m->category && $project->symfonyRequire() === $m->constraintFrom) {
                    $text = $this->set($text, ['extra', 'symfony', 'require'], (string) $m->constraintTo, $result);
                }
            }
            array_push($names, ...$packages);
            if ('symfony' === $m->category) {
                // The components the project does not require itself (symfony/doctrine-bridge
                // through doctrine-bundle, symfony/http-client through a bundle…) are on the
                // same release line: they move with it, or they stay behind on the old minor.
                foreach ($project->lockedVersions() as $name => $version) {
                    if (str_starts_with($name, 'symfony/') && !\in_array($name, $names, true) && Version::parse($version)?->branch() === $m->from->branch()) {
                        $names[] = $name;
                    }
                }
            }
            if ('symfony' !== $m->category) {
                $with[] = $m->package.':'.$m->to->format();
            }
        }
        file_put_contents($project->dir.'/composer.json', $text);

        if ([] === $names) {
            $cmd = [$this->composer, 'update', '--lock', '--no-interaction', '--no-progress'];
        } else {
            $cmd = [$this->composer, 'update', ...$names];
            foreach ($with as $w) {
                array_push($cmd, '--with', $w);
            }
            array_push($cmd, '--with-dependencies', '--no-interaction', '--no-progress');
        }
        $run = $this->runner->run($cmd, $project->dir, 1800);
        // A package that wants the exact version of its sibling (scheb/2fa-totp and scheb/2fa-bundle)
        // stays locked unless it is named too: composer says which one, so name it and ask again.
        $along = [];
        for ($i = 0; $i < 5 && !$run->ok() && [] !== $names; ++$i) {
            $locked = array_values(array_diff(self::lockedOut($run->output), $names, $along));
            if ([] === $locked) {
                break;
            }
            array_push($along, ...$locked);
            array_splice($cmd, 2, 0, $locked);
            file_put_contents($project->dir.'/composer.json', $text);
            $run = $this->runner->run($cmd, $project->dir, 1800);
        }
        if ($run->ok() && [] !== $along) {
            $result->notes[] = sprintf('Moved along because composer needed it: %s.', implode(', ', $along));
        }
        $result->step('composer', $run->ok() ? 'done' : 'failed', implode(' ', $cmd), $run->exitCode, $run->tail());

        return $run->ok();
    }

    /**
     * The packages composer kept in place, so that it could not resolve the update: "- a/b is locked
     * to version 1.2.3 and an update of this package was not requested."
     *
     * @return list<string>
     */
    private static function lockedOut(string $output): array
    {
        preg_match_all('#^\s*- ([a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*) is locked to version \S+ and an update of this package was not requested#mi', $output, $m);

        return array_values(array_unique(array_map('strtolower', $m[1])));
    }

    private function rewritePhp(string $text, ComposerProject $project, Move $m, ApplyResult $result): string
    {
        $before = $text;
        $platform = $project->platformPhp();
        if (null !== $platform && null !== ($v = Version::parse($platform))) {
            $new = $m->to->format($v->segments);
            if ($new !== $platform) {
                $text = $this->set($text, ['config', 'platform', 'php'], $new, $result);
            }
        }
        $require = $project->requirePhp();
        if (Level::Patch !== $m->level && null !== $require) {
            $raised = ConstraintRewriter::raisePhp($require, $m->to);
            if (null === $raised) {
                $result->notes[] = sprintf('require.php "%s" was left as is: raise it to PHP %s by hand.', $require, $m->to->branch());
            } elseif ($raised !== $require) {
                $text = $this->set($text, ['require', 'php'], $raised, $result);
            }
        }
        if ($before === $text && Level::Patch === $m->level) {
            $result->notes[] = sprintf('PHP %s: nothing to change in composer.json, the runtime image picks the release up.', $m->to);
        }

        return $text;
    }

    /** @param list<string> $path */
    private function set(string $text, array $path, string $value, ApplyResult $result): string
    {
        $span = JsonEditor::find($text, $path);
        $old = null !== $span ? json_decode(substr($text, $span[0], $span[1] - $span[0])) : null;
        $new = JsonEditor::replace($text, $path, $value);
        if (null === $new) {
            $result->notes[] = sprintf('composer.json: %s not found, left as is.', implode('.', $path));

            return $text;
        }
        $result->rewrites[] = sprintf('%s: %s -> %s', implode('.', $path), \is_string($old) ? $old : '?', $value);

        return $new;
    }

    private function restore(string $jsonFile, string $json, string $lockFile, ?string $lock): void
    {
        file_put_contents($jsonFile, $json);
        if (null !== $lock) {
            file_put_contents($lockFile, $lock);
        } elseif (is_file($lockFile)) {
            unlink($lockFile);
        }
    }
}
