# PayNodo Brazil V2 PHP Demo

Backend-only PHP demo for PayNodo Brazil V2.

## Requirements

- PHP 8.1+
- `openssl` extension
- `json` extension

Composer is optional because the demo has no external dependencies.

## Setup

```shell
cp .env.example .env
```

Edit `.env` and replace sandbox values with the credentials from the merchant cabinet.
Save the merchant private key as `merchant-private-key.pem`, or set `PAYNODO_PRIVATE_KEY_PEM` directly in `.env`.

## Generate a signed PayIn preview

```shell
php demo.php sign-payin
```

## Send sandbox requests

```shell
php demo.php payin
php demo.php payout
php demo.php status
php demo.php balance
php demo.php methods
```

## Verify a callback signature

```shell
PAYNODO_CALLBACK_BODY='{"orderNo":"ORDPI2026000001","status":"SUCCESS"}' \
PAYNODO_CALLBACK_TIMESTAMP='2026-04-17T13:25:10.000Z' \
PAYNODO_CALLBACK_SIGNATURE='replace_with_callback_signature' \
php demo.php verify-callback
```

The private key and merchant secret must stay on the merchant backend.
