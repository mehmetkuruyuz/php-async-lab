<?php

namespace App\Lab;

/**
 * Web sunucusunun içinde fork etmek tehlikeli. Bu sınıf ne zaman olmayacağını ve
 * çocuğun nasıl temiz çıkacağını tek yerde topluyor.
 */
final class ForkGuard
{
    public static function check(): void
    {
        if (!function_exists('pcntl_fork')) {
            throw new Unsupported('pcntl eklentisi yok.');
        }
        if (PHP_ZTS) {
            // FrankenPHP tek process, içinde Go ve bir sürü thread var. fork sadece çağıran thread'i
            // kopyalar, Go runtime'ı yarım kalır.
            throw new Unsupported('Çok thread\'li process\'te (FrankenPHP) fork güvenli değil.');
        }
        if (extension_loaded('swoole')) {
            throw new Unsupported('Swoole worker\'ında pcntl_waitpid() kapalı, çocukları toplayamıyoruz.');
        }
    }

    // Çocuk exit() ile çıkarsa PHP kapanış işlerini yapar. FPM'de bu, çocuğun FastCGI soketine
    // cevap yazması demek. RoadRunner'da da pipe'a. O yüzden hiçbir şey yapmadan kendini öldürüyor.
    public static function quit(): never
    {
        posix_kill(posix_getpid(), SIGKILL);
        exit(1); // buraya gelinmez
    }
}
