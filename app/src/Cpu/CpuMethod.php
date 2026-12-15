<?php

namespace App\Cpu;

use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Asal sayma işini $workers parçaya böl. Beklenecek bir şey yok, iş tamamen CPU.
 * Burada async işe yaramaz, birden fazla çekirdeğe gerçekten iş vermek gerekiyor.
 */
#[AutoconfigureTag('app.cpu_method')]
interface CpuMethod
{
    public function describe(): string;

    /** @return list<array> PrimeCounter::slice() çıktıları, işçi sırasıyla */
    public function count(int $limit, int $workers, Run $run): array;
}
