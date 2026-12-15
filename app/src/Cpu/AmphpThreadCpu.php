<?php

namespace App\Cpu;

use Amp\Parallel\Context\ContextFactory;
use Amp\Parallel\Context\ThreadContext;
use Amp\Parallel\Context\ThreadContextFactory;
use App\Lab\Unsupported;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem('amphp-thread', priority: 80)]
final class AmphpThreadCpu extends AmphpParallelCpu
{
    public function describe(): string
    {
        return 'amphp/parallel + ThreadContextFactory: altta ext-parallel. ZTS PHP şart.';
    }

    protected function contextFactory(): ContextFactory
    {
        if (!ThreadContext::isSupported()) {
            throw new Unsupported('ZTS PHP + parallel eklentisi gerekli, sadece FrankenPHP imajında var.');
        }

        return new ThreadContextFactory();
    }
}
