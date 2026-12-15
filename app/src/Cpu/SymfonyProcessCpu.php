<?php

namespace App\Cpu;

use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Her işçi için "bin/console app:count-primes" çalıştırıyor. En şeffaf yol ama
 * her process Symfony kernel'ini baştan kuruyor, açılış maliyeti en yüksek olan bu.
 */
#[AsTaggedItem('symfony-process', priority: 60)]
final readonly class SymfonyProcessCpu implements CpuMethod
{
    public function __construct(#[Autowire('%kernel.project_dir%')] private string $projectDir)
    {
    }

    public function describe(): string
    {
        return 'new Process([...])->start() beklemez, hepsini başlatıp sonra wait() ile topluyoruz.';
    }

    public function count(int $limit, int $workers, Run $run): array
    {
        $php = (new PhpExecutableFinder())->find(false) ?: throw new \RuntimeException('php CLI bulunamadı');

        $processes = [];
        for ($i = 0; $i < $workers; $i++) {
            $process = new Process([$php, $this->projectDir.'/bin/console', 'app:count-primes', $limit, $i, $workers]);
            $process->setTimeout(120);
            $process->start();
            $processes[] = $process;
            $run->log("işçi $i başladı, pid {$process->getPid()}");
        }

        return array_map(function (Process $process) {
            $process->wait();
            if (!$process->isSuccessful()) {
                throw new ProcessFailedException($process);
            }

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }, $processes);
    }
}
