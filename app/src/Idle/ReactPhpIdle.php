<?php

namespace App\Idle;

use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

use function React\Async\async;
use function React\Async\await;
use function React\Async\delay;
use function React\Promise\all;

#[AsTaggedItem('reactphp', priority: 90)]
final class ReactPhpIdle implements IdleMethod
{
    public function describe(): string
    {
        return 'async(fn () => delay()). Fiber + event loop\'ta bir timer + bir promise.';
    }

    public function maxTasks(): int
    {
        return 20_000;
    }

    public function hold(int $tasks, int $ms, Run $run): int
    {
        $promises = [];
        for ($i = 0; $i < $tasks; $i++) {
            // async()() fiber'ı hemen başlatır, delay()'e gelince durur
            $promises[] = async(static function () use ($ms): bool {
                delay($ms / 1000);
                return true;
            })();
        }
        $run->log("$tasks fiber açıldı, hepsi delay()'de duruyor");
        $run->checkpoint("$tasks görev bekliyor");

        $done = count(await(all($promises)));
        $run->log("$done görev bitti");

        return $done;
    }
}
