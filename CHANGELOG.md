# Changelog

[Français](CHANGELOG.fr.md)

All notable changes to `phil/standard-webhooks-bundle` will be documented in this file.

Updates should follow the [Keep a CHANGELOG](https://keepachangelog.com/) principles.

## 0.9.0-alpha - 2027-01-01

### Security

- `WebhookSender::send()` takes the keys of one receiver, `$keys`, in place of the common ones: receivers that shared a
  `whsec_` secret could sign false deliveries to each other. The documentation says so
  ([several receivers](doc/sending.md#several-receivers)).
- **Break.** Deliveries go to ports 80 and 443 only: a third party's URL could reach another service of a public host.
  List the others in `allowed_ports`. `localhost`, when allowed, keeps any port.

- A delivery lasts ten seconds at most in all: only the silence of the receiver was bounded, so that one answering a
  little at a time could hold a worker, and the deliveries of the others with it.
- The documentation says where the whole URL of a receiver, and the secret it may carry, is still written: the
  `http_client` channel of the logs, and the `SendWebhookMessage` in the queue. It promised that no log held it. See
  [the setting of Monolog](doc/sending.md).

### Changed

- The development requirements accept `phil/secrets-rotation-bundle` 0.3, the minor version its main branch opens, as
  well as 0.2.
- The upgrade from 0.1 advises a backup, and says when going back fails.

### Fixed

- With `webhook_transport: true`, a delivery refused for good, by a `404`, a `410`, another `4xx` than `408` and `429`,
  a redirect or a URL the sender refuses, is no longer retried: the handler throws Messenger's
  `UnrecoverableMessageHandlingException`, whose previous exception is the `DeliveryFailed`, and the message goes to the
  failure transport.
- A `Retry-After` whose date does not exist, or whose day of the week is wrong, is ignored, as the documentation says:
  it was moved to another day, and could hold a delivery for up to a day.

## 0.8.0-alpha - 2026-12-26

### Added

- `DeliveryFailed::$retryAfter`: the seconds the receiver asks to wait with `Retry-After`, a number or an HTTP date, of
  an answer worth retrying; a day at most, null when it asks for none. `WebhookSender` and `webhook.transport` log it.
- With `webhook_transport: true` and `symfony/messenger` installed, the retry of a `SendWebhookMessage` waits as long
  as the receiver asks, in place of the delay of the retry strategy, whose `max_retries` still applies. The failure
  is then a `RecoverableMessageHandlingException`, whose previous exception is the `DeliveryFailed`.

### Changed

- `signing_key_ring` needs `phil/secrets-rotation-bundle` 0.2, which no longer leaves leaked keys signing when a
  compromise fails halfway; earlier versions are refused.
- Requires `psr/log`, which `symfony/http-kernel` already brings, and `ext-ctype`, which PHP enables by default.
- The development requirements accept `phil/rate-limit-bundle` 0.4, the minor version its main branch opens, as well as
  0.3.3.
- The development requirements take `phil/secrets-rotation` 0.2, the minor version its main branch opens, and no earlier
  one.

### Fixed

- A `DeliveryFailed` for an answer of `408` or `429` is `retryable`: it was taken for a permanent refusal, and a
  receiver that limits its rate lost the delivery.
- `signing_key_secret` reads the local vault, `secrets.local_vault`, before the encrypted one, as Symfony does for its
  secrets: a key set by `secrets:set --local`, or by the environment, was ignored, and a development machine signed with
  the shared key. The environment variable of that name, when a server has one, now replaces the secret.

## 0.7.1-alpha - 2026-12-22

### Fixed

- The signing keys are kept for the time set around a change of time, when the clock runs in a timezone that has one: it
  was an hour off.

## 0.7.0-alpha - 2026-12-18

### Added

- `signing_key_ring`: the name of a secret of `phil/secrets-rotation-bundle` whose key ring holds the signing keys,
  each material a `v1` HMAC secret, the current one first, the staged and previous ones signing beside it;
  `KeyRingSigningKeys` reads it through `KeyRings` once per `signing_key_lifetime`, covered by `signing_key_grace`. A
  rotation of the secret, by that bundle's schedule or commands, reaches the senders without a deployment. One of
  `signing_keys`, `signing_key_source`, `signing_key_secret` and `signing_key_ring` at most; a key ring without
  `PhilSecretsRotationBundle` registered is refused at build time.
- `signing_key_secret`: the name of a secret of Symfony's vault (`framework.secrets`) that holds the signing keys,
  separated by spaces or line breaks, the current one first; `SymfonySecretSigningKeys` reveals it from
  `secrets.vault` once per `signing_key_lifetime`, so that a running worker sees a new value without a restart. One
  of `signing_keys`, `signing_key_source` and `signing_key_secret` at most; several are refused at build time.
- `signing_key_grace`, 900 seconds by default: when the store of `signing_key_source` or `signing_key_secret` fails,
  the last keys it gave keep signing for that long past their lifetime, the store being asked again once per lifetime
  meanwhile; 0 fails at once.
- `DeliveryFailed::unsigned()`: past the grace, or when the store has never answered, `WebhookSender::send()` and the
  signer of `webhook.transport` throw a retryable `DeliveryFailed` without a status, the store's exception named by
  its class in `cause` and kept out of the chain.

### Changed

- A `RuntimeException` of the store of the signing keys no longer reaches the caller of `WebhookSender::send()` as it
  is: it becomes a retryable `DeliveryFailed`, so that the application's retry schedule covers it like an unanswered
  delivery. Other exceptions, such as a malformed key, still reach the caller as they are.

- `ProcessedRetention` no longer has the public property `$interval`: `before()` subtracts `$seconds`, the duration
  checked against the tolerance.
- The development requirements take `phil/secrets-rotation` and `phil/secrets-rotation-bundle` 0.1, for the tests of
  `signing_key_ring`.
- Accepts `phil/url` 0.3, the minor version its main branch opens, as well as 0.2.

### Security

- Refuses `symfony/http-client` and `symfony/webhook` before 8.2.2 when installed: the package runs them when the
  application has them, and the security releases of Symfony of 2026-12-16 fix the advisories on the earlier versions,
  which are no longer accepted. The advisories fixed: `symfony/http-client` `CVE-2026-151740` (high), `CVE-2026-149624`,
  `CVE-2026-149625`, `CVE-2026-149634`, `CVE-2026-149651`, `CVE-2026-149652`, `CVE-2026-151737`, `CVE-2026-151741` and
  `CVE-2026-149626`; `symfony/webhook` `CVE-2026-149651`.

## 0.6.0-alpha - 2026-12-16

### Changed

- Requires `phil/url` 0.2, the minor version published on 2026-12-15, and no earlier one.
- Accepts `phil/standard-webhooks` 0.2, the minor version published on 2026-12-16, as well as 0.1.

### Security

- The daily purge no longer forgets a processed id while a replay of its delivery is still accepted.
  `processed_retention` was checked against twice the tolerance in seconds, a month counted as 31 days, but the purge
  subtracted it on the calendar: a month from March 1st was 28 days, and a day across a change of offset 23 hours.
  The purge now forgets the ids older than the same number of seconds.
- Requires `symfony/http-foundation` and `symfony/http-kernel` 8.2.2: the security releases of Symfony of 2026-12-16 fix
  the advisories on the earlier versions, which are no longer accepted. The advisories fixed: `symfony/http-foundation`
  `CVE-2026-149603` (high), `CVE-2026-149628` (high), `CVE-2026-151726` (high), `CVE-2026-149601`, `CVE-2026-149602`,
  `CVE-2026-149622`, `CVE-2026-151222` and `CVE-2026-150267`; `symfony/http-kernel` `CVE-2026-149617` (high),
  `CVE-2026-149618`, `CVE-2026-149623`, `CVE-2026-149630`, `CVE-2026-149636`, `CVE-2026-149646`, `CVE-2026-150097` and
  `CVE-2026-151743`.

## 0.5.0-alpha - 2026-12-11

### Added

- With phil/rate-limit-bundle, each delivery `VerifiedWebhookResolver` refuses is reported to its common channel of
  abuse: `standard_webhooks.too_large`, `standard_webhooks.malformed`, and `standard_webhooks.rejected` with its
  reason; the channel names the sender by its anonymized network. The resolver takes the reporter as its last
  argument.

### Changed

- Reporting to the common channel of abuse needs `phil/rate-limit-bundle` 0.3, the first version with `AbuseReporter`.

## 0.4.2-alpha - 2026-12-08

### Added

- `signing_key_source`: the id of a service of the application's own, a `SigningKeySource`, that reads the signing
  keys from a remote store — a secrets manager, a KMS, a vault — in place of `signing_keys`; both at once are refused
  at build time. `WebhookSender` and the signer of `webhook.transport` sign with what it returns.
  `CachedSigningKeySource` asks it at most once per `signing_key_lifetime` seconds, 300 by default, keeps its keys in
  memory only, never in a shared cache, and does not remember a failure.
- `SigningKeySource`, the port; `SigningKeys` implements it, as its own source, and is still its default.

### Changed

- `WebhookSender` and `StandardWebhooksRequestSigner` take a `SigningKeySource` in place of `SigningKeys`, which is
  one; the message of a missing signing key names `signing_key_source` too.

- Requires `phil/url` 0.1.6-alpha, released beside this version; earlier versions are no longer accepted.

### Security

- The message of a `DeliveryFailed` for a delivery that was not answered shows each URL of the transport error with
  `Phil\Url\ShownAddress::in()`, as the other PHIL packages do: `/…` now stands for the path, query, fragment or user
  information that followed the origin, `https://hooks.example.com/…`, and the message is cut to 500 bytes between two
  characters, never inside one.

## 0.4.1-alpha - 2026-12-02

### Added

- `processed_retention`, `P7D` by default: how long a processed id is kept, an ISO 8601 duration of at least twice
  the `tolerance`, since a first attempt may be processed up to one tolerance before its timestamp and a replay
  accepted up to one tolerance after; a shorter one, or one that is not a duration, is refused at build time.
  `ProcessedRetention` holds it.
- With `symfony/scheduler`, the schedule `phil_standard_webhooks`, `ProcessedWebhooksSchedule`: once a day,
  `PurgeProcessedWebhooks`, which carries nothing, and `PurgeProcessedWebhooksHandler`, which forgets the ids processed
  longer ago than `processed_retention`. The schedule is stateful and sends only the last missed run after a stop,
  defaults prepended to `scheduler.schedules` so that the application's own win. Without a connection, nothing is
  scheduled.

## 0.4.0-alpha - 2026-12-01

### Security

- `webhook_transport: true` sets the Webhook component's `signature_format` to `standard`, prepended so that the
  application's own setting wins. At the component's default `legacy` format, the event's name travelled in a
  `Webhook-Event` header the signature does not cover and the body had no `type`, so that this bundle's receivers
  could not read the envelope of a delivery sent through `webhook.transport`. The documentation describes receiving
  from a Symfony 8.2 sender, whose payload is at the root of the body, and keeping `transitional`, which accepts the
  legacy signature without a timestamp, to a migration.

### Changed

- `webhook_transport: true` without `allow_private_networks` enables the Webhook component's own guard,
  `webhook.no_private_network.enabled: true`, prepended so that the application's own `no_private_network` wins: its
  `allow_list` lets the transport reach given private addresses, and `enabled: false` removes the guard.
  `GuardWebhookClientPass` and its `phil_standard_webhooks.webhook_http_client` service are removed; the component's
  `webhook.http_client` holds the `NoPrivateNetworkHttpClient`. `WebhookSender` keeps its own guard.

## 0.3.0-alpha - 2026-11-29

### Added

- `webhook_transport`, `false` by default: with `symfony/webhook`, the Webhook component's `webhook.transport` signs
  per Standard Webhooks with `signing_keys`, so that deliveries go through `SendWebhookMessage` and Messenger, and
  `WebhookAssertionsTrait` sees them in tests. `StandardWebhooksRequestSigner` decorates `webhook.signer`, with the
  event's id as `webhook-id`; a subscriber is given `StandardWebhooksRequestSigner::SUBSCRIBER_SECRET`, never a key,
  and any other secret is refused without being repeated. `GuardedWebhookTransport` decorates `webhook.transport` and
  refuses the URLs `WebhookSender` refuses, under the same `allow_plain_http` and `allow_localhost`, with the same
  `DeliveryFailed`; `GuardWebhookClientPass` wraps its HTTP client in `NoPrivateNetworkHttpClient` unless
  `allow_private_networks`. Without `symfony/webhook`, `webhook_transport: true` is refused at build time.

### Security

- `DeliveryFailed` for a delivery that was not answered keeps each URL of the transport error as its origin alone
  (scheme, host and port), on one line of at most 500 characters, and no longer holds the transport error as its
  previous exception: the new `DeliveryFailed::$cause` names its class. A receiver's secret in the path or the query
  of its URL, which the HTTP client writes into its errors, no longer reaches a log or a failed Messenger message.

### Changed

- The development requirements ask for the latest minor of each dependency (`doctrine/orm` 3.8, `doctrine/dbal` 4.6,
  `doctrine/doctrine-bundle` 3.4, `symfony/http-client-contracts` 3.8).

## 0.2.0-alpha - 2026-11-20

The processed ids are keyed by the receiver and the id, a change of the table to
migrate, and a body larger than 1 MiB is answered `413` before it is read whole. See
[Upgrading from 0.1](doc/storage.md#upgrading-from-01).

### Added

- `receiver`, `default` by default: the name of the configured receiver, which keys its processed ids apart from those
  of the other receivers, one per sender, that share the table; 1 to 64 letters, digits, `_`, `.` or `-`.
- `DbalProcessedWebhooks::forReceiver()` and `$receiver`, its second argument: the ids of another receiver, on the same
  connection; a name that is not one is refused with an `InvalidArgumentException`.
- `max_body_bytes`, 1 MiB by default, and `VerifiedWebhookResolver::MAX_BODY_BYTES`, its third argument: the largest
  body read before a delivery is verified.
- `ProcessedWebhookTable::RECEIVER_MAX_LENGTH`, `RECEIVER_PATTERN` and `DEFAULT_RECEIVER`.

### Changed

- The table `phil_standard_webhooks_processed` has a column `receiver`, `VARCHAR(64)`, `'default'` by default, in
  `ascii_bin` on MySQL and MariaDB, and its primary key is `(receiver, id)`. The migration adds the column, which the
  rows already there take as `default`, and replaces the primary key; an application that configures another
  `receiver` moves those rows to it. `doctrine:migrations:diff` writes it from the schema listener; the SQL for
  PostgreSQL, MySQL and MariaDB is in [Upgrading from 0.1](doc/storage.md#upgrading-from-01).
- `claim()` inserts the receiver beside the id: `ON CONFLICT (receiver, id) DO NOTHING` on PostgreSQL. `purge()`
  forgets the ids of every receiver.

### Security

- The processed ids shared one key for every sender: a sender that guessed the id of another sender's event, and sent
  it first, had the genuine event acknowledged and never processed. Each receiver claims its ids apart.
- The body of a delivery was read whole and hashed before any check, whatever its size: a `Content-Length` above
  `max_body_bytes` is answered `413` before a byte is read, and a body is read up to one byte past the limit, then
  answered `413`.

## 0.1.1-alpha - 2026-11-11

### Security

- `WebhookSender` reads the receiver's URL by `phil/url`, as a browser reads it, no longer by `parse_url()`, which
  read its scheme only, and sends it in its canonical form. A URL with a user name or a password, or whose host is an
  IP address — dotted, a single number such as `2130706433`, IPv6 — or a single name such as `metadata`, or with
  port 0, is refused before any request, whatever the configuration, as a `DeliveryFailed` that is not retryable.

### Added

- The option `allow_localhost`, `false` by default, and `WebhookSender`'s `$allowLocalhost`: `true`, in development
  and tests, lets a receiver be on `localhost` or under `.localhost`; it also needs `allow_private_networks`, since
  those names resolve to the loopback address. An IP address stays refused.

### Changed

- `allow_private_networks: true` lets the sender reach a host name that resolves to a private address; an IP address
  written in the URL is refused all the same. The refusal reads `the receiver's URL is not an https URL to a host
  name`, or `… an http or https URL to a host name` with `allow_plain_http`.
- The package requires `phil/url` 0.1.3.

## 0.1.0-alpha - 2026-11-11

### Added

- `SigningKeys`, whose `fromStrings()` keeps the keys out of a stack trace.
- `VerifiedWebhookResolver`, which takes a `ClockInterface` and the receiver as a closure, built only for a
  `VerifiedWebhook` argument: an unreadable verification key fails the webhook endpoint with a server error, and no
  key is parsed by a request without a webhook.
- `WebhookSender`, which takes a `ClockInterface` and sends to `https` URLs only, through
  `NoPrivateNetworkHttpClient`, which refuses loopback, private, link-local and reserved addresses;
  `allow_plain_http` and `allow_private_networks` lift either guard. `DeliveryFailed` says whether it is
  `retryable`, with `refused()`.
- `DbalProcessedWebhooks`, `ProcessedWebhookTable` and `ProcessedWebhookSchemaListener`; on MySQL and MariaDB the
  id column is `ascii` with the binary collation `ascii_bin`, so that two ids that differ by their case are two ids.
- `PhilStandardWebhooksBundle`, extension alias `phil_standard_webhooks`, keys `signing_keys`,
  `verification_keys`, `tolerance`, `audience`, `connection`, `allow_plain_http` and `allow_private_networks`; it
  wires the container's `clock` service, without falling back to the system's time. The protocol itself — headers,
  keys, signatures, verification, receiving and the ports — is `phil/standard-webhooks`, under
  `Phil\StandardWebhooks`, which the bundle requires.
- `GenerateKeyCommand`.
- The documentation in `doc/`, one file per topic, indexed by the README.
- `CONTRIBUTING.md`, `SECURITY.md` and `CODE_OF_CONDUCT.md`.
