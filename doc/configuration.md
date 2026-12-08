# Configuration

```yaml
# config/packages/phil_standard_webhooks.yaml
phil_standard_webhooks:
    # The keys this application signs with: whsk_ (v1a) or whsec_ (v1). The first is the current one; during a
    # rotation, the others sign beside it, so that receivers that know only the old key keep accepting.
    signing_keys: ['%env(WEBHOOK_SIGNING_KEY)%']
    # The id of a service of the application's own, a SigningKeySource, that reads the signing keys from a remote
    # store in place of signing_keys. null, the default, signs with signing_keys.
    signing_key_source: null
    # How many seconds the keys of signing_key_source are kept in memory before the store is asked again. 300 when
    # left out.
    signing_key_lifetime: 300
    # The keys deliveries are verified with: whpk_ (v1a) or whsec_ (v1).
    verification_keys: ['%env(PARTNER_PUBLIC_KEY)%']
    # How many seconds a delivery's timestamp may be from the clock, either way. 300 when left out.
    tolerance: 300
    # This receiver's name: an envelope must give it as its "audience". null, the default, accepts any.
    audience: shop
    # The largest body of a delivery, in bytes, read before it is verified: a larger one is answered 413 unread.
    # 1048576 (1 MiB) when left out.
    max_body_bytes: 1048576
    # The name of the configured receiver, which keys its processed ids apart from those of the other receivers, one
    # per sender, that share the table. "default" when left out.
    receiver: default
    # The Doctrine connection that keeps the processed ids; null keeps them elsewhere. "default" when left out,
    # null without DoctrineBundle.
    connection: default
    # How long a processed id is kept, an ISO 8601 duration of at least twice the tolerance; with symfony/scheduler,
    # the daily schedule phil_standard_webhooks forgets the older ones. "P7D" when left out.
    processed_retention: P7D
    # Whether deliveries may go to a loopback, private, link-local or reserved address. false when left out.
    allow_private_networks: false
    # Whether deliveries may go to an http URL rather than https only. false when left out.
    allow_plain_http: false
    # Whether deliveries may go to localhost or under .localhost, with allow_private_networks. false when left out.
    allow_localhost: false
    # Whether the webhook.transport service of symfony/webhook signs per Standard Webhooks with signing_keys, and
    # sends where WebhookSender sends, under the same allow_* options; true also sets the component's
    # signature_format to standard and, without allow_private_networks, enables its no_private_network, unless the
    # application sets its own. false when left out.
    webhook_transport: false
```

Every key is optional: an application that only receives configures no signing key, one that only sends no
verification key. **Keys are read when first used**, not when the container is built, so that they can come from
environment variables; a key that cannot be read fails the first delivery that needs it. The verification keys are
read by the first request whose controller takes a `VerifiedWebhook` argument, and by no other: an unreadable one
answers that webhook endpoint with a server error, never another page of the application.

`audience` and `receiver` name different things: `audience` is this application, as the envelopes name it; `receiver`
is the configured receiver, the one sender its keys verify, under which its ids are claimed.

