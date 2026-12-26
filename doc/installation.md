# Installation

| Requirement | Constraint | Why |
|---|---|---|
| PHP | `>=8.5` | The declared minimum |
| `phil/standard-webhooks` | `^0.1@dev` | The protocol: headers, keys, signatures, verification; it requires `ext-sodium` |
| `symfony/dependency-injection`, `symfony/config` | `^8.2` | The bundle class and its configuration |
| `symfony/http-foundation`, `symfony/http-kernel` | `^8.2` | The `VerifiedWebhook` controller argument |
| `psr/clock` | `^1.0` | The time a delivery is checked and signed at; the container's `clock` service, which FrameworkBundle registers once `symfony/clock` is installed |
| `psr/log` | `^3.0` | The log of the waits receivers ask for; Symfony's HTTP kernel brings it |
| `symfony/http-client` | optional | `WebhookSender` |
| `doctrine/dbal`, `doctrine/orm`, DoctrineBundle | optional | The processed ids in a table |
| `symfony/console` | optional | `phil:standard-webhooks:generate-key` |
| `symfony/webhook` | optional | Deliveries of `webhook.transport` signed by the bundle, with `webhook_transport: true` |
| `symfony/messenger` | optional | The retries of `webhook.transport` delayed by the wait a receiver asks for |

```bash
composer require phil/standard-webhooks-bundle
```

```php
// config/bundles.php
return [
    // ...
    Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle::class => ['all' => true],
];
```

Then generate keys and configure them: [configuration.md](configuration.md).

With DoctrineBundle, the bundle adds its table to the schema of its connection: create it with a migration.

```bash
bin/console doctrine:migrations:diff
```
