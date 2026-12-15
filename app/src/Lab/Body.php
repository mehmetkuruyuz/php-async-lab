<?php

namespace App\Lab;

final class Body
{
    // JSON ise diziye çevir, değilse ilk 300 karakteri göster (webhook.site düz metin dönebiliyor).
    public static function parse(string $raw): mixed
    {
        $data = json_decode($raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $data : mb_substr($raw, 0, 300);
    }
}
