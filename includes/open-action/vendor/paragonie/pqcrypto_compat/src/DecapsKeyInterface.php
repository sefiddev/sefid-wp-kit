<?php
declare(strict_types=1);
namespace ParagonIE\PQCrypto;

if (!defined('ABSPATH')) exit;

interface DecapsKeyInterface
{
    public function bytes(): string;

    public function decapsulate(string $ciphertext): string;
}
