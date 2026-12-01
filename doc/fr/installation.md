<!-- phil-dev source-sha256=9308b5ed44a99e1b10189ee35402d745df3cb7bf8a3853a5c1558919b6768172 -->
# Installation

| Prérequis | Contrainte | Pourquoi |
|---|---|---|
| PHP | `>=8.5` | Le minimum déclaré |
| `phil/standard-webhooks` | `^0.1@dev` | Le protocole : en-têtes, clés, signatures, vérification ; il requiert `ext-sodium` |
| `symfony/dependency-injection`, `symfony/config` | `^8.2` | La classe du bundle et sa configuration |
| `symfony/http-foundation`, `symfony/http-kernel` | `^8.2` | L'argument de contrôleur `VerifiedWebhook` |
| `psr/clock` | `^1.0` | L'heure à laquelle une livraison est vérifiée et signée ; le service `clock` du conteneur, que FrameworkBundle enregistre dès que `symfony/clock` est installé |
| `symfony/http-client` | facultatif | `WebhookSender` |
| `doctrine/dbal`, `doctrine/orm`, DoctrineBundle | facultatif | Les identifiants traités dans une table |
| `symfony/console` | facultatif | `phil:standard-webhooks:generate-key` |
| `symfony/webhook` | facultatif | Les livraisons de `webhook.transport` signées par le bundle, avec `webhook_transport: true` |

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

Générez ensuite des clés et configurez-les : [configuration.md](configuration.md).

Avec DoctrineBundle, le bundle ajoute sa table au schéma de sa connexion : créez-la avec une migration.

```bash
bin/console doctrine:migrations:diff
```
