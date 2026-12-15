<?php

namespace App\Idle;

use App\Lab\Run;
use App\Lab\Unsupported;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem('swoole-coroutine', priority: 70)]
final class SwooleCoroutineIdle implements IdleMethod
{
    public function describe(): string
    {
        return 'Coroutine::create() + Coroutine::sleep(). Swoole\'un kendi coroutine\'i, Fiber değil.';
    }

    public function maxTasks(): int
    {
        return 20_000;
    }

    public function hold(int $tasks, int $ms, Run $run): int
    {
        if (!extension_loaded('swoole') || Coroutine::getCid() < 0) {
            throw new Unsupported('Sadece Swoole sunucusunda çalışır.');
        }

        $group = new WaitGroup();
        $done = 0;
        for ($i = 0; $i < $tasks; $i++) {
            $group->add();
            // create() coroutine'i hemen çalıştırır, sleep()'e gelince geri döner
            Coroutine::create(static function () use ($ms, $group, &$done): void {
                Coroutine::sleep($ms / 1000);
                $done++;
                $group->done();
            });
        }
        $run->log("$tasks coroutine açıldı, hepsi sleep()'te");
        $run->note('aynı anda yaşayan coroutine', Coroutine::stats()['coroutine_num'] ?? null);
        $run->checkpoint("$tasks coroutine bekliyor");

        $group->wait();
        $run->log("$done coroutine bitti");

        return $done;
    }
}
