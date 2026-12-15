<?php

namespace App\Io;

use App\Lab\Body;
use App\Lab\Run;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

use function React\Async\async;
use function React\Async\await;
use function React\Promise\all;

/**
 * ReactPHP: kendi event loop'u var. react/async bunun üstüne Fiber koyuyor,
 * await() fiber'ı durdurup loop'u çalıştırıyor. FiberIo'daki elle yazdığımız döngünün hazırı.
 */
#[AsTaggedItem('reactphp', priority: 60)]
final class ReactPhpIo implements IoMethod
{
    public function describe(): string
    {
        return 'async() fiber açar, await() o fiber\'ı durdurup ReactPHP event loop\'unu döndürür.';
    }

    public function fetch(array $urls, Run $run): array
    {
        $browser = new Browser();

        $promises = [];
        foreach ($urls as $i => $url) {
            $run->begin("istek $i");
            $promises[$i] = async(function () use ($browser, $url, $i, $run) {
                /** @var ResponseInterface $response */
                $response = await($browser->get($url)); // bu fiber durur, diğerleri devam eder
                $run->end("istek $i");
                $run->log("istek $i geldi, fiber kaldığı yerden devam etti");

                return Body::parse((string) $response->getBody());
            })();
        }
        $run->note('elimizdeki', get_debug_type($promises[0] ?? null).' x '.count($promises));
        $run->log(count($promises).' fiber başladı ve ilk await\'te durdu');

        return await(all($promises));
    }
}
