<?php
declare(strict_types=1);
namespace ParagonIE\PQCrypto;

if (!defined('ABSPATH')) exit;

interface SignatureInterface
{
    public function bytes(): string;
}
