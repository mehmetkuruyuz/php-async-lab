<?php

namespace App\Cpu;

use Amp\Parallel\Context\ContextFactory;
use Amp\Parallel\Context\ProcessContextFactory;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem('amphp-process', priority: 75)]
final class AmphpProcessCpu extends AmphpParallelCpu
{
    public function describe(): string
    {
        return 'amphp/parallel + ProcessContextFactory: her işçi proc_open ile açılan yeni bir php.';
    }

    protected function contextFactory(): ContextFactory
    {
        return new ProcessContextFactory();
    }
}
