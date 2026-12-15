<?php

namespace App\Idle;

use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Düz Fiber. Her fiber "şu saatte uyandır" deyip duruyor, biz sırayla uyandırıyoruz.
 */
#[AsTaggedItem('fiber', priority: 100)]
final class FiberIdle implements IdleMethod
{
    public function describe(): string
    {
        return 'new Fiber() + Fiber::suspend(). Her fiber\'ın kendi C yığını (stack) var.';
    }

    public function maxTasks(): int
    {
        return 20_000;
    }

    public function hold(int $tasks, int $ms, Run $run): int
    {
        $fibers = [];
        $wakeAt = [];

        for ($i = 0; $i < $tasks; $i++) {
            $fibers[$i] = new \Fiber(function (int $until): string {
                \Fiber::suspend($until); // ana koda "beni şu zaman uyandır" diyor
                return 'uyandım';
            });
            $wakeAt[$i] = $fibers[$i]->start(hrtime(true) + $ms * 1_000_000);
        }
        $run->log("$tasks fiber açıldı, hepsi suspend'de");
        $run->note('fiber.stack_size', ini_get('fiber.stack_size') ?: 'varsayılan');
        $run->checkpoint("$tasks fiber bekliyor");

        $done = 0;
        foreach ($wakeAt as $i => $until) {
            $left = $until - hrtime(true);
            if ($left > 0) {
                usleep(intdiv($left, 1000));
            }
            $fibers[$i]->resume();
            $done += $fibers[$i]->isTerminated() ? 1 : 0;
        }
        $run->log("$done fiber uyandı ve bitti");

        return $done;
    }
}
