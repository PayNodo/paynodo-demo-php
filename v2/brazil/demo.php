<?php

declare(strict_types=1);

use PayNodo\Demo\PayNodoClient;

require __DIR__ . '/src/PayNodoClient.php';

$rootDir = __DIR__;

PayNodoClient::loadDotEnv($rootDir . '/.env');

$command = $argv[1] ?? 'sign-payin';
$merchantId = getenv('PAYNODO_MERCHANT_ID') ?: 'replace_with_merchant_id';
$merchantSecret = getenv('PAYNODO_MERCHANT_SECRET') ?: 'replace_with_merchant_secret';

$payIn = payin_payload($merchantId);
$payOut = payout_payload($merchantId);
$status = status_payload();
$balance = balance_payload();

if ($command === 'verify-callback') {
    $publicKey = PayNodoClient::readPem(
        getenv('PAYNODO_PLATFORM_PUBLIC_KEY_PEM')
        ?: getenv('PAYNODO_PLATFORM_PUBLIC_KEY_PATH')
        ?: $rootDir . '/paynodo-public-key.pem'
    );
    print_json([
        'valid' => PayNodoClient::verifyCallback(
            required_env('PAYNODO_CALLBACK_BODY'),
            required_env('PAYNODO_CALLBACK_TIMESTAMP'),
            required_env('PAYNODO_CALLBACK_SIGNATURE'),
            $publicKey,
        ),
    ]);
    exit(0);
}

$privateKey = PayNodoClient::readPem(
    getenv('PAYNODO_PRIVATE_KEY_PEM')
    ?: getenv('PAYNODO_PRIVATE_KEY_PATH')
    ?: $rootDir . '/merchant-private-key.pem'
);

if ($command === 'sign-payin') {
    $timestamp = getenv('PAYNODO_TIMESTAMP') ?: gmdate('Y-m-d\TH:i:s\Z');
    print_json(PayNodoClient::signedHeaders($merchantId, $timestamp, $merchantSecret, $payIn, $privateKey));
    exit(0);
}

$client = new PayNodoClient(
    merchantId: $merchantId,
    merchantSecret: $merchantSecret,
    privateKeyPem: $privateKey,
    baseUrl: getenv('PAYNODO_BASE_URL') ?: 'https://sandbox-api.paynodo.com',
);

if ($command === 'payin') {
    print_json($client->createPayIn($payIn));
} elseif ($command === 'payout') {
    print_json($client->createPayOut($payOut));
} elseif ($command === 'status') {
    print_json($client->inquiryStatus($status));
} elseif ($command === 'balance') {
    print_json($client->inquiryBalance($balance));
} elseif ($command === 'methods') {
    print_json($client->paymentMethods());
} else {
    fwrite(STDERR, "Unknown command. Use one of: sign-payin, verify-callback, payin, payout, status, balance, methods\n");
    exit(1);
}

function print_json(mixed $value): void
{
    echo json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}

function payin_payload(string $merchantId): array
{
    return [
        'orderNo' => getenv('PAYNODO_PAYIN_ORDER_NO') ?: 'ORDPI2026000001',
        'purpose' => getenv('PAYNODO_PAYIN_PURPOSE') ?: 'customer payment',
        'merchant' => [
            'merchantId' => $merchantId,
            'merchantName' => getenv('PAYNODO_MERCHANT_NAME') ?: 'Integrated Merchant',
        ],
        'money' => [
            'currency' => 'BRL',
            'amount' => (int) (getenv('PAYNODO_PAYIN_AMOUNT') ?: '12000'),
        ],
        'payer' => [
            'pixAccount' => getenv('PAYNODO_PAYER_PIX_ACCOUNT') ?: '48982488880',
        ],
        'paymentMethod' => getenv('PAYNODO_PAYIN_METHOD') ?: 'PIX',
        'expiryPeriod' => (int) (getenv('PAYNODO_EXPIRY_PERIOD') ?: '3600'),
        'redirectUrl' => getenv('PAYNODO_REDIRECT_URL') ?: 'https://merchant.example/return',
        'callbackUrl' => getenv('PAYNODO_CALLBACK_URL') ?: 'https://merchant.example/webhooks/paynodo',
    ];
}

function payout_payload(string $merchantId): array
{
    return [
        'additionalParam' => new stdClass(),
        'cashAccount' => getenv('PAYNODO_PAYOUT_CASH_ACCOUNT') ?: '12532481501',
        'receiver' => [
            'taxNumber' => getenv('PAYNODO_RECEIVER_TAX_NUMBER') ?: '12345678909',
            'accountName' => getenv('PAYNODO_RECEIVER_NAME') ?: 'Betty',
        ],
        'merchant' => [
            'merchantId' => $merchantId,
        ],
        'money' => [
            'amount' => (int) (getenv('PAYNODO_PAYOUT_AMOUNT') ?: '10000'),
            'currency' => 'BRL',
        ],
        'orderNo' => getenv('PAYNODO_PAYOUT_ORDER_NO') ?: 'ORDPO2026000001',
        'paymentMethod' => getenv('PAYNODO_PAYOUT_METHOD') ?: 'CPF',
        'purpose' => getenv('PAYNODO_PAYOUT_PURPOSE') ?: 'Purpose For Disbursement from API',
        'callbackUrl' => getenv('PAYNODO_CALLBACK_URL') ?: 'https://merchant.example/webhooks/paynodo',
    ];
}

function status_payload(): array
{
    return [
        'tradeType' => (int) (getenv('PAYNODO_STATUS_TRADE_TYPE') ?: '1'),
        'orderNo' => getenv('PAYNODO_STATUS_ORDER_NO') ?: (getenv('PAYNODO_PAYIN_ORDER_NO') ?: 'ORDPI2026000001'),
    ];
}

function balance_payload(): array
{
    return [
        'accountNo' => getenv('PAYNODO_ACCOUNT_NO') ?: 'YOUR_ACCOUNT_NO',
        'balanceTypes' => ['BALANCE'],
    ];
}

function required_env(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException($name . ' is required');
    }
    return $value;
}
