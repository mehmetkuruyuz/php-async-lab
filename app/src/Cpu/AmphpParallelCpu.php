<?php

namespace App\Cpu;

use Amp\Parallel\Context\ContextFactory;
use Amp\Parallel\Worker\ContextWorkerFactory;
use Amp\Parallel\Worker\ContextWorkerPool;
use App\Lab\Run;
use App\Worker\PrimeTask;

use function Amp\Future\await;

/**
 * amphp/parallel: bir işçi havuzu kurup Task gönderiyoruz. İşçinin thread mi process mi
 * olacağına ContextFactory karar veriyor, gerisi aynı.
 */
abstract class AmphpParallelCpu implements CpuMethod
{
    abstract protected function contextFactory(): ContextFactory;

    public function count(int $limit, int $workers, Run $run): array
    {
        $pool = new ContextWorkerPool($workers, new ContextWorkerFactory(contextFactory: $this->contextFactory()));

        try {
            $executions = [];
            for ($i = 0; $i < $workers; $i++) {
                $executions[] = $pool->submit(new PrimeTask($limit, $i, $workers));
            }
            $run->note('elimizdeki', get_debug_type($executions[0]).' x '.count($executions));
            $run->log("$workers görev havuza gönderildi");

            return await(array_map(fn ($execution) => $execution->getFuture(), $executions));
        } finally {
            $pool->shutdown();
        }
    }
}
