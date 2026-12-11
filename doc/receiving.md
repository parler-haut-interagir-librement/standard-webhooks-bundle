# Receiving

A controller argument typed `Phil\StandardWebhooks\VerifiedWebhook` is the request's delivery, verified by the
configured `WebhookReceiver` before the controller runs: the timestamp against the tolerance, a signature under the
keys — reloaded once before refusing —, the audience.

| The delivery | The answer, before the controller |
|---|---|
| A body larger than `max_body_bytes`, 1 MiB by default | `413` |
| Malformed: a header missing or unreadable | `400` |
| Refused: stale, signed by no trusted key, for another audience | `401`, with the reason in `X-Rejection-Reason`: `timestamp_outside_tolerance`, `no_valid_signature`, `audience_mismatch` |

The body is bounded before it is read whole or hashed: a `Content-Length` above the limit is answered `413` before a
byte is read, and a body that turns out longer is answered `413` once the byte past the limit is read. A sender, signed
or not, cannot make the endpoint hold or hash more than the limit. Raise `max_body_bytes` only for a sender whose
events are larger; Standard Webhooks advises small payloads that name what changed.

With phil/rate-limit-bundle installed and its channel of abuse on, each of these refusals is also reported there:
`standard_webhooks.too_large`, `standard_webhooks.malformed`, and `standard_webhooks.rejected` with its `reason`. The
channel names the sender by its anonymized network and logs one line per client and route each window, so that an
endpoint flooded with forged deliveries raises one alert
([phil/rate-limit-bundle](https://github.com/parler-haut-interagir-librement/rate-limit-bundle/blob/main/doc/abuse.md)).

The controller then claims the id, processes the event and answers `2xx`, in one transaction: a retry of a
delivery already processed finds its id claimed, and is acknowledged without being processed twice.

```php
use Doctrine\DBAL\Connection;
use Phil\StandardWebhooks\{ProcessedWebhookRepository, VerifiedWebhook};
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class InvoiceWebhookController
{
    public function __construct(
        private ProcessedWebhookRepository $processed,
        private Connection $connection,
        private ClockInterface $clock,
        private Invoices $invoices,
    ) {}

    #[Route('/webhooks', methods: ['POST'])]
    public function __invoke(VerifiedWebhook $webhook): Response
    {
        $envelope = $webhook->envelope();

        if ('invoice.paid' !== $envelope->type) {
            return new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY);  // permanent: never 2xx
        }

        $this->connection->transactional(function () use ($webhook, $envelope): void {
            if ($this->processed->claim($webhook->id, $this->clock->now())) {
                $this->invoices->markPaid($envelope->data['id']);
            }
        });

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
```

An application with several senders, each with its own keys, builds a `WebhookReceiver` per sender and calls it
from its controllers; the library's receiving (`doc/receiving.md` of `phil/standard-webhooks`) describes the order of
operations and every refusal. Each sender claims its ids under its own receiver, so that one sender that sends the id
of another's event first cannot have that event ignored:

```php
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\DbalProcessedWebhooks;

// The configured receiver claims under `receiver`; another sender under a name of its own.
$partner = $this->processed->forReceiver('partner');   // $this->processed: DbalProcessedWebhooks

if ($partner->claim($webhook->id, $this->clock->now())) {
    // process the partner's event
}
```

Bound the body of those endpoints too, before the receiver hashes it: read it with a limit, as the resolver does.

## From a Symfony 8.2 sender

An application that sends through Symfony's Webhook component without this bundle signs per Standard Webhooks at its
`signature_format: standard`, and its deliveries verify here:

- its `routing` secret is the receiver's verification key: a `whsec_` key is the same on both sides; any other secret
  is used as raw bytes by the sender, so the receiver trusts `whsec_` followed by those bytes in base64;
- its body is the event's payload, with the event's name added under `type`. The payload is at the root of the body,
  not under `data`: `$webhook->envelope()->data` is empty unless the sender's payload has a `data` key of its own, so
  decode `$webhook->rawBody` to read the payload's other keys. A root `timestamp`, `data` or `audience` of another type
  than the envelope's makes the envelope unreadable.

An unreadable envelope is answered `400` before the controller when an `audience` is configured, since the receiver
reads it to check the audience; otherwise `$webhook->envelope()` throws `InvalidWebhookValue` in the controller.

At `legacy`, the sender's default, the body has no `type` and the signature is not a Standard Webhooks one: the
delivery is refused as `no_valid_signature` (`401`). At `transitional`, the sender adds a legacy signature and a
`Webhook-Event` header to the standard body; this receiver verifies the timestamped `v1` signature only, and reads the
type from the body. Keep a sender at `transitional` only for a migration: its legacy signature carries no timestamp,
and a receiver that still accepts it can be sent the same delivery again.
