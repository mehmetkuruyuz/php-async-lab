<?php

namespace App\Idle;

use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * N tane görev aç, hepsi aynı anda $ms kadar beklesin. İş yok, sadece bekleme.
 * Soru şu: bekleyen bir görev RAM'de ne kadar yer kaplıyor?
 * Hepsi beklerken $run->checkpoint() çağrılır, ölçüm o an alınır.
 */
#[AutoconfigureTag('app.idle_method')]
interface IdleMethod
{
    public function describe(): string;

    // Bu yöntemle kaç görev açmaya izin veriyoruz (thread ve process pahalı)
    public function maxTasks(): int;

    /** @return int biten görev sayısı */
    public function hold(int $tasks, int $ms, Run $run): int;
}
