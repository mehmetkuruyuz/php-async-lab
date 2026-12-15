<?php

namespace App\Io;

use App\Lab\Run;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Aynı iş, farklı araçlar: verilen adreslere GET at, cevapları sırasıyla dön.
 * #[AsTaggedItem('...')] anahtarı /api/io/{method} adresindeki isim olur.
 */
#[AutoconfigureTag('app.io_method')]
interface IoMethod
{
    public function describe(): string;

    /**
     * @param list<string> $urls
     * @return list<mixed>
     */
    public function fetch(array $urls, Run $run): array;
}
