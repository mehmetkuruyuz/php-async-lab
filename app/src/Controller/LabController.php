<?php

namespace App\Controller;

use App\Cpu\CpuMethod;
use App\Idle\IdleMethod;
use App\Io\IoMethod;
use App\Lab\Run;
use App\Lab\Unsupported;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Üç senaryo, her birinde bir sürü yöntem. Hepsi aynı kalıptan geçiyor:
 * yöntemi bul → Run aç → çalıştır → çıktı + ölçümleri dön.
 */
#[Route('/api')]
final class LabController extends AbstractController
{
    public function __construct(
        #[AutowireLocator('app.io_method')] private readonly ServiceLocator $ioMethods,
        #[AutowireLocator('app.idle_method')] private readonly ServiceLocator $idleMethods,
        #[AutowireLocator('app.cpu_method')] private readonly ServiceLocator $cpuMethods,
        private readonly string $slowApiUrl,
        private readonly string $externalUrl,
    ) {
    }

    // Panel bunu bir kez çeker: senaryolar, yöntemler, açıklamaları ve kaynak kodları
    #[Route('/methods', methods: ['GET'])]
    public function methods(): JsonResponse
    {
        $list = fn (ServiceLocator $locator) => array_map(function (string $key) use ($locator) {
            $method = $locator->get($key);
            $file = (new \ReflectionClass($method))->getFileName();

            return [
                'key' => $key,
                'description' => $method->describe(),
                'file' => 'src/'.substr($file, strpos($file, '/src/') + 5),
                'source' => file_get_contents($file),
            ];
        }, array_keys($locator->getProvidedServices()));

        return $this->pretty([
            'io' => $list($this->ioMethods),
            'idle' => $list($this->idleMethods),
            'cpu' => $list($this->cpuMethods),
            'external_target' => $this->externalUrl !== '' ? $this->externalUrl : null,
        ]);
    }

    #[Route('/io/{method}', methods: ['GET'])]
    public function io(
        string $method,
        #[MapQueryParameter] int $requests = 5,
        #[MapQueryParameter] int $ms = 500,
        #[MapQueryParameter] string $target = 'local',
    ): JsonResponse {
        $requests = max(1, min(50, $requests));
        $ms = max(0, min(5000, $ms));

        if ($target === 'external') {
            if ($this->externalUrl === '') {
                return $this->pretty(['error' => 'EXTERNAL_URL tanımlı değil, .env.local dosyasına ekleyin.'], 400);
            }
            $urls = array_map(fn (int $i) => $this->externalUrl.'?id='.$i, range(0, $requests - 1));
        } else {
            $urls = array_map(fn (int $i) => sprintf('%s/?id=%d&ms=%d', $this->slowApiUrl, $i, $ms), range(0, $requests - 1));
        }

        return $this->execute('io', $method, $this->ioMethods, compact('requests', 'ms', 'target'),
            // array_values: amphp ve Guzzle anahtarları koruyor, JSON'da nesne yerine liste görünsün
            fn (IoMethod $io, Run $run) => array_values($io->fetch($urls, $run)),
        );
    }

    #[Route('/idle/{method}', methods: ['GET'])]
    public function idle(
        string $method,
        #[MapQueryParameter] int $tasks = 1000,
        #[MapQueryParameter] int $ms = 300,
    ): JsonResponse {
        $ms = max(50, min(5000, $ms));

        return $this->execute('idle', $method, $this->idleMethods, compact('tasks', 'ms'),
            function (IdleMethod $idle, Run $run) use ($tasks, $ms) {
                $tasks = max(1, min($idle->maxTasks(), $tasks));
                $run->note('görev', $tasks);

                return ['finished' => $idle->hold($tasks, $ms, $run), 'tasks' => $tasks];
            },
        );
    }

    #[Route('/cpu/{method}', methods: ['GET'])]
    public function cpu(
        string $method,
        #[MapQueryParameter] int $limit = 2_000_000,
        #[MapQueryParameter] int $workers = 4,
    ): JsonResponse {
        $limit = max(1000, min(20_000_000, $limit));
        $workers = max(1, min(16, $workers));

        return $this->execute('cpu', $method, $this->cpuMethods, compact('limit', 'workers'),
            function (CpuMethod $cpu, Run $run) use ($limit, $workers) {
                $slices = $cpu->count($limit, $workers, $run);

                // İşçilerin kendi saatleri ana çizelgeye oturuyor, kurulum maliyeti de böyle görünüyor
                foreach ($slices as $slice) {
                    if ($slice['pid'] !== getmypid()) {
                        $run->addWorkerCpu($slice['cpu_ms']);
                    }
                    $run->addSpan('işçi '.$slice['worker'], $slice['from_ns'], $slice['to_ns'], [
                        'pid' => $slice['pid'],
                        'tid' => $slice['tid'],
                        'cpu_ms' => $slice['cpu_ms'],
                    ]);
                }

                return [
                    'primes' => array_sum(array_column($slices, 'primes')),
                    'workers' => array_map(fn (array $s) => array_diff_key($s, ['from_ns' => 1, 'to_ns' => 1]), $slices),
                ];
            },
        );
    }

    private function execute(string $scenario, string $key, ServiceLocator $methods, array $params, \Closure $work): JsonResponse
    {
        if (!$methods->has($key)) {
            return $this->pretty(['error' => "Bilinmeyen yöntem: $key", 'methods' => array_keys($methods->getProvidedServices())], 404);
        }

        $method = $methods->get($key); // servisi Run'dan önce kur ki açılışı ölçüme girmesin
        $run = new Run();
        $status = 200;
        $output = $error = null;

        try {
            $output = $work($method, $run);
        } catch (Unsupported $e) {
            [$status, $error] = [501, $e->getMessage()];
        } catch (\Throwable $e) {
            [$status, $error] = [500, $e::class.': '.$e->getMessage()];
        }

        return $this->pretty([
            'scenario' => $scenario,
            'method' => $key,
            'server' => ServerController::serverName(),
            'pid' => getmypid(),
            'params' => $params,
            'status' => $status,
            'error' => $error,
            'output' => $output,
            'report' => $run->report(),
        ], $status);
    }

    private function pretty(array $data, int $status = 200): JsonResponse
    {
        return (new JsonResponse($data, $status))
            ->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
