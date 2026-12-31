<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Plan;

use Acencyril\UpliftBundle\Policy;
use Acencyril\UpliftBundle\Semver\Version;

/** Everything that can move, decided against a policy. */
final class Plan
{
    /**
     * @param list<Move>        $moves
     * @param list<string>      $notes things a person should know (an unsupported PHP branch, an abandoned package…)
     * @param list<string>|null $flaws the packages composer audit names as having a published flaw;
     *                                 null when the flaws were not checked (no audit, or no answer)
     */
    public function __construct(
        public readonly Policy $policy,
        public readonly array $moves,
        public readonly array $notes,
        public readonly ?Version $php,
        public readonly ?Version $phpAfter,
        public readonly ?array $flaws = null,
    ) {
    }

    /** @return list<Move> */
    public function toApply(): array
    {
        return array_values(array_filter($this->moves, static fn (Move $m) => 'apply' === $m->decision));
    }

    /** @return list<Move> */
    public function withDecision(string $decision): array
    {
        return array_values(array_filter($this->moves, static fn (Move $m) => $decision === $m->decision));
    }

    /**
     * The way ahead for each package that is more than one run behind:
     * "7.3.5 -> 7.4.8 now; then 8.1.9 in later runs".
     *
     * @return array<string, string> package => path
     */
    public function paths(): array
    {
        $out = [];
        foreach ($this->firstMoves() as $package => $m) {
            if ([] === $m->later) {
                continue;
            }
            $now = match ($m->decision) {
                'apply' => 'now',
                'propose' => 'waits for a decision',
                default => 'blocked',
            };
            $out[$package] = sprintf('%s -> %s %s; then %s in later runs', $m->from, $m->to, $now, implode(', ', $m->later));
        }

        return $out;
    }

    /**
     * The steps left for later runs, per package: ["symfony/*" => ["8.1.9"]].
     *
     * @return array<string, list<string>>
     */
    public function ahead(): array
    {
        return array_filter(array_map(static fn (Move $m) => array_values(array_map('strval', $m->later)), $this->firstMoves()), static fn (array $l) => [] !== $l);
    }

    /** @return array<string, Move> per package, the move of this run (the applied one when there is one) */
    private function firstMoves(): array
    {
        $first = [];
        foreach ($this->moves as $m) {
            if (!isset($first[$m->package]) || 'apply' === $m->decision) {
                $first[$m->package] ??= $m;
                if ('apply' === $m->decision) {
                    $first[$m->package] = $m;
                }
            }
        }

        return $first;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'policy' => $this->policy->toArray(),
            'php' => ['current' => $this->php?->format(), 'after' => $this->phpAfter?->format(), 'max' => $this->policy->phpMax],
            'moves' => array_map(static fn (Move $m) => $m->toArray(), $this->moves),
            'paths' => $this->paths(),
            'flaws' => $this->flaws,
            'notes' => $this->notes,
        ];
    }
}
