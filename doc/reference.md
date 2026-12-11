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
| `Infrastructure\Http\DeliveryFailed` | exception, a `WebhookException` | A delivery not acknowledged or refused: its id, the status if any, whether it is `retryable`, and the `cause`, the class of a transport error |
| `Infrastructure\Doctrine\DbalProcessedWebhooks` | `ProcessedWebhookRepository` | The processed ids of one receiver in their table; `forReceiver()`, `purge()` |
| `Infrastructure\Doctrine\ProcessedWebhookTable` | schema | `phil_standard_webhooks_processed`, keyed by the receiver and the id |
| `Infrastructure\Doctrine\ProcessedWebhookSchemaListener` | Doctrine listener | The table in the ORM's schema |
| `Infrastructure\Messenger\PurgeProcessedWebhooksHandler` | Messenger handler | Forgets the ids processed longer ago than the retention |
| `Infrastructure\Scheduler\ProcessedWebhooksSchedule` | `ScheduleProviderInterface` of `symfony/scheduler` | The schedule `phil_standard_webhooks`: `PurgeProcessedWebhooks` once a day |
| `Infrastructure\Keys\CachedSigningKeySource` | `SigningKeySource` | Around the application's `signing_key_source`: its keys kept in memory for `signing_key_lifetime` seconds; a failure not remembered |
| `Infrastructure\Console\GenerateKeyCommand` | console command | `phil:standard-webhooks:generate-key` |

The protocol's types — `WebhookReceiver`, `VerifiedWebhook`, the keys, the exceptions — are
`phil/standard-webhooks`'s: see its reference (`doc/reference.md` of `phil/standard-webhooks`).
