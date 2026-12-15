<?php

namespace App\Cpu;

use App\Lab\Run;
use App\Worker\PrimeCounter;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Fiber paralel değil. Parçalar sırayla değil iç içe ilerliyor ama hepsi aynı çekirdekte.
 * Zaman çizelgesinde hepsi birlikte başlayıp birlikte bitiyor gibi görünür, toplam süre değişmez.
 */
#[AsTaggedItem('fiber', priority: 95)]
final class FiberCpu implements CpuMethod
{
    public function describe(): string
    {
        return 'Her parça bir fiber, her bloktan sonra Fiber::suspend(). İç içe ilerler ama tek çekirdek.';
    }

    public function count(int $limit, int $workers, Run $run): array
    {
        $fibers = [];
        for ($i = 0; $i < $workers; $i++) {
            $fibers[$i] = new \Fiber(
                fn () => PrimeCounter::slice($limit, $i, $workers, static fn () => \Fiber::suspend()),
            );
            $fibers[$i]->start();
        }
        $run->log("$workers fiber başladı, sırayla birer blok ilerliyorlar");

        $switches = 0;
        do {
            $alive = 0;
            foreach ($fibers as $fiber) {
                if (!$fiber->isTerminated()) {
                    $fiber->resume();
                    $switches++;
                    $alive++;
                }
            }
        } while ($alive);
        $run->note('fiber geçişi', $switches);

        return array_map(fn (\Fiber $fiber) => $fiber->getReturn(), $fibers);
    }
}
