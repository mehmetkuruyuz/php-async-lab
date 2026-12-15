<?php

namespace App\Controller;

use App\Lab\Usage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Hangi sunucudayız, worker ne kadar zamandır ayakta?
 * Static alanlar worker yaşadıkça yaşar: FPM'de her istek sıfırdan, worker modlarında birikir.
 */
final class ServerController extends AbstractController
{
    private static int $served = 0;
    private static ?float $bornAt = null;

    #[Route('/ping', methods: ['GET'])]
    public function ping(): JsonResponse
    {
        self::$bornAt ??= microtime(true);

        return $this->json([
            'server' => self::serverName(),
            'pid' => getmypid(),
            'tid' => Usage::threadId(),
            'served' => ++self::$served,
            'age_s' => round(microtime(true) - self::$bornAt, 1),
            'php_bytes' => memory_get_usage(),
            'rss_kb' => Usage::status('self')['VmRSS'] ?? null,
        ]);
    }

    #[Route('/api/server', methods: ['GET'])]
    public function server(): JsonResponse
    {
        return $this->json([
            'server' => self::serverName(),
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'zts' => (bool) PHP_ZTS,
            'cores' => (int) trim((string) shell_exec('nproc')),
            'extensions' => array_values(array_filter(['parallel', 'swoole', 'pcntl', 'posix', 'curl', 'Zend OPcache'], 'extension_loaded')),
        ]);
    }

    public static function serverName(): string
    {
        return $_SERVER['LAB_SERVER'] ?? $_ENV['LAB_SERVER'] ?? (getenv('LAB_SERVER') ?: 'bilinmiyor');
    }
}
