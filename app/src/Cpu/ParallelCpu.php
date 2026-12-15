<?php

namespace App\Cpu;

use App\Lab\Run;
use App\Lab\Unsupported;
use App\Worker\PrimeCounter;
use parallel\Runtime;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Kütüphane yok: ext-parallel. Her Runtime bir thread. Thread boş bir PHP ile başlar,
 * sınıflarımızı tanısın diye Composer autoload'unu açılışta yüklüyoruz.
 */
#[AsTaggedItem('parallel', priority: 85)]
final readonly class ParallelCpu implements CpuMethod
{
    public function __construct(#[Autowire('%kernel.project_dir%')] private string $projectDir)
    {
    }

    public function describe(): string
    {
        return 'Düz parallel\Runtime: aynı process, ayrı thread. Tüm işçilerin pid\'i aynı, tid\'i farklı.';
    }

    public function count(int $limit, int $workers, Run $run): array
    {
        if (!extension_loaded('parallel')) {
            throw new Unsupported('ZTS PHP + parallel eklentisi gerekli, sadece FrankenPHP imajında var.');
        }

        $runtimes = [];
        $futures = [];
        for ($i = 0; $i < $workers; $i++) {
            $runtimes[$i] = new Runtime($this->projectDir.'/vendor/autoload.php');
            $futures[$i] = $runtimes[$i]->run(
                static fn (int $limit, int $i, int $workers) => PrimeCounter::slice($limit, $i, $workers),
                [$limit, $i, $workers],
            );
        }
        $run->note('elimizdeki', get_debug_type($futures[0] ?? null).' x '.count($futures));
        $run->log("$workers thread başladı");

        $results = [];
        foreach ($futures as $i => $future) {
            $results[] = $future->value();
            $runtimes[$i]->close();
        }

        return $results;
    }
}
