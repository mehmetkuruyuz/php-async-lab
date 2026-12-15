<?php

namespace App\Idle;

use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

#[AsTaggedItem('amphp', priority: 80)]
final class AmphpIdle implements IdleMethod
{
    public function describe(): string
    {
        return 'async(fn () => delay()). Fiber + Revolt\'ta bir timer + bir Future.';
    }

    public function maxTasks(): int
    {
        return 20_000;
    }

    public function hold(int $tasks, int $ms, Run $run): int
    {
        $futures = [];
        for ($i = 0; $i < $tasks; $i++) {
            $futures[] = async(static function () use ($ms): bool {
                delay($ms / 1000);
                return true;
            });
        }

        // async() fiber'ları sadece sıraya koyar. Ana kod bir an durunca hepsi başlayıp delay()'e varıyor.
        delay(0.005);
        $run->log("$tasks fiber başladı, hepsi delay()'de duruyor");
        $run->checkpoint("$tasks görev bekliyor");

        $done = count(await($futures));
        $run->log("$done görev bitti");

        return $done;
    }
}
