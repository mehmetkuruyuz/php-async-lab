<?php

namespace App\Lab;

/**
 * Process ve thread'in ne kadar RAM ve CPU kullandığını okur.
 * Kaynaklar: getrusage() ve Linux'un /proc dosyaları.
 */
final class Usage
{
    public static function snapshot(): array
    {
        $status = self::status('self');

        return [
            'php_bytes' => memory_get_usage(),
            'php_peak_bytes' => memory_get_peak_usage(),
            'rss_kb' => $status['VmRSS'] ?? null,
            'hwm_kb' => $status['VmHWM'] ?? null,
            'threads' => $status['Threads'] ?? null,
            'cpu_self_us' => self::cpuMicros(getrusage(0)),
            'cpu_children_us' => self::cpuMicros(getrusage(1)),
            'children_max_rss_kb' => getrusage(1)['ru_maxrss'] ?? 0,
        ];
    }

    // VmHWM process ömrü boyunca en yüksek RSS'i tutar. Sıfırlamazsak kalıcı worker'da
    // önceki isteklerin tepesini görürüz.
    public static function resetPeakRss(): bool
    {
        return @file_put_contents('/proc/self/clear_refs', '5') !== false;
    }

    /** @return array<string, int> VmRSS, VmHWM, Threads ... (kB) */
    public static function status(int|string $pid): array
    {
        $raw = @file_get_contents("/proc/$pid/status");
        if ($raw === false) {
            return [];
        }

        preg_match_all('/^(\w+):\s+(\d+)/m', $raw, $m);

        return array_map('intval', array_combine($m[1], $m[2]));
    }

    // Fork edilen çocuk, sayfaları ebeveynle paylaşır. RSS bunları her çocukta yeniden sayar,
    // PSS ise paylaşılan sayfayı paylaşan sayısına böler. Gerçek maliyete PSS daha yakın.
    public static function pssKb(int $pid): ?int
    {
        $raw = @file_get_contents("/proc/$pid/smaps_rollup");

        return $raw !== false && preg_match('/^Pss:\s+(\d+)/m', $raw, $m) ? (int) $m[1] : null;
    }

    // getrusage() bütün process'i verir. Tek bir thread'in CPU'su için /proc/thread-self lazım.
    public static function threadCpuMs(): ?float
    {
        $stat = @file_get_contents('/proc/thread-self/stat');
        if ($stat === false) {
            return null;
        }

        // İkinci alan parantez içinde process adı, içinde boşluk olabilir. Ondan sonrasını bölüyoruz.
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        $ticks = (int) $fields[11] + (int) $fields[12]; // utime + stime

        return $ticks * 10.0; // Linux'ta saniyede 100 tick
    }

    public static function threadId(): ?int
    {
        $link = @readlink('/proc/thread-self'); // "12/task/57"

        return $link ? (int) basename($link) : null;
    }

    public static function pid(): int
    {
        // posix_getpid() her çağrıda çekirdeğe sorar, fork edilmiş çocukta da kendi pid'ini verir.
        return function_exists('posix_getpid') ? posix_getpid() : getmypid();
    }

    private static function cpuMicros(array $r): int
    {
        return $r['ru_utime.tv_sec'] * 1_000_000 + $r['ru_utime.tv_usec']
            + $r['ru_stime.tv_sec'] * 1_000_000 + $r['ru_stime.tv_usec'];
    }
}
