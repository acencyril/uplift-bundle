<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Command;

use Acencyril\UpliftBundle\Policy;
use Acencyril\UpliftBundle\Runner\Runner;
use Acencyril\UpliftBundle\Shelter\Shelter;
use Acencyril\UpliftBundle\Source\AuditReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('uplift:shelter', 'Read-only mode: visitors read a copy of the site while a grave flaw is open')]
final class ShelterCommand extends Command
{
    private const ACTIONS = ['prepare', 'rules', 'check', 'close', 'open', 'status'];

    public function __construct(
        private readonly Runner $runner,
        private readonly Policy $policy,
        private readonly string $shelterDir,
        private readonly string $projectDir,
        private readonly string $composer = 'composer',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, implode(', ', self::ACTIONS))
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'prepare: the public address of the site (default: UPLIFT_SHELTER_URL)')
            ->addOption('server', null, InputOption::VALUE_REQUIRED, 'rules: nginx, apache or caddy (caddy for FrankenPHP)', 'nginx')
            ->setHelp(<<<'HELP'
                  <info>prepare</info>  visits the site as anybody would and keeps what it reads; every night
                  <info>rules</info>    prints the lines to put once in the configuration of the web server
                  <info>check</info>    runs composer audit, then closes or opens the site, as UPLIFT_SHELTER says; every few minutes
                  <info>close</info>    makes the site read-only by hand; only <info>open</info> ends it
                  <info>open</info>     opens it again; the flaws of now no longer close it, a new one will
                  <info>status</info>   says what the visitors see

                While the site is read-only, PHP receives nothing from the visitors: accounts, forms and payments
                are off.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $shelter = new Shelter($this->shelterDir);
            switch ($input->getArgument('action')) {
                case 'prepare':
                    $output->writeln($shelter->prepare((string) ($input->getOption('url') ?? $this->policy->shelterUrl)));

                    return Command::SUCCESS;
                case 'rules':
                    $output->write($shelter->rules((string) $input->getOption('server')), false, OutputInterface::OUTPUT_RAW);

                    return Command::SUCCESS;
                case 'check':
                    return $this->check($shelter, $output);
                case 'close':
                    $shelter->close(true);
                    $output->writeln('The site is read-only. Only "uplift:shelter open" ends it.');

                    return Command::SUCCESS;
                case 'open':
                    $shelter->accept();
                    $output->writeln('The site is open.');

                    return Command::SUCCESS;
                case 'status':
                    $output->writeln($shelter->closed() ? 'The visitors read the copy.' : ($shelter->ready() ? 'The site is open, and its copy is ready.' : 'The site is open. It has no copy: it cannot be read-only.'));

                    return Command::SUCCESS;
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::FAILURE;
        }
        $output->writeln('<error>The action is one of: '.implode(', ', self::ACTIONS).'.</error>');

        return Command::INVALID;
    }

    private function check(Shelter $shelter, OutputInterface $output): int
    {
        if ('off' === $this->policy->shelter) {
            // turned off while the site was closed: it must not stay closed for ever
            $output->writeln(null !== $shelter->follow([]) ? 'UPLIFT_SHELTER is off: the site is open again.' : 'UPLIFT_SHELTER is off: nothing closes the site.');

            return Command::SUCCESS;
        }
        $run = $this->runner->run([$this->composer, 'audit', '--locked', '--no-dev', '--format=json', '--no-interaction'], $this->projectDir, 120);
        if (null === $report = AuditReport::fromOutput($run->output)) {
            // "could not look" is not "nothing found": a closed site stays closed
            $output->writeln('<error>composer audit gave no answer: the published flaws were NOT checked, nothing moves.</error>');

            return Command::FAILURE;
        }
        $grave = $report->having('high' === $this->policy->shelter ? ['critical', 'high'] : ['critical']);
        $said = $shelter->follow($grave);
        $output->writeln($said ?? ($shelter->closed() ? 'The site stays read-only.' : 'Nothing that closes the site.'));

        return Command::SUCCESS;
    }
}
