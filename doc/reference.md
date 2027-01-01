# Reference

| Type | Kind | Role |
|---|---|---|
| `PhilStandardWebhooksBundle` | `final class`, `AbstractBundle` | Alias `phil_standard_webhooks`; the configuration and the services |
| `Application\SigningKeys` | `final readonly class`, `SigningKeySource` | The configured signing keys: the current one, and the others of a rotation; their own source |
| `Application\SigningKeySource` | interface | Where the signing keys come from: `signingKeys()`, asked before each signature |
| `Application\Library` | `final class` | The library's types the bundle registers, by name |
| `Application\ProcessedRetention` | `final readonly class` | `processed_retention`: an ISO 8601 duration of at least twice the tolerance; `before()` the moment the older ids are forgotten |
| `Application\PurgeProcessedWebhooks` | Messenger message | The daily purge; it carries nothing |
| `Infrastructure\Http\VerifiedWebhookResolver` | controller argument resolver | A `VerifiedWebhook` argument, verified; `413`, `400` or `401`; the body bounded before it is read whole; the receiver built for such an argument only; each refusal reported to the channel of abuse of phil/rate-limit-bundle when that bundle defines its reporter |
| `Infrastructure\Http\WebhookSender` | service | One signed attempt over Symfony's HTTP client, to `https` URLs outside private networks unless allowed |
| `Infrastructure\Webhook\StandardWebhooksRequestSigner` | `RequestConfiguratorInterface` of `symfony/webhook` | In place of `webhook.signer`: the serialized body signed with the keys of the `SigningKeySource` and the event's id; `SUBSCRIBER_SECRET`, the only secret a subscriber is given |
| `Infrastructure\Webhook\GuardedWebhookTransport` | `TransportInterface` of `symfony/webhook` | Around `webhook.transport`: the URLs `WebhookSender` refuses, refused; failures as `DeliveryFailed` |
| `Infrastructure\Http\DeliveryFailed` | exception, a `WebhookException` | A delivery not acknowledged, refused, or not signed for want of its keys: its id, the status if any, whether it is `retryable`, the seconds to wait first if the receiver asks, `retryAfter`, and the `cause`, the class of a transport error or of the store's |
| `Infrastructure\Doctrine\DbalProcessedWebhooks` | `ProcessedWebhookRepository` | The processed ids of one receiver in their table; `forReceiver()`, `purge()` |
| `Infrastructure\Doctrine\ProcessedWebhookTable` | schema | `phil_standard_webhooks_processed`, keyed by the receiver and the id |
| `Infrastructure\Doctrine\ProcessedWebhookSchemaListener` | Doctrine listener | The table in the ORM's schema |
| `Infrastructure\Messenger\PurgeProcessedWebhooksHandler` | Messenger handler | Forgets the ids processed longer ago than the retention |
| `Infrastructure\Messenger\RetryAfterSendWebhookHandler` | Messenger handler, around `webhook.messenger.send_handler` | The retry of a `SendWebhookMessage` delayed by the wait its receiver asks for, within the `max_retries` of the strategy; none for a permanent failure |
| `Infrastructure\Scheduler\ProcessedWebhooksSchedule` | `ScheduleProviderInterface` of `symfony/scheduler` | The schedule `phil_standard_webhooks`: `PurgeProcessedWebhooks` once a day |
| `Infrastructure\Keys\CachedSigningKeySource` | `SigningKeySource` | Around the store of `signing_key_source`, `signing_key_secret` or `signing_key_ring`: its keys kept in memory for `signing_key_lifetime` seconds, and standing in for it `signing_key_grace` seconds more when it fails; a failure not remembered |
| `Infrastructure\Keys\SymfonySecretSigningKeys` | `SigningKeySource` | The keys of one secret of Symfony's vault, `signing_key_secret`, separated by spaces or line breaks; revealed at each call |
| `Infrastructure\Keys\KeyRingSigningKeys` | `SigningKeySource` | The keys of a key ring of phil/secrets-rotation-bundle, `signing_key_ring`: each material a `v1` HMAC secret, the current one first; read at each call |
| `Infrastructure\Console\GenerateKeyCommand` | console command | `phil:standard-webhooks:generate-key` |

The protocol's types — `WebhookReceiver`, `VerifiedWebhook`, the keys, the exceptions — are
`phil/standard-webhooks`'s: see its reference (`doc/reference.md` of `phil/standard-webhooks`).
