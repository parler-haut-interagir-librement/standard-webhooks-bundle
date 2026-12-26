# Testing

| Area | What is covered |
|---|---|
| `PhilStandardWebhooksBundle` | Every service, argument, alias and tag; the defaults; no Doctrine connection without DoctrineBundle; refused configurations |
| `SigningKeys` | The current key and the others, none configured, no key in a stack trace, their own source |
| `CachedSigningKeySource` | The source asked once per lifetime, five minutes by default, a failure not remembered, a lifetime of one second at least |
| `VerifiedWebhookResolver` | The verified argument, other arguments left alone, `400` and `401` with the reason |
| `WebhookSender`, `DeliveryFailed` | Headers, signatures by every key, a retry's id, the `2xx` bounds, no answer, no client; `408` and `429` retryable, each form of `Retry-After`, bounded and logged |
| `DbalProcessedWebhooks`, `ProcessedWebhookTable`, the schema listener | Claims once in UTC, purges, each platform's insert, the table on its own connection, the binary collation on MySQL and MariaDB |
| `StandardWebhooksRequestSigner` | Signatures by every key, the event's id, the signature headers replaced in any case, a subscriber's own secret refused unrepeated, no body, no key |
| `GuardedWebhookTransport` | The canonical URL, each refused URL before any request, the `2xx` bounds, no answer without the receiver's secret; a private target refused by the component's guard, which the application's own replaces |
| `RetryAfterSendWebhookHandler` | A worker's retry delayed by the wait asked for, by the strategy without one, and never past `max_retries` |
| `GenerateKeyCommand` | Both schemes, another refused |
| `ProcessedRetention` | A week by default, twice the tolerance as the shortest, each part of a duration, a duration that is not one quoted bounded |
| `PurgeProcessedWebhooksHandler`, `ProcessedWebhooksSchedule` | An id of 8 days forgotten and one of an hour kept, of any receiver; the purge sent once a day; the schedule stateful by default, the application's options over it |

A functional suite boots a kernel with FrameworkBundle, DoctrineBundle on SQLite and the bundle, an endpoint whose
controller takes a `VerifiedWebhook`, and an HTTP client that hands each request to the same kernel:
`WebhookEndpointTest` sends with `WebhookSender` and receives — both schemes, a key found on reload, a retry
processed once, each refusal —; `WebhookTransportTest` sends through the Webhook component's `webhook.transport` and
asserts the deliveries with FrameworkBundle's `WebhookAssertionsTrait`; `RemoteSigningKeysTest` signs with the keys
of a remote store, asked once; `ConfigurationTest` boots and refuses. Installed on its own, where FrameworkBundle is
a development requirement, the suite is skipped.

```sh
vendor/bin/phpunit packages/standard-webhooks-bundle/tests
```

Two integration tests, `MySqlProcessedWebhooksTest` and `PostgreSqlProcessedWebhooksTest`, claim two ids that differ
by their case on a real server, and the first reads the `ascii_bin` collation of the id from MySQL's
`information_schema`. They run when `PHIL_TEST_MYSQL_URL` and `PHIL_TEST_POSTGRESQL_URL` name the servers, as
`phil-dev services test` sets them, and are skipped otherwise.

The protocol itself is tested in `phil/standard-webhooks`, against the RFC 8032 and Standard Webhooks vectors.
