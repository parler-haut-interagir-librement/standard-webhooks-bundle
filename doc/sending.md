# Sending

`WebhookSender::send()` makes one attempt of a delivery: the body signed with the configured signing keys at the
current time, sent as a JSON `POST` that follows no redirect and lasts ten seconds at most, whatever the
pace of the receiver.

```php
use Phil\StandardWebhooksBundle\Infrastructure\Http\{DeliveryFailed, WebhookSender};

$body = json_encode(['type' => 'invoice.paid', 'timestamp' => $now->format(DATE_RFC3339), 'data' => ['id' => 'inv_1'], 'audience' => 'shop'], JSON_THROW_ON_ERROR);

try {
    $id = $sender->send('https://shop.example/webhooks', $body);
} catch (DeliveryFailed $failed) {
    // $failed->id: retry later with it; $failed->status: the answer, null when there was none
    // $failed->retryable: whether to retry; $failed->retryAfter: the seconds to wait first, null when not asked
}
```

| Argument | What it is |
|---|---|
| `$url` | The receiver's endpoint |
| `$body` | The exact bytes signed and sent |
| `$id` | `null` for a new delivery, which gets `WebhookId::generate()`; **the first attempt's id for a retry**, so that the receiver's deduplication absorbs it |
| `$headers` | More headers; `Content-Type` replaces `application/json`, the three signature headers cannot be replaced |
| `$keys` | The receiver's own `SigningKeys`, in place of the common ones: see [Several receivers](#several-receivers) |

It returns the delivery's id; it throws `DeliveryFailed` when the receiver answers outside `2xx`, does not answer, or
has a URL the sender refuses, or when the store of the signing keys fails past their grace. `DeliveryFailed::$retryable`
says which: a `4xx` other than `408` and `429`, or a refused URL, is permanent, the same delivery fails the same way; a
`408`, a `429`, a `5xx`, no answer or unavailable keys are worth retrying, with the same id, on the application's
schedule — a Messenger retry strategy, an outbox and a scheduler —, within the receiver's deduplication window.

### The wait a receiver asks for

A receiver that limits its rate, or is down for a while, may say when to come back with `Retry-After`, as a number of
seconds or an HTTP date. `DeliveryFailed::$retryAfter` gives it in seconds for an answer worth retrying: do not retry
sooner. It is null when the header is absent or unreadable, or asks for no wait, and a day at most, so that a receiver
cannot park its deliveries in a queue for years. A date that does not exist, or whose day of the week is wrong, is
unreadable.

```php
$delay = max($schedule->delay($attempt), $failed->retryAfter ?? 0);
```

Each wait is logged as a `notice` on the `logger` service, when the application has one, with the delivery's id, the
status and the seconds; neither the receiver's URL nor the header as it was received is.

A receiver's URL often holds the receiver's own secret, in its path or its query, and the HTTP client writes the URL
into its transport errors. The message of a `DeliveryFailed` therefore shows each URL as `Phil\Url\ShownAddress` does,
by its origin alone — `https://hooks.example.com/…`, with the port when there is one, `/…` standing for what followed
—, on one line of at most 500 bytes, and the transport error is not its previous exception: `DeliveryFailed::$cause`
names its class. The failure, wherever it is logged or kept, never repeats the receiver's secret.

