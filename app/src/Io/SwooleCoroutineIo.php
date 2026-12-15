<?php

namespace App\Io;

use App\Lab\Body;
use App\Lab\Run;
use App\Lab\Unsupported;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use Swoole\Coroutine\WaitGroup;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Swoole coroutine'leri PHP'nin Fiber'ı değil, Swoole'un C'de yazdığı kendi yapısı.
 * Farkı şu: bu istek beklerken aynı worker gelen başka HTTP isteklerine de bakabiliyor.
 */
#[AsTaggedItem('swoole-coroutine', priority: 40)]
final class SwooleCoroutineIo implements IoMethod
{
    public function describe(): string
    {
        return 'Coroutine::create() + WaitGroup. Beklerken worker başka isteklere de cevap verir.';
    }

    public function fetch(array $urls, Run $run): array
    {
        if (!extension_loaded('swoole') || Coroutine::getCid() < 0) {
            throw new Unsupported('Sadece Swoole sunucusunda, bir coroutine içindeyken çalışır.');
        }

        $results = [];
        $errors = [];
        $group = new WaitGroup();
        $ids = [];

        foreach ($urls as $i => $url) {
            $group->add();
            $run->begin("istek $i");
            $ids[] = Coroutine::create(function () use ($url, $i, &$results, &$errors, $group, $run) {
                // Coroutine içinde fırlayan hata dışarı çıkmaz, worker'ı düşürür. O yüzden burada yakalıyoruz.
                try {
                    $results[$i] = $this->get($url);
                    $run->end("istek $i");
                    $run->log("istek $i geldi (coroutine ".Coroutine::getCid().')');
                } catch (\Throwable $e) {
                    $errors[$i] = $e->getMessage();
                } finally {
                    $group->done();
                }
            });
        }
        $run->note('elimizdeki', 'int x '.count($ids).' (coroutine id: '.implode(', ', array_slice($ids, 0, 5)).'...)');
        $run->log(count($ids).' coroutine açıldı, WaitGroup bekliyor');

        $group->wait(); // bu coroutine uyur, worker boşta kalan zamanda başka iş görür

        if ($errors) {
            throw new \RuntimeException('Hata veren istekler: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
        ksort($results);

        return $results;
    }

    private function get(string $url): mixed
    {
        $parts = parse_url($url);
        $tls = $parts['scheme'] === 'https';

        $client = new Client($parts['host'], $parts['port'] ?? ($tls ? 443 : 80), $tls);
        $client->set(['timeout' => 30]);
        $client->setHeaders(['Host' => $parts['host']]);
        $client->get(($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''));

        try {
            // get() hata olunca false dönüyor, exception atmıyor. Kontrol etmezsek boş cevapla devam ederiz.
            if ($client->statusCode < 200 || $client->statusCode >= 300) {
                throw new \RuntimeException("HTTP {$client->statusCode}, errCode {$client->errCode}");
            }

            return Body::parse($client->body);
        } finally {
            $client->close();
        }
    }
}
