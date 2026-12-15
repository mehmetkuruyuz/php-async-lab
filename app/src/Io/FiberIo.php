<?php

namespace App\Io;

use App\Lab\Body;
use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Kütüphane yok: Fiber + stream_select. amphp ve ReactPHP'nin içinde olan şeyin en çıplak hali.
 *
 * Her istek kendi fiber'ında çalışır. Soketi beklemesi gerekince Fiber::suspend() ile
 * "şu soketi okumak istiyorum" der ve kenara çekilir. Döngü bekleyen bütün soketleri tek bir
 * stream_select()'e verir, hangisi hazırsa sadece onun fiber'ını uyandırır.
 */
#[AsTaggedItem('fiber', priority: 95)]
final class FiberIo implements IoMethod
{
    public function describe(): string
    {
        return 'Elle yazılmış event loop: Fiber::suspend() ile kenara çekil, stream_select() hazır olanı uyandırsın.';
    }

    public function fetch(array $urls, Run $run): array
    {
        $fibers = [];
        $waiting = [];  // istek no => ['read'|'write', soket]
        $results = [];

        $step = function (int $i, \Closure $continue) use (&$fibers, &$waiting, &$results, $run): void {
            $wants = $continue();

            if ($fibers[$i]->isTerminated()) {
                $results[$i] = $fibers[$i]->getReturn();
                unset($waiting[$i]);
                $run->end("istek $i");
                $run->log("istek $i bitti, fiber kapandı");
            } else {
                $waiting[$i] = $wants;
            }
        };

        foreach ($urls as $i => $url) {
            $fibers[$i] = new \Fiber(fn () => $this->get($url));
            $run->begin("istek $i");
            $step($i, fn () => $fibers[$i]->start());
        }
        $run->note('elimizdeki', \Fiber::class.' x '.count($fibers));
        $run->log(count($waiting).' fiber soket bekliyor, döngü başlıyor');

        $rounds = 0;
        while ($waiting) {
            $read = $write = [];
            foreach ($waiting as $i => [$mode, $socket]) {
                $mode === 'read' ? $read[$i] = $socket : $write[$i] = $socket;
            }
            $except = null;

            // Process burada uyur. CPU harcamaz, soketlerden biri hazır olunca kalkar.
            if (stream_select($read, $write, $except, 30) === false) {
                throw new \RuntimeException('stream_select hata verdi');
            }
            $rounds++;

            // stream_select dizi anahtarlarını koruyor, hangi fiber'ın soketi olduğunu biliyoruz
            foreach (array_keys($read + $write) as $i) {
                $step($i, fn () => $fibers[$i]->resume());
            }
        }

        $run->note('stream_select çağrısı', $rounds);
        ksort($results);

        return $results;
    }

    // Fiber'ın içinde çalışır. Senkron kod gibi okunur, beklerken kontrolü bırakır.
    private function get(string $url): mixed
    {
        $parts = parse_url($url);
        $tls = $parts['scheme'] === 'https';
        $host = $parts['host'];
        $port = $parts['port'] ?? ($tls ? 443 : 80);
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        // DNS çözümlemesi hâlâ bloklar. Bağlantı ise arka planda kurulur.
        $socket = stream_socket_client(
            "tcp://$host:$port", $errno, $error, 10,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            stream_context_create(['ssl' => ['peer_name' => $host]]),
        ) ?: throw new \RuntimeException("Bağlanamadı: $error");
        stream_set_blocking($socket, false);

        \Fiber::suspend(['write', $socket]); // yazılabilir olduysa bağlantı kurulmuştur

        if ($tls) {
            while (($ok = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) === 0) {
                \Fiber::suspend(['read', $socket]);
            }
            $ok ?: throw new \RuntimeException("TLS kurulamadı: $host");
        }

        // HTTP/1.0: sunucu chunked göndermez, bağlantıyı kapatınca cevap bitmiştir
        fwrite($socket, "GET $path HTTP/1.0\r\nHost: $host\r\nConnection: close\r\n\r\n");

        $response = '';
        while (true) {
            \Fiber::suspend(['read', $socket]);
            $chunk = fread($socket, 8192);
            if ($chunk === '' || $chunk === false) {
                if (feof($socket)) {
                    break;
                }
                continue; // TLS kaydı yarım geldi, biraz daha bekle
            }
            $response .= $chunk;
        }
        fclose($socket);

        return Body::parse(explode("\r\n\r\n", $response, 2)[1] ?? '');
    }
}
