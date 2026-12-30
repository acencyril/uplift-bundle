<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Apply;

use Acencyril\UpliftBundle\Runner\Runner;

/**
 * Is there anything to say that an upgrade works? No test command, or a PHPUnit suite
 * without a single test, is no: PHPUnit exits with 0 when it ran nothing.
 */
final class TestSuite
{
    /** Why there is no test, or null when there are some, or when it cannot be known before running them. */
    public static function missing(string $command, Runner $runner, string $dir): ?string
    {
        if ('' === trim($command)) {
            return 'UPLIFT_TEST_COMMAND is empty';
        }
        // only a plain PHPUnit command can be asked for its list; "make test" or "a && b" cannot
        if (!preg_match('#^(?:[^\s;&|<>`$]*php\d*(?:\.\d+)?\s+(?:-d\s+\S+\s+)*)?[^\s;&|<>`$]*(?:simple-)?phpunit(?:\.phar)?(?:\s[^;&|<>`$]*)?$#', trim($command))) {
            return null;
        }
        $list = $runner->run($command.' --list-tests', $dir, 300);

        // a suite that cannot be listed is not an empty one: running it will tell
        return $list->ok() && str_contains($list->output, 'Available test') && !preg_match('/^\s*- \S/m', $list->output) ? 'the PHPUnit suite is empty' : null;
    }

    /** Did this run, although it succeeded, execute nothing? */
    public static function ranNothing(string $output): bool
    {
        return 1 === preg_match('/^No tests executed!/m', $output);
    }
}
