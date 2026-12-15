<?php

namespace App\Worker;

use App\Lab\Usage;

/**
 * CPU yiyen iş: limit'e kadar asal sayıları sayar.
 * Thread'lerde ve alt process'lerde de çalışıyor, o yüzden Symfony'ye hiç dokunmuyor.
 *
 * İş 1000'lik bloklara bölünüp işçilere sırayla dağıtılıyor. n % işçi yapsaydık
 * 2 işçide biri hep çift sayıları alır, hemen biterdi.
 */
final class PrimeCounter
{
    /** @param (callable(): void)|null $tick her bloktan sonra çağrılır (Fiber örneği burada kenara çekiliyor) */
    public static function slice(int $limit, int $worker, int $workers, ?callable $tick = null): array
    {
        memory_reset_peak_usage();
        $startedAt = hrtime(true);
        $cpuBefore = Usage::threadCpuMs();
        $block = 1000;
        $primes = 0;

        for ($from = $worker * $block; $from < $limit; $from += $workers * $block) {
            $to = min($from + $block, $limit);
            for ($n = max(2, $from); $n < $to; $n++) {
                for ($d = 2; $d * $d <= $n; $d++) {
                    if ($n % $d === 0) {
                        continue 2;
                    }
                }
                $primes++;
            }
            $tick && $tick();
        }

        return [
            'worker' => $worker,
            'primes' => $primes,
            'pid' => Usage::pid(),
            'tid' => Usage::threadId(),
            'from_ns' => $startedAt,
            'to_ns' => hrtime(true),
            'cpu_ms' => Usage::threadCpuMs() - $cpuBefore,
            'heap_peak_bytes' => memory_get_peak_usage(),
            'rss_kb' => Usage::status('self')['VmRSS'] ?? null,
        ];
    }
}
