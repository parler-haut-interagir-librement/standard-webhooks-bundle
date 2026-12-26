<!-- phil-dev source-sha256=0ca7a138eb60382efdd3115c1f5dbbd8a45ac1de170929739350ddba4d540021 -->
# Installation

| Prérequis | Contrainte | Pourquoi |
|---|---|---|
| PHP | `>=8.5` | Le minimum déclaré |
| `phil/standard-webhooks` | `^0.1@dev` | Le protocole : en-têtes, clés, signatures, vérification ; il requiert `ext-sodium` |
| `symfony/dependency-injection`, `symfony/config` | `^8.2` | La classe du bundle et sa configuration |
| `symfony/http-foundation`, `symfony/http-kernel` | `^8.2` | L'argument de contrôleur `VerifiedWebhook` |
| `psr/clock` | `^1.0` | L'heure à laquelle une livraison est vérifiée et signée ; le service `clock` du conteneur, que FrameworkBundle enregistre dès que `symfony/clock` est installé |
| `psr/log` | `^3.0` | Le journal des attentes que demandent les récepteurs ; le noyau HTTP de Symfony l'apporte |
| `symfony/http-client` | facultatif | `WebhookSender` |
| `doctrine/dbal`, `doctrine/orm`, DoctrineBundle | facultatif | Les identifiants traités dans une table |
| `symfony/console` | facultatif | `phil:standard-webhooks:generate-key` |
| `symfony/webhook` | facultatif | Les livraisons de `webhook.transport` signées par le bundle, avec `webhook_transport: true` |
| `symfony/messenger` | facultatif | Les nouvelles tentatives de `webhook.transport` retardées de l'attente que demande un récepteur |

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
