<?php

namespace App\Idle;

use App\Lab\Run;
use App\Lab\Unsupported;
use parallel\Runtime;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * ext-parallel ile gerçek thread. Her Runtime ayrı bir thread ve içinde ayrı, boş bir PHP.
 */
#[AsTaggedItem('thread', priority: 60)]
final class ThreadIdle implements IdleMethod
{
    public function describe(): string
    {
        return 'new parallel\Runtime(): aynı process içinde yeni bir işletim sistemi thread\'i ve yeni bir PHP.';
    }

    public function maxTasks(): int
    {
        return 64;
    }

    public function hold(int $tasks, int $ms, Run $run): int
    {
        if (!extension_loaded('parallel')) {
            throw new Unsupported('ZTS PHP + parallel eklentisi gerekli, sadece FrankenPHP imajında var.');
        }

        $runtimes = [];
        $futures = [];
        for ($i = 0; $i < $tasks; $i++) {
            $runtimes[$i] = new Runtime();
            // Closure kopyalanıp thread'e gönderilir. Dışarıdaki değişkenlere erişemez, parametre ile verilir.
            $futures[$i] = $runtimes[$i]->run(static function (int $ms): bool {
                usleep($ms * 1000);
                return true;
            }, [$ms]);
        }
        $run->log("$tasks thread açıldı, hepsi usleep()'te");
        $run->checkpoint("$tasks thread bekliyor");

        $done = 0;
        foreach ($futures as $i => $future) {
            $done += $future->value() ? 1 : 0; // bitene kadar bekler
            $runtimes[$i]->close();
        }
        $run->log("$done thread bitti ve kapandı");

        return $done;
    }
}
