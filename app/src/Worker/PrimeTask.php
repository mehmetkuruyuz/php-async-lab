<?php

namespace App\Worker;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;

/**
 * amphp/parallel'in işçiye gönderdiği paket. Nesne serialize edilip thread'e ya da
 * process'e gider, run() orada çalışır, dönen dizi geri serialize edilir.
 *
 * @implements Task<array, never, never>
 */
final readonly class PrimeTask implements Task
{
    public function __construct(private int $limit, private int $worker, private int $workers)
    {
    }

    public function run(Channel $channel, Cancellation $cancellation): array
    {
        return PrimeCounter::slice($this->limit, $this->worker, $this->workers);
    }
}
