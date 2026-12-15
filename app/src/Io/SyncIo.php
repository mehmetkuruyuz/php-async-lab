<?php

namespace App\Io;

use App\Lab\Body;
use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsTaggedItem('sync', priority: 100)]
final readonly class SyncIo implements IoMethod
{
    public function __construct(private HttpClientInterface $http)
    {
    }

    public function describe(): string
    {
        return 'Sırayla. Biri bitmeden öbürü başlamaz, toplam süre beklemelerin toplamı.';
    }

    public function fetch(array $urls, Run $run): array
    {
        $results = [];

        foreach ($urls as $i => $url) {
            $run->begin("istek $i");
            $run->log("istek $i yola çıktı");

            // getContent() cevap gelene kadar bekler, bu sırada PHP başka hiçbir şey yapmaz
            $results[] = Body::parse($this->http->request('GET', $url)->getContent());

            $run->end("istek $i");
            $run->log("istek $i geldi");
        }

        return $results;
    }
}
