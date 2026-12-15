<?php

namespace App\Io;

use App\Lab\Body;
use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Yine kütüphane yok ama Fiber de yok: işi curl'ün kendi çoklayıcısı yapıyor.
 * Guzzle ve Symfony HttpClient'ın altında da bu var.
 */
#[AsTaggedItem('curl-multi', priority: 90)]
final class CurlMultiIo implements IoMethod
{
    public function describe(): string
    {
        return 'Düz curl_multi_*: beklemeyi C tarafında curl yapıyor, PHP sadece "bitti mi" diye soruyor.';
    }

    public function fetch(array $urls, Run $run): array
    {
        $multi = curl_multi_init();
        $handles = [];

        foreach ($urls as $i => $url) {
            $handle = curl_init($url);
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
            curl_multi_add_handle($multi, $handle);
            $handles[$i] = $handle;
            $run->begin("istek $i");
        }
        $run->note('elimizdeki', get_debug_type($multi).' + '.count($handles).' '.get_debug_type($handles[0] ?? null));
        $run->log(count($handles).' istek curl_multi\'ye eklendi');

        $results = [];
        $rounds = 0;
        do {
            $status = curl_multi_exec($multi, $active);
            if ($active) {
                curl_multi_select($multi, 1.0); // bir soket hareketlenene kadar uyu
                $rounds++;
            }

            while ($info = curl_multi_info_read($multi)) {
                $i = array_search($info['handle'], $handles, true);
                $results[$i] = Body::parse(curl_multi_getcontent($info['handle']));
                $run->end("istek $i");
                $run->log("istek $i geldi");
                curl_multi_remove_handle($multi, $info['handle']);
            }
        } while ($active && $status === CURLM_OK);

        curl_multi_close($multi);
        $run->note('curl_multi_select çağrısı', $rounds);
        ksort($results);

        return $results;
    }
}
