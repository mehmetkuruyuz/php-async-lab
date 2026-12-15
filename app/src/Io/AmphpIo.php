<?php

namespace App\Io;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use App\Lab\Body;
use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

use function Amp\async;
use function Amp\Future\await;

/**
 * AMPHP v3: Revolt event loop + Fiber. Promise yok, then() yok.
 * async() bir Future döner, içerideki kod düz senkron kod gibi yazılır.
 */
#[AsTaggedItem('amphp', priority: 50)]
final class AmphpIo implements IoMethod
{
    public function describe(): string
    {
        return 'async() → Future. İçeride düz kod yazılır, bekleme anında fiber kendiliğinden kenara çekilir.';
    }

    public function fetch(array $urls, Run $run): array
    {
        $client = HttpClientBuilder::buildDefault();

        $futures = [];
        foreach ($urls as $i => $url) {
            $run->begin("istek $i");
            $futures[$i] = async(function () use ($client, $url, $i, $run) {
                $request = new Request($url);
                $request->setTransferTimeout(30);
                $body = $client->request($request)->getBody()->buffer();
                $run->end("istek $i");
                $run->log("istek $i geldi");

                return Body::parse($body);
            });
        }
        $run->note('elimizdeki', get_debug_type($futures[0] ?? null).' x '.count($futures));
        $run->log(count($futures).' future oluştu, fiber\'lar henüz başlamadı');

        // Fiber'lar ancak biri beklemeye geçince (burada) çalışmaya başlar
        return await($futures);
    }
}
