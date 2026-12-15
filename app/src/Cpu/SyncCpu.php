<?php

namespace App\Cpu;

use App\Lab\Run;
use App\Worker\PrimeCounter;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem('sync', priority: 100)]
final class SyncCpu implements CpuMethod
{
    public function describe(): string
    {
        return 'Aynı parçalar aynı thread\'de sırayla. Karşılaştırma için başlangıç noktası, tek çekirdek.';
    }

    public function count(int $limit, int $workers, Run $run): array
    {
        $results = [];
        for ($i = 0; $i < $workers; $i++) {
            $results[] = PrimeCounter::slice($limit, $i, $workers);
            $run->log("parça $i bitti");
        }

        return $results;
    }
}
