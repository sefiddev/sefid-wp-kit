<?php
declare(strict_types=1);
namespace ParagonIE\PQCrypto;

if (!defined('ABSPATH')) exit;

interface VerificationKeyInterface
{
    public function bytes(): string;
    public function verify(SignatureInterface $signature, string $message, string $ctx = ''): bool;
}
