<?php

namespace App\Idle;

use App\Lab\Run;
use App\Lab\ForkGuard;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * pcntl_fork: process'in kopyası çıkar. Kopya ilk anda ebeveynle aynı bellek sayfalarını paylaşır,
 * bir sayfaya yazınca o sayfa kopyalanır (copy-on-write).
 */
#[AsTaggedItem('fork', priority: 50)]
final class ForkIdle implements IdleMethod
{
    public function describe(): string
    {
        return 'pcntl_fork(): her görev ayrı bir process. RSS paylaşılan sayfaları da sayar, PSS daha dürüst.';
    }

    public function maxTasks(): int
    {
        return 64;
    }

    public function hold(int $tasks, int $ms, Run $run): int
    {
        ForkGuard::check();

        $pids = [];
        for ($i = 0; $i < $tasks; $i++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('fork başarısız');
            }
            if ($pid === 0) {
                usleep($ms * 1000);
                ForkGuard::quit();
            }
            $pids[] = $pid;
        }
        $run->log("$tasks process açıldı, hepsi usleep()'te");
        $run->checkpoint("$tasks process bekliyor", $pids);

        $done = 0;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status); // toplamazsak zombie kalırlar
            $done += pcntl_wifsignaled($status) ? 1 : 0;
        }
        $run->log("$done process bitti ve toplandı");

        return $done;
    }
}
