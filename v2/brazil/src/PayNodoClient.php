<?php

declare(strict_types=1);

namespace PayNodo\Demo;

use RuntimeException;
use stdClass;

final class PayNodoClient
{
    public function __construct(
        private readonly string $merchantId,
        private readonly string $merchantSecret,
        private readonly string $privateKeyPem,
        private readonly string $baseUrl = 'https://sandbox-api.paynodo.com',
        private readonly mixed $now = null,
    ) {
        if ($this->merchantId === '') {
            throw new RuntimeException('merchantId is required');
        }
        if ($this->merchantSecret === '') {
            throw new RuntimeException('merchantSecret is required');
        }
        if ($this->privateKeyPem === '') {
            throw new RuntimeException('privateKeyPem is required');
        }
    }

    public static function loadDotEnv(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $trimmed, 2);
            $key = trim($key);
            $value = trim($value, " \t\n\r\0\x0B\"'");
            if ($key !== '' && getenv($key) === false) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
    }

    public static function readPem(string $valueOrPath): string
    {
        if ($valueOrPath === '') {
            throw new RuntimeException('Missing PEM value or path');
        }

        if (str_contains($valueOrPath, '-----BEGIN')) {
            return str_replace('\\n', "\n", $valueOrPath);
        }

        $content = file_get_contents($valueOrPath);
        if ($content === false) {
            throw new RuntimeException('Unable to read PEM file: ' . $valueOrPath);
        }
        return $content;
    }

    public static function readJson(string $path): mixed
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException('Unable to read JSON file: ' . $path);
        }
        return json_decode($content, false, 512, JSON_THROW_ON_ERROR);
    }

    public static function minifyJson(mixed $payload): string
    {
        $value = is_string($payload)
            ? json_decode($payload, false, 512, JSON_THROW_ON_ERROR)
            : $payload;

        return json_encode($value ?? new stdClass(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function buildStringToSign(string $timestamp, string $merchantSecret, mixed $payload): string
    {
        return implode('|', [$timestamp, $merchantSecret, self::minifyJson($payload)]);
    }

    public static function signPayload(
        string $timestamp,
        string $merchantSecret,
        mixed $payload,
        string $privateKeyPem,
    ): array {
        $stringToSign = self::buildStringToSign($timestamp, $merchantSecret, $payload);
        $privateKey = openssl_pkey_get_private($privateKeyPem);
        if ($privateKey === false) {
            throw new RuntimeException('Invalid private key');
        }

        $ok = openssl_sign($stringToSign, $binarySignature, $privateKey, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            throw new RuntimeException('Unable to create RSA-SHA256 signature');
        }

        return [
            'signature' => base64_encode($binarySignature),
            'stringToSign' => $stringToSign,
            'body' => self::minifyJson($payload),
        ];
    }

    public static function signedHeaders(
        string $merchantId,
        string $timestamp,
        string $merchantSecret,
        mixed $payload,
        string $privateKeyPem,
    ): array {
        $signed = self::signPayload($timestamp, $merchantSecret, $payload, $privateKeyPem);
        return [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-PARTNER-ID' => $merchantId,
                'X-TIMESTAMP' => $timestamp,
                'X-SIGNATURE' => $signed['signature'],
            ],
            'body' => $signed['body'],
            'stringToSign' => $signed['stringToSign'],
        ];
    }

    public static function verifyCallback(
        string $rawBody,
        string $timestamp,
        string $signature,
        string $platformPublicKeyPem,
    ): bool {
        $publicKey = openssl_pkey_get_public($platformPublicKeyPem);
        if ($publicKey === false) {
            throw new RuntimeException('Invalid platform public key');
        }

        $stringToVerify = implode('|', [$timestamp, self::minifyJson($rawBody)]);
        return openssl_verify(
            $stringToVerify,
            base64_decode($signature, true),
            $publicKey,
            OPENSSL_ALGO_SHA256,
        ) === 1;
    }

    public function request(string $method, string $endpoint, mixed $payload = null): array
    {
        $method = strtoupper($method);
        $signaturePayload = $method === 'GET' ? new stdClass() : ($payload ?? new stdClass());
        $signed = self::signedHeaders(
            $this->merchantId,
            $this->currentTimestamp(),
            $this->merchantSecret,
            $signaturePayload,
            $this->privateKeyPem,
        );

        $headers = [];
        foreach ($signed['headers'] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $options = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => 30,
            ],
        ];

        if ($method !== 'GET') {
            $options['http']['content'] = $signed['body'];
        }

        $responseBody = file_get_contents(rtrim($this->baseUrl, '/') . $endpoint, false, stream_context_create($options));
        $headersFromResponse = $http_response_header ?? [];

        return [
            'status' => self::parseStatus($headersFromResponse),
            'headers' => self::parseHeaders($headersFromResponse),
            'data' => self::parseJsonOrText($responseBody === false ? '' : $responseBody),
        ];
    }

    public function createPayIn(mixed $payload): array
    {
        return $this->request('POST', '/v2.0/transaction/pay-in', $payload);
    }

    public function createPayOut(mixed $payload): array
    {
        return $this->request('POST', '/v2.0/disbursement/pay-out', $payload);
    }

    public function inquiryStatus(mixed $payload): array
    {
        return $this->request('POST', '/v2.0/inquiry-status', $payload);
    }

    public function inquiryBalance(mixed $payload): array
    {
        return $this->request('POST', '/v2.0/inquiry-balance', $payload);
    }

    public function paymentMethods(): array
    {
        return $this->request('GET', '/v2.0/payment-methods', new stdClass());
    }

    private function currentTimestamp(): string
    {
        if (is_callable($this->now)) {
            return (string) call_user_func($this->now);
        }
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    private static function parseStatus(array $headers): int
    {
        $first = $headers[0] ?? '';
        if (preg_match('/\s(\d{3})\s/', $first, $matches) === 1) {
            return (int) $matches[1];
        }
        return 0;
    }

    private static function parseHeaders(array $headers): array
    {
        $parsed = [];
        foreach ($headers as $header) {
            if (!str_contains($header, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $header, 2);
            $parsed[trim($name)] = trim($value);
        }
        return $parsed;
    }

    private static function parseJsonOrText(string $value): mixed
    {
        if ($value === '') {
            return null;
        }
        try {
            return json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $value;
        }
    }
}
