<?php

namespace App\Io;

use App\Lab\Body;
use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Symfony projesinde ilk bakılacak yer, ek paket yok.
 * request() beklemez, isteği yola çıkarır. Bekleme ancak içeriğe dokunduğumuzda başlar.
 */
#[AsTaggedItem('symfony-http-client', priority: 80)]
final readonly class SymfonyHttpClientIo implements IoMethod
{
    public function __construct(private HttpClientInterface $http)
    {
    }

    public function describe(): string
    {
        return 'request() hemen döner, stream() hangi cevap gelirse onu verir. Arkada curl_multi.';
    }

    public function fetch(array $urls, Run $run): array
    {
        $responses = [];
        foreach ($urls as $i => $url) {
            $responses[] = $this->http->request('GET', $url, ['user_data' => $i]);
            $run->begin("istek $i");
        }
        $run->note('elimizdeki', get_debug_type($responses[0] ?? null).' x '.count($responses));
        $run->log(count($responses).' istek yolda, henüz hiçbirini beklemedik');

        $results = [];
        foreach ($this->http->stream($responses) as $response => $chunk) {
            if ($chunk->isLast()) {
                $i = $response->getInfo('user_data');
                $results[$i] = Body::parse($response->getContent());
                $run->end("istek $i");
                $run->log("istek $i geldi");
            }
        }
        ksort($results); // geliş sırası rastgele

        return $results;
    }
}