`allow_private_networks` and `allow_plain_http` guard the sender against server-side request forgery
([sending.md](sending.md#receiver-urls-given-by-others)). Turn them on only for receivers the application itself
trusts, such as a test kernel at `http://localhost` with `allow_localhost`. With `webhook_transport: true`, they
guard the deliveries of `webhook.transport` the same way, `allow_private_networks` through the component's own
`webhook.no_private_network`, whose `allow_list` the application may set
([sending.md](sending.md#through-the-webhook-component)).

| Refused at build time | Message |
|---|---|
| A key the bundle does not know | `Unrecognized option "…" under "phil_standard_webhooks"` |
| `audience: ''` | `The audience is a name, or null to accept any` |
| `tolerance: 0` | `Should be greater than or equal to 1` |
| `max_body_bytes: 0` | `Should be greater than or equal to 1` |
| `signing_key_source: ''` | `The signing_key_source is the id of a service, or null to sign with signing_keys` |
| `signing_key_lifetime: 0` | `Should be greater than or equal to 1` |
| `signing_key_source` beside `signing_keys` | `The signing keys come from signing_keys or from signing_key_source, not from both` |
| `receiver: 'shop partner'`, or longer than 64 bytes | `The receiver is a name of 1 to 64 letters, digits, "_", "." or "-"` |
| `processed_retention: PT5M` with `tolerance: 300` | `A retention of PT5M, 300 seconds, is shorter than twice the timestamp tolerance, 600 seconds` |
| `processed_retention: '7 days'` | `A retention is an ISO 8601 duration, such as "P7D"` |
| `webhook_transport: true` without `symfony/webhook` | `Signing the deliveries of webhook.transport needs symfony/webhook` |

## Generating keys

```bash
bin/console phil:standard-webhooks:generate-key        # v1a: whsk_… for the sender, whpk_… for the receivers
bin/console phil:standard-webhooks:generate-key v1     # v1: one whsec_… shared by the sender and one receiver
```

The command prints the keys once and keeps nothing: put the secret in the application's secret store.

## The services

| Service | What it is |
|---|---|
| `Phil\StandardWebhooks\WebhookReceiver` | Public; over `VerificationKeyProvider`, the tolerance and the audience |
| `Phil\StandardWebhooks\VerificationKeyProvider` | An alias of `Phil\StandardWebhooks\FixedKeys`, the configured keys |
| `Phil\StandardWebhooks\Signer`, `Phil\StandardWebhooks\Verifier` | The library's own |
| `Phil\StandardWebhooksBundle\Application\SigningKeys` | The configured signing keys |
| `Phil\StandardWebhooksBundle\Application\SigningKeySource` | An alias of `SigningKeys`, or of `CachedSigningKeySource` with `signing_key_source`; what the senders sign with |
| `Phil\StandardWebhooksBundle\Infrastructure\Keys\CachedSigningKeySource` | With `signing_key_source`; the application's source, asked once per `signing_key_lifetime` |
| `Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender` | Public; over the `http_client` service |
| `Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner` | With `webhook_transport: true`; decorates `webhook.signer` |
| `Phil\StandardWebhooksBundle\Infrastructure\Webhook\GuardedWebhookTransport` | With `webhook_transport: true`; decorates `webhook.transport`, inside the component's recording for tests |
| `webhook.http_client` | The component's own, with `webhook_transport: true` and without `allow_private_networks`, unless the application disables `webhook.no_private_network`; the transport's HTTP client in `NoPrivateNetworkHttpClient` |
| `Phil\StandardWebhooks\ProcessedWebhookRepository` | Public; an alias of `DbalProcessedWebhooks`, with a connection and the configured `receiver` |
| `Phil\StandardWebhooksBundle\Infrastructure\Scheduler\ProcessedWebhooksSchedule` | With a connection and `symfony/scheduler`; the schedule `phil_standard_webhooks` |
| `Phil\StandardWebhooksBundle\Infrastructure\Messenger\PurgeProcessedWebhooksHandler` | With the schedule; handles `PurgeProcessedWebhooks` |

## Keys that change

Configured keys are fixed. For keys published by a sender and fetched — a key document, a rotation without a
deployment —, write a `VerificationKeyProvider` and alias it: the receiver then uses it, and reloads it once before
refusing a delivery. The library's extension points (`doc/extension-points.md` of `phil/standard-webhooks`) show one.

```yaml
# config/services.yaml
services:
    App\Webhook\PublishedKeyProvider: ~
    Phil\StandardWebhooks\VerificationKeyProvider: '@App\Webhook\PublishedKeyProvider'
```

The same holds for `Phil\StandardWebhooks\ProcessedWebhookRepository`, to keep the processed ids elsewhere.

### Signing keys from a remote store

For signing keys kept in a secrets manager, a KMS or a vault, and rotated there without a deployment, write a
`Phil\StandardWebhooksBundle\Application\SigningKeySource` and name its service in `signing_key_source`, in place
of `signing_keys`. `WebhookSender` and, with `webhook_transport: true`, `webhook.transport` sign with what it returns,
the current key first.

```php
namespace App\Webhook;

use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;

final readonly class VaultSigningKeys implements SigningKeySource
{
    public function __construct(private VaultClient $vault)
    {
    }

    public function signingKeys(): SigningKeys
    {
        // The current key first, then those that still sign during a rotation.
        return SigningKeys::fromStrings($this->vault->read('webhooks/signing-keys'));
    }
}
```

```yaml
# config/packages/phil_standard_webhooks.yaml
phil_standard_webhooks:
    signing_key_source: App\Webhook\VaultSigningKeys
    signing_key_lifetime: 300
```

The bundle asks the source at most once per `signing_key_lifetime` seconds of each process, and keeps its keys **in
memory only**, never in a shared cache, where they would outlive the process. A rotation therefore reaches a running
worker within one lifetime: keep the old key signing beside the new one for at least that long. When the store
cannot answer, its exception reaches the caller of `WebhookSender::send()`, not as a `DeliveryFailed`, since no
receiver was asked; the delivery is not sent, the failure is not remembered, and the application retries on its own
schedule.
