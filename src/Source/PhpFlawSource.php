<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Source;

/** Where the published flaws of PHP itself come from: the PHP project in production, a fixed list in tests. */
interface PhpFlawSource
{
    /**
     * @return list<PhpFlaw>
     *
     * @throws \RuntimeException when the list could not be read: never an empty list instead
     */
    public function flaws(): array;
}
