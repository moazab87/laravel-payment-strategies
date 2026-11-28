# Laravel Payment Strategies

A Laravel API that uses the Strategy pattern to run one payment workflow through two fictional providers, Moonstamp and Paperorbit. The demo covers provider selection, normalized payment states, signed webhooks, and duplicate delivery handling.

## Features

- Select either of two in-process mock providers for payment initiation and inquiry.
- Verify signed webhooks and record each accepted event once per provider.

## Setup

Use PHP 8.4.1 or later, Composer, and PDO SQLite.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
```

For the webhook examples, generate two disposable signing values before starting the server. Run the server in the background of the same shell so the signing commands can read those values. For initiation and inquiry alone, run the server without setting them.

```bash
export MOONSTAMP_WEBHOOK_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export PAPERORBIT_WEBHOOK_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
php artisan serve --host=127.0.0.1 --no-reload &
```

## Architecture

```mermaid
flowchart LR
    HTTP[Payment controller] --> Service[Payment service]
    Service --> Resolver[Gateway resolver]
    Service --> Verify[Webhook signature verifier]
    Service --> DB[(SQLite)]
    Resolver --> Moonstamp[Moonstamp strategy]
    Resolver --> Paperorbit[Paperorbit strategy]
```

The Laravel container binds the resolver interface to a registry of `PaymentGatewayInterface` implementations. The service depends on the resolver abstraction and works with normalized gateway results. Each strategy owns its provider name, raw status vocabulary, and webhook field mapping. Add a strategy by implementing the interface and registering it in `PaymentServiceProvider`.

| Gateway method | Contract |
| --- | --- |
| `name()` | Returns the provider slug. |
| `initiate(operationId, amountMinor, currency, scenario)` | Returns a stable provider reference and normalized status, or throws a gateway error. |
| `inquire(reference, scenario)` | Returns a normalized status for the provider reference. |
| `parseWebhook(payload)` | Validates provider fields and returns event ID, provider reference, and normalized status. Receives a decoded body after signature verification. |

| Status | Moonstamp | Paperorbit |
| --- | --- | --- |
| `pending` | `queued` | `OPEN` |
| `succeeded` | `settled` | `CLEARED` |
| `failed` | `declined` | `REJECTED` |

A pending payment can succeed or fail. Success and failure are terminal. Observing the current state again succeeds without adding a history entry. A conflicting observation returns `409 invalid_transition`.

## Example API requests

Create a mock payment in USD minor units. The default `approve` scenario starts pending and succeeds on inquiry. `decline` records a failed payment and `hold` stays pending on inquiry. `timeout`, `unavailable`, and `malformed` simulate initiation errors (`504`, `502`, and `502` respectively).

```bash
curl -i http://127.0.0.1:8000/api/payments \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: demo-payment-1' \
  -d '{"provider":"moonstamp","amount_minor":1250,"currency":"USD"}'

# Replace PAYMENT_ID with data.id from the creation response.
curl -i -X POST http://127.0.0.1:8000/api/payments/PAYMENT_ID/inquire
```

Initiation returns `201`. A retry with the same key and intent returns `200` and the same payment's current representation. Reuse with different intent returns `409`. A failed initiation leaves the key reusable. Inquiry uses POST because a fresh observation can update the payment.

## Signed mock webhooks

For each example, create a distinct payment for the named provider with scenario `hold`, save its `data.provider_reference`, and substitute it in the corresponding body. Sign with the same local value the server uses. Send the exact bytes that were signed.

```bash
body='{"event":"moon-event-1","reference":"MOONSTAMP_REFERENCE","state":"settled"}'
signature=$(printf '%s' "$body" | php -r 'echo hash_hmac("sha256", stream_get_contents(STDIN), getenv("MOONSTAMP_WEBHOOK_SECRET"));')
curl -i http://127.0.0.1:8000/api/webhooks/moonstamp \
  -H 'Content-Type: application/json' -H "X-Mock-Signature: $signature" \
  --data-binary "$body"

body='{"notice_id":"paper-event-1","payment_ref":"PAPERORBIT_REFERENCE","result":"REJECTED"}'
signature=$(printf '%s' "$body" | php -r 'echo hash_hmac("sha256", stream_get_contents(STDIN), getenv("PAPERORBIT_WEBHOOK_SECRET"));')
curl -i http://127.0.0.1:8000/api/webhooks/paperorbit \
  -H 'Content-Type: application/json' -H "X-Mock-Signature: $signature" \
  --data-binary "$body"
```

The first valid delivery returns `200` with `data.duplicate: false`. An identical redelivery returns `data.duplicate: true`. A correctly signed body with the same provider and event ID but different bytes returns `409`. Invalid signatures return `401`, missing signing configuration returns `503`, and malformed signed payloads return `422`.

## Persistence, security, and limitations

- `payments` stores the current state and a unique initiation key hash. `payment_transitions` records the initial status and subsequent changes. `webhook_events` stores provider-scoped event IDs and body hashes.
- SQLite begins write transactions in immediate mode. The initiation record and history commit together. A webhook receipt, status change, and history also commit together. A rolled-back receipt can be retried.
- HMAC-SHA256 signs the raw body. Verification uses a provider-specific key and `hash_equals`. The demo keeps signing values, raw bodies, and signatures out of the payment tables. The environment template leaves signing values blank.
- The demo uses one currency, global initiation keys, indefinite event retention, and localhost routes without auth. It has no timestamp-based webhook freshness check. SQLite serializes writers. These strategies simulate transport errors, and the transaction boundary is suitable for in-process fixtures only. A real network integration would need a separate reconciliation and retry design.

## Tests

```bash
composer test
```

The suite uses in-memory SQLite and exercises the HTTP routes, both strategies, status normalization, signed delivery and replay, timeouts and malformed fixtures, illegal transitions, and transaction rollback.
