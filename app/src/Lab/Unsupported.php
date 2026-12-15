<?php

namespace App\Lab;

/**
 * Yöntem bu sunucuda çalışamıyorsa fırlatılır, cevap 501 olur.
 */
final class Unsupported extends \RuntimeException
{
}
