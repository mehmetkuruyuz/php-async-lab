<?php

namespace App\Lab;

/**
 * Bir çalıştırmada olan her şeyi toplar: akış günlüğü, zaman çizelgesi, RAM ve CPU.
 * Yöntemler bunu elden ele taşır, controller en sonda report() ile JSON'a çevirir.
 */
final class Run
{
    private const MAX_SPANS = 200;

    private array $before;
    private bool $peakRssReset;
    private int $startedAt;
    private array $log = [];
    private array $spans = [];
    private array $openSpans = [];
    private array $checkpoints = [];
    private array $notes = [];
    private float $workerCpuMs = 0;

    public function __construct()
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $this->peakRssReset = Usage::resetPeakRss();
        $this->before = Usage::snapshot();
        $this->startedAt = hrtime(true);
    }

    public function elapsedMs(?int $at = null): float
    {
        return round((($at ?? hrtime(true)) - $this->startedAt) / 1e6, 1);
    }

    public function log(string $message): void
    {
        $this->log[] = ['t' => $this->elapsedMs(), 'message' => $message];
    }

    public function note(string $key, mixed $value): void
    {
        $this->notes[$key] = $value;
    }

    public function begin(string $id): void
    {
        $this->openSpans[$id] = hrtime(true);
    }

    public function end(string $id, array $info = []): void
    {
        $this->addSpan($id, $this->openSpans[$id] ?? $this->startedAt, hrtime(true), $info);
        unset($this->openSpans[$id]);
    }

    // Thread ve process'ler kendi hrtime değerlerini getirir. hrtime makinedeki
    // monoton saati okuduğu için başka process'ten gelen değer de aynı çizelgeye oturur.
    public function addSpan(string $id, int $fromNs, int $toNs, array $info = []): void
    {
        if (count($this->spans) < self::MAX_SPANS) {
            $this->spans[] = ['id' => $id, 'from' => $this->elapsedMs($fromNs), 'to' => $this->elapsedMs($toNs)] + $info;
        }
    }

    // Ayrı process'teki işçinin kendi ölçtüğü CPU. getrusage(RUSAGE_CHILDREN) sadece
    // waitpid ile toplanmış çocukları sayıyor, amphp gibi kütüphaneler çocuğu bizden sonra topluyor.
    public function addWorkerCpu(float $ms): void
    {
        $this->workerCpuMs += $ms;
    }

    // Görevler hâlâ beklerken RAM'e bakmak için. Çocuk process'ler ayrı sayılır.
    public function checkpoint(string $label, array $childPids = []): void
    {
        $now = Usage::snapshot();
        $point = [
            'label' => $label,
            't' => $this->elapsedMs(),
            'php_bytes' => $now['php_bytes'] - $this->before['php_bytes'],
            'rss_kb' => $now['rss_kb'] - $this->before['rss_kb'],
            'threads' => $now['threads'],
        ];

        if ($childPids) {
            $rss = $pss = 0;
            foreach ($childPids as $pid) {
                $rss += Usage::status($pid)['VmRSS'] ?? 0;
                $pss += Usage::pssKb($pid) ?? 0;
            }
            $point['children'] = ['count' => count($childPids), 'rss_kb' => $rss, 'pss_kb' => $pss];
        }

        $this->checkpoints[] = $point;
    }

    public function report(): array
    {
        $after = Usage::snapshot();
        $wallMs = $this->elapsedMs();
        $selfMs = ($after['cpu_self_us'] - $this->before['cpu_self_us']) / 1000;
        $rusageChildrenMs = ($after['cpu_children_us'] - $this->before['cpu_children_us']) / 1000;
        $childrenMs = max($rusageChildrenMs, $this->workerCpuMs);
        $childMaxRss = $after['children_max_rss_kb'];

        return [
            'wall_ms' => $wallMs,
            'cpu' => [
                'self_ms' => round($selfMs, 1),
                'children_ms' => round($childrenMs, 1),
                'children_source' => $childrenMs > $rusageChildrenMs ? 'işçilerin bildirdiği' : 'getrusage',
                'total_ms' => round($selfMs + $childrenMs, 1),
                // 1'in üstü: aynı anda birden fazla çekirdek çalışmış
                'cores' => $wallMs > 0 ? round(($selfMs + $childrenMs) / $wallMs, 2) : 0,
            ],
            'memory' => [
                'php_before_bytes' => $this->before['php_bytes'],
                'php_peak_extra_bytes' => $after['php_peak_bytes'] - $this->before['php_bytes'],
                'php_left_bytes' => $after['php_bytes'] - $this->before['php_bytes'],
                'rss_before_kb' => $this->before['rss_kb'],
                'rss_peak_kb' => $this->peakRssReset ? $after['hwm_kb'] : null,
                'rss_after_kb' => $after['rss_kb'],
                // Process ömrü boyunca en büyük çocuk. Değişmediyse bu çalıştırmaya ait değil.
                'child_max_rss_kb' => $childMaxRss !== $this->before['children_max_rss_kb'] ? $childMaxRss : null,
            ],
            'threads' => ['before' => $this->before['threads'], 'after' => $after['threads']],
            'checkpoints' => $this->checkpoints,
            'spans' => $this->spans,
            'log' => $this->log,
            'notes' => $this->notes ?: new \stdClass(), // boşken JSON'da [] değil {} olsun
        ];
    }
}
