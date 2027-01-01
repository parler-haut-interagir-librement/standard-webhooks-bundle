# Extension points

What an application implements, replaces, configures or relies on. The ports and their invariants are
`phil/standard-webhooks`'s.

## Ports

Each is an alias that the application points at a service of its own — see
[Configuration](configuration.md#keys-that-change).

| Port | Shipped | What the application's own does |
|---|---|---|
| `Phil\StandardWebhooks\VerificationKeyProvider` | `FixedKeys`, the configured `verification_keys` | Keys a sender publishes and rotates without a deployment: the receiver reloads them once before refusing a delivery; `keys()` never fetches |
| `Phil\StandardWebhooksBundle\Application\SigningKeySource`, named by `signing_key_source` | `SigningKeys`, the configured `signing_keys` | Reads the signing keys from a remote store — a secrets manager, a KMS, a vault —; asked at most once per `signing_key_lifetime` |
| `Phil\StandardWebhooks\ProcessedWebhookRepository` | `DbalProcessedWebhooks`, on `connection` | Keeps the processed ids elsewhere; `claim()` stays atomic within the processing transaction, so a delivery is processed once |

## Configuration

| Option | What it extends |
|---|---|
| `signing_keys` | The keys the application signs with, the first the current one; the others sign beside it during a rotation |
| `signing_key_source`, `signing_key_lifetime`, `signing_key_grace` | The service that reads the signing keys from a remote store, how long its keys are kept in memory, and how long past that they stand in for it when it fails |
| `signing_key_secret` | The secret of Symfony's vault that holds the signing keys, in place of a service of the application's own |
| `signing_key_ring` | The secret of phil/secrets-rotation-bundle whose key ring holds the signing keys, rotated by that bundle |
| `verification_keys` | The keys deliveries are verified with |
| `tolerance`, `audience` | How far a timestamp may be from the clock, and the receiver's name |
| `connection` | Where processed ids are kept; `null` for a store of the application's own |
| `processed_retention` | How long the processed ids are kept before the daily purge, at least twice the tolerance |
| `scheduler.schedules.phil_standard_webhooks` (the Scheduler's) | Stateful and the last missed run only by default; the application's own options, such as a `lock_factory`, win |
| `allow_private_networks`, `allow_plain_http` | Whether deliveries may go to private addresses and plain HTTP — for receivers the application itself trusts |
| `allowed_ports` | The ports deliveries may go to, 80 and 443 by default |
| `webhook_transport` | Whether the Webhook component's `webhook.transport` signs per Standard Webhooks, with `symfony/webhook` |
| `webhook.no_private_network` (the component's) | Enabled by the bundle with `webhook_transport` unless `allow_private_networks`; the application's own `allow_list`, `subnets` or `enabled` wins |

## Services

| Service | How an application relies on it |
|---|---|
| A controller argument typed `VerifiedWebhook` | The delivery, verified before the controller runs — see [Receiving](receiving.md) |
| `Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender` | Sends a signed delivery over `http_client`; public — see [Sending](sending.md) |
| `Phil\StandardWebhooks\WebhookReceiver` | Verifies a delivery the application reads itself; public |
| `webhook.transport`, with `webhook_transport: true` | The Webhook component's transport, signed and guarded by the bundle; its subscribers carry `StandardWebhooksRequestSigner::SUBSCRIBER_SECRET` — see [Sending](sending.md#through-the-webhook-component) |
