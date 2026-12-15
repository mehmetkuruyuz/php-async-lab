<?php

namespace App\Command;

use App\Worker\PrimeCounter;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * symfony/process örneğinin her işçi için başlattığı komut. Sonucu JSON olarak stdout'a basar.
 */
#[AsCommand('app:count-primes', 'Asal sayma işinin bir parçasını hesaplar')]
final class CountPrimesCommand
{
    public function __invoke(
        OutputInterface $output,
        #[Argument] int $limit,
        #[Argument] int $worker = 0,
        #[Argument] int $workers = 1,
    ): int {
        $output->write(json_encode(PrimeCounter::slice($limit, $worker, $workers)));

        return 0;
    }
}
