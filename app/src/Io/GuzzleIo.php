<?php

namespace App\Io;

use App\Lab\Body;
use App\Lab\Run;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Guzzle: getAsync() bir Promise verir. Promise kendi kendine ilerlemez,
 * unwrap() / wait() çağrılınca curl_multi döngüsü dönmeye başlar.
 */
#[AsTaggedItem('guzzle', priority: 70)]
final class GuzzleIo implements IoMethod
{
    public function describe(): string
    {
        return 'getAsync() → Promise. then() ile ne yapılacağını söyle, unwrap() hepsini beklesin.';
    }

    public function fetch(array $urls, Run $run): array
    {
        $client = new Client(['timeout' => 30]);

        $promises = [];
        foreach ($urls as $i => $url) {
            $run->begin("istek $i");
            $promises[$i] = $client->getAsync($url)->then(function (ResponseInterface $response) use ($i, $run) {
                $run->end("istek $i");
                $run->log("istek $i geldi, then() çalıştı");

                return Body::parse((string) $response->getBody());
            });
        }
        $run->note('elimizdeki', get_debug_type($promises[0] ?? null).' x '.count($promises));
        $run->log(count($promises).' promise hazır, unwrap() çağrılıyor');

        // Biri hata verirse hepsi düşer. Gelenlerle devam etmek için Utils::settle().
        return Utils::unwrap($promises);
    }
}