Two other places hold the whole URL. Symfony's HTTP client writes it at the `info` level, on the `http_client` channel,
at each request and each answer: leave that channel out of the handlers that keep the logs, those that write every line
once an error happens included. And with [`webhook.transport`](#through-the-webhook-component), a queued or failed
`SendWebhookMessage` carries the subscriber, URL included: who reads the queue, or the failure transport, reads it.

```yaml
# config/packages/monolog.yaml
when@prod:
    monolog:
        handlers:
            main:
                channels: ['!event', '!http_client']
```

## Receiver URLs given by others

A receiver's URL is usually registered by a third party — a subscriber, a partner shop. Posted to as given, it would
let that party make the application send requests inside its own network: to a cloud metadata endpoint
(`169.254.169.254`), to an internal service, with the status code or the transport error coming back as an answer.
The sender therefore:

- sends to `https` URLs only; another scheme is a `DeliveryFailed` that is not retryable, `the receiver's URL is not
  an https URL to a host name`. `allow_plain_http: true` accepts `http` too;
- reads the URL with phil/url, as a browser reads it, and sends it in its canonical form: a URL with a user name or a
  password, or whose host is an IP address — dotted, a single number such as `2130706433`, IPv6 — or a single name
  such as `metadata`, is refused the same way, before any request, whatever the configuration. Name a receiver of
  the internal network by a host name, `hooks.internal.example`. `localhost` and the names under `.localhost` are
  refused too unless `allow_localhost: true`, for a receiver of the development machine, which then also needs
  `allow_private_networks: true`;
- sends to ports 80 and 443 only, so that the URL cannot reach another service of a public host;
  `allowed_ports: [443, 8443]` replaces the list. Another port is refused the same way, `the receiver's URL names a port
  that is not allowed`. `localhost`, when allowed, keeps any port;
- wraps the HTTP client in Symfony's `NoPrivateNetworkHttpClient`, which refuses a host that resolves to a loopback,
  private, link-local or reserved address, before anything is sent: a `DeliveryFailed` without a status, whose
  message says the host `is blocked`. `allow_private_networks: true` removes the guard; it needs
  `symfony/http-client`, which the `http_client` service already brings.

Validate a URL when it is registered, too, and never relay a `DeliveryFailed` message to the party that registered
the URL: it names the status or the transport error, which is what an internal scan would read.

Without the `http_client` service (`framework.http_client`), `send()` throws a `LogicException`; without a signing
key, too. The signing keys may come from a remote store, or a secret of Symfony's vault, rather than
`signing_keys`: see [Configuration](configuration.md#signing-keys-from-a-remote-store).

## Several receivers

Every delivery is signed with the same `signing_keys`, whoever receives it, unless `send()` is given other ones. **Never
give one `whsec_` secret to two receivers**: each could sign a false delivery to the other. Give each receiver its own
key with `$keys`. Read it from your secret store when you send, never from the message:

```php
use Phil\StandardWebhooksBundle\Application\SigningKeys;

$sender->send($receiverUrl, $body, $id, keys: SigningKeys::fromStrings([$receiverKey]));
```

With a `whsk_` key shared by several, a receiver cannot sign, but it can pass on a delivery it received, as it is, and
the other accepts it while its timestamp is within the tolerance. Put an `audience` in the body, a different one for each
receiver, and have each receiver require its own. `webhook.transport` always signs with the common keys: a key in a
`Subscriber` would travel with each queued message. Use a `whsk_` key and an `audience` there.

## Through the Webhook component

Symfony's Webhook component sends a `RemoteEvent` to a `Subscriber` through its `webhook.transport` service, directly
or queued as a `SendWebhookMessage` for Messenger. With `webhook_transport: true` and `symfony/webhook` installed, the
bundle signs those deliveries too, per Standard Webhooks, with the same `signing_keys`, or the same
`signing_key_source`:

```yaml
phil_standard_webhooks:
    signing_keys: ['%env(WEBHOOK_SIGNING_KEY)%']
    webhook_transport: true
```

```php
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;
use Symfony\Component\Webhook\Subscriber;

$subscriber = new Subscriber('https://shop.example/webhooks', StandardWebhooksRequestSigner::SUBSCRIBER_SECRET);
$event = new RemoteEvent('invoice.paid', 'msg_2Lh7Xk', ['timestamp' => $now->format(DATE_RFC3339), 'data' => ['id' => 'inv_1'], 'audience' => 'shop']);

$bus->dispatch(new SendWebhookMessage($subscriber, $event));   // or $transport->send($subscriber, $event)
```

`webhook_transport: true` sets the component's `signature_format` (`webhook.signature_format`, or
`framework.webhook.signature_format`) to `standard`: the component then puts the event's name in the body, under the
`type` a receiver requires and the signature covers, and sends no `Webhook-Event` header, which no signature would
cover. The setting is prepended, so that the application's own `signature_format` wins:

| The application's `signature_format` | What the receivers get |
|---|---|
| None | `standard`: the payload at the root of the body, with `type` |
| `transitional` | The same body, and a `Webhook-Event` header beside it |
| `legacy` | No `type`: a receiver of this bundle cannot read the envelope ([Receiving](receiving.md#from-a-symfony-82-sender)) |

The value is read before the configuration is merged, so give `webhook_transport` as a boolean, not as a parameter or
an environment variable. The bundle's signer replaces the component's signature with its own whatever the format, so
a receiver built on Symfony's request parser verifies these deliveries at `standard` or `transitional`. Keep a
receiver at `transitional` only for a migration: it also accepts the legacy signature, which carries no timestamp and
can be replayed.

The component's own services are decorated, not replaced:

- its `webhook.signer` gives way to `StandardWebhooksRequestSigner`, which signs the body the component serialized
  with every configured signing key, at the clock's time, with the event's id as `webhook-id`: the same id on every
  attempt of one event, which the receiver's deduplication absorbs. The three signature headers replace any header of
  the same name, whatever its case; the request follows no redirect and lasts ten seconds at most;
- its `webhook.transport` is wrapped, closest to the HTTP client, in `GuardedWebhookTransport`, which refuses the URLs
  `WebhookSender` refuses, under the same `allow_plain_http`, `allow_localhost` and `allowed_ports`, and fails with the same
  `DeliveryFailed`: an answer outside `2xx` gives its status, no answer the transport error with each URL cut to its
  origin;
- with `symfony/messenger` installed, its `webhook.messenger.send_handler` is wrapped in `RetryAfterSendWebhookHandler`:
  when the receiver asks for [a wait](#the-wait-a-receiver-asks-for), the retry of the message is delayed by it, in place
  of the delay of the retry strategy, whose `max_retries` still bounds the attempts. The handler then fails with
  Messenger's `RecoverableMessageHandlingException`, whose previous exception is the `DeliveryFailed`. A failure that
  is not `retryable` is not retried: the handler fails with `UnrecoverableMessageHandlingException`, and the message
  goes to the failure transport at once, from where `messenger:failed:retry` can send it again. Without a failure
  transport, Messenger drops it and logs it as `critical`. A host that resolves to a private address is retried, since
  its address may change;
- unless `allow_private_networks: true`, the component's own guard is enabled, `webhook.no_private_network.enabled:
  true`: its `webhook.http_client` wraps the HTTP client of the transport in `NoPrivateNetworkHttpClient`, which refuses
  a host that resolves to a loopback, private, link-local or reserved address before anything is sent, a
  `DeliveryFailed` without a status whose message says the host `is blocked`.

The guard is prepended like `signature_format`, so that the application's own `no_private_network` wins. Its
`allow_list` lets the transport reach given addresses, in CIDR notation, while every other private address stays
refused; its `subnets` replaces the list of private subnets:

```yaml
webhook:
    no_private_network:
        allow_list: ['10.20.0.0/16']   # the internal receivers, and no other private address
```

`allow_private_networks` is read before the configuration is merged, as `webhook_transport` is: give it as a boolean.
Anything else, a parameter or an environment variable, keeps the guard. `WebhookSender` is not the component's: it
keeps its own `NoPrivateNetworkHttpClient`, which the component's `allow_list` does not reach.

**The subscriber's secret is never a key.** A `SendWebhookMessage` travels serialized through the Messenger transport,
subscriber and secret included: every subscriber is given `StandardWebhooksRequestSigner::SUBSCRIBER_SECRET`, a name
that says the deliveries are signed with `signing_keys`, and any other secret is refused with a `LogicException` that
does not repeat it. The event's id must be a webhook id (`WebhookId`), checked before any request.

The component records each delivery for tests before the guard sees it, so that `WebhookAssertionsTrait`'s
`assertWebhookSent()` and `assertWebhookCount()` see every delivery sent, the refused ones included.

### Which one to use

| | `WebhookSender` | `webhook.transport` |
|---|---|---|
| Needs | `symfony/http-client` | `symfony/webhook`, `webhook_transport: true` |
| Input | The exact bytes to sign and send | A `RemoteEvent`, serialized to JSON by the component |
| Delivery id | Generated, or the first attempt's for a retry | The event's id |
| Retries | The application's schedule, from `DeliveryFailed::$retryable` and `$retryAfter` | Messenger's retry strategy for `SendWebhookMessage`, its delay replaced by the wait the receiver asks for; none for a permanent failure |
| Test assertions | The HTTP client's | `WebhookAssertionsTrait` |

Use `WebhookSender` when the application builds the body itself, needs other headers, or retries on a schedule of
its own; use `webhook.transport` when deliveries already go through Messenger, or to assert them with the component's
test assertions. Both may be used side by side: they share the keys and the guard.
