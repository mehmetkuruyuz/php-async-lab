<?php

namespace App\Cpu;

use App\Lab\ForkGuard;
use App\Lab\Run;
use App\Worker\PrimeCounter;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Kütüphane yok: pcntl_fork + bir çift UNIX soketi. Çocuk sonucu sokete yazar ve ölür,
 * ebeveyn okur ve çocuğu toplar.
 */
#[AsTaggedItem('fork', priority: 90)]
final class ForkCpu implements CpuMethod
{
    public function describe(): string
    {
        return 'Düz pcntl_fork(): process kopyalanır, sonuç stream_socket_pair() ile geri gelir.';
    }

    public function count(int $limit, int $workers, Run $run): array
    {
        ForkGuard::check();

        $sockets = [];
        for ($i = 0; $i < $workers; $i++) {
            [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('fork başarısız');
            }
            if ($pid === 0) {
                // Çocuk: hesapla, yaz, sessizce öl
                fclose($parentEnd);
                fwrite($childEnd, json_encode(PrimeCounter::slice($limit, $i, $workers)));
                fclose($childEnd);
                ForkGuard::quit();
            }

            fclose($childEnd);
            $sockets[$pid] = $parentEnd;
            $run->log("işçi $i fork edildi, pid $pid");
        }

        $results = [];
        foreach ($sockets as $pid => $socket) {
            $results[] = json_decode(stream_get_contents($socket), true, flags: JSON_THROW_ON_ERROR);
            fclose($socket);
            pcntl_waitpid($pid, $status); // zombie kalmasın
        }

        return $results;
    }
}
