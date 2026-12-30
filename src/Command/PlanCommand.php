<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Command;

use Acencyril\UpliftBundle\Plan\Move;
use Acencyril\UpliftBundle\Report\ReportWriter;
use Acencyril\UpliftBundle\Uplift;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('uplift:plan', 'Lists what can move (PHP, Symfony, your packages, the others) and what the policy would do')]
final class PlanCommand extends Command
{
    public function __construct(private readonly Uplift $uplift)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'table, json or markdown', 'table')
            ->addOption('outdated', null, InputOption::VALUE_REQUIRED, 'a saved "composer outdated --direct --format=json" instead of running it')
            ->addOption('no-outdated', null, InputOption::VALUE_NONE, 'do not run composer outdated (Packagist only)')
            ->addOption('no-audit', null, InputOption::VALUE_NONE, 'do not run composer audit (the published flaws are not looked at)')
            ->addOption('fail-on-flaws', null, InputOption::VALUE_NONE, 'exit with 1 when an installed package has a published flaw, or when composer audit gave no answer (for CI)')
            ->setHelp(<<<'HELP'
                Reads composer.json, composer.lock, <info>composer outdated</info>, Packagist and php.net, then
                classifies every move as patch, minor or major and decides it against the policy
                (UPLIFT_* environment variables):

                  <info>apply</info>    allowed, done by uplift:apply
                  <info>propose</info>  works, but goes past the policy: a person decides
                  <info>blocked</info>  cannot be done here (a PHP above UPLIFT_PHP_MAX, a constraint to widen by hand…)

                Nothing is changed. With <info>--fail-on-flaws</info> the exit code is 1 when an installed
                package has a published flaw, and also when composer audit gave no answer: silence
                is never taken for "no flaw".
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $plan = $this->uplift->plan($input->getOption('outdated'), !$input->getOption('no-outdated'), !$input->getOption('no-audit'));
        $now = new \DateTimeImmutable();
        $exit = $input->getOption('fail-on-flaws') && [] !== $plan->flaws ? Command::FAILURE : Command::SUCCESS;

        switch ($input->getOption('format')) {
            case 'json':
                $output->writeln(ReportWriter::encode(ReportWriter::data($plan, null, $now, basename($this->uplift->projectDir()))));

                return $exit;
            case 'markdown':
            case 'md':
                $output->write(ReportWriter::markdown($plan, null, $now, basename($this->uplift->projectDir())));

                return $exit;
            case 'table':
                break;
            default:
                $output->writeln('<error>--format is table, json or markdown.</error>');

                return Command::INVALID;
        }

        $io = new SymfonyStyle($input, $output);
        $io->title('Uplift plan');
        if ([] === $plan->moves) {
            $io->success('Everything is up to date.');
        } else {
            $io->table(['', 'Package', 'From', 'To', 'Level', 'Constraint', 'Why'], array_map(static fn (Move $m) => [
                ['apply' => '<info>apply</info>', 'propose' => '<comment>propose</comment>', 'blocked' => '<error>blocked</error>'][$m->decision],
                $m->package.([] !== $m->members ? ' ('.\count($m->members).')' : ''),
                (string) $m->from,
                (string) $m->to,
                $m->level->value,
                $m->rewrites() ? $m->constraintFrom.' -> '.$m->constraintTo : (string) $m->constraintFrom,
                $m->reason,
            ], $plan->moves));
        }
        if ([] !== ($paths = $plan->paths())) {
            $io->section('The way ahead (one step per run)');
            foreach ($paths as $package => $path) {
                $io->writeln(sprintf(' * %s: %s', $package, $path));
            }
            $io->newLine();
        }
        foreach ($plan->notes as $note) {
            $io->writeln(' * '.$note);
        }
        if (Command::FAILURE === $exit) {
            $io->error(null === $plan->flaws
                ? 'The published flaws were not checked (composer audit gave no answer, or was skipped): failing as --fail-on-flaws asks.'
                : sprintf('Published flaws in: %s.', implode(', ', $plan->flaws)));
        }

        return $exit;
    }
}
