<?php

namespace App\Cpu;

use App\Lab\Run;
use App\Lab\Unsupported;
use App\Worker\PrimeCounter;
use Spatie\Async\Pool;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * spatie/async: closure'ı serialize edip yeni bir php process'inde çalıştırıyor.
 * API en kısa olanı. Ama process genelinde SIGCHLD handler'ı kuruyor, dikkat.
 */
#[AsTaggedItem('spatie-async', priority: 70)]
final class SpatieAsyncCpu implements CpuMethod
{
    public function describe(): string
    {
        return 'Pool::create()->add(fn)->then(...), sonra wait(). Her görev ayrı php process\'i.';
    }

    public function count(int $limit, int $workers, Run $run): array
    {
        if (PHP_ZTS) {
            // Denedik: arkada başka istekler varken 3 çalıştırmadan birinde FrankenPHP exit 139 ile düştü.
            // spatie pcntl_async_signals() açıp SIGCHLD handler kuruyor; sinyal başka bir thread'e
            // (ping'e bakan PHP thread'i ya da Go) düşünce handler yanlış yerde çalışıyor.
            throw new Unsupported('spatie process geneli SIGCHLD handler kuruyor. FrankenPHP\'de sinyal başka bir thread\'e düşünce sunucu çöküyor (exit 139).');
        }
        if (extension_loaded('swoole')) {
            throw new Unsupported('Swoole worker\'ında pcntl_waitpid() kapalı, spatie askıda kalıyor.');
        }
        if (!Pool::isSupported()) {
            // Kontrol etmezsek spatie sessizce senkron çalışıyor
            throw new Unsupported('pcntl ve posix eklentileri gerekli.');
        }

        // Varsayılan PHP_BINARY. FrankenPHP'de boş, FPM'de php-fpm'in kendisi. CLI php'yi biz veriyoruz.
        $pool = Pool::create()
            ->withBinary((new PhpExecutableFinder())->find(false) ?: 'php')
            ->concurrency($workers)
            ->timeout(120);

        $results = [];
        $error = null;
        for ($i = 0; $i < $workers; $i++) {
            $pool->add(static fn () => PrimeCounter::slice($limit, $i, $workers))
                ->then(function (array $result) use (&$results, $run): void {
                    $results[] = $result;
                    $run->log("işçi {$result['worker']} bitti, pid {$result['pid']}");
                })
                ->catch(function (\Throwable $e) use (&$error): void {
                    $error ??= $e;
                });
        }
        $run->log("$workers görev havuza eklendi");

        try {
            $pool->wait();
        } finally {
            // spatie'nin bıraktığı SIGCHLD handler'ı kalırsa sonraki symfony/process çağrısı "-1" ile düşüyor
            pcntl_signal(SIGCHLD, SIG_DFL);
        }

        if ($error) {
            throw $error;
        }
        usort($results, fn ($a, $b) => $a['worker'] <=> $b['worker']);

        return $results;
    }
}
