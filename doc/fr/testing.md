<!-- phil-dev source-sha256=0cf07c34c56c42993634e92cf8b76fdbb9ec44e6125dff1ad5d9b6cf9c0fb029 -->
# Tests

| Domaine | Ce qui est couvert |
|---|---|
| `PhilStandardWebhooksBundle` | Chaque service, argument, alias et étiquette ; les valeurs par défaut ; aucune connexion Doctrine sans DoctrineBundle ; les configurations refusées |
| `SigningKeys` | La clé courante et les autres, aucune configurée, aucune clé dans une trace de pile, leur propre source |
| `CachedSigningKeySource` | La source interrogée une fois par durée de vie, cinq minutes par défaut, un échec non retenu, une durée de vie d'au moins une seconde |
| `VerifiedWebhookResolver` | L'argument vérifié, les autres arguments laissés tranquilles, `400` et `401` avec la raison |
| `WebhookSender`, `DeliveryFailed` | Les en-têtes, les signatures par chaque clé, l'identifiant d'une nouvelle tentative, les bornes de `2xx`, aucune réponse, aucun client ; `408` et `429` réessayables, chaque forme de `Retry-After`, bornée et journalisée |
| `DbalProcessedWebhooks`, `ProcessedWebhookTable`, l'écouteur de schéma | Une revendication unique en UTC, les purges, l'insertion propre à chaque plateforme, la table sur sa propre connexion, la collation binaire sur MySQL et MariaDB |
| `StandardWebhooksRequestSigner` | Les signatures par chaque clé, l'identifiant de l'événement, les en-têtes de signature remplacés quelle que soit la casse, le secret propre d'un abonné refusé sans être répété, aucun corps, aucune clé |
| `GuardedWebhookTransport` | L'URL canonique, chaque URL refusée avant toute requête, les bornes de `2xx`, aucune réponse sans le secret du récepteur ; une cible privée refusée par la protection du composant, que celle de l'application remplace |
| `RetryAfterSendWebhookHandler` | La nouvelle tentative d'un travailleur retardée de l'attente demandée, par la stratégie quand il n'y en a pas, et jamais au-delà de `max_retries` |
| `GenerateKeyCommand` | Les deux schémas, un autre refusé |
| `ProcessedRetention` | Une semaine par défaut, deux fois la tolérance au plus court, chaque partie d'une durée, une durée qui n'en est pas une citée de façon bornée |
| `PurgeProcessedWebhooksHandler`, `ProcessedWebhooksSchedule` | Un identifiant de 8 jours oublié et un d'une heure gardé, de tout récepteur ; la purge envoyée une fois par jour ; la planification avec état par défaut, les options de l'application par-dessus |

Une suite fonctionnelle démarre un noyau avec FrameworkBundle, DoctrineBundle sur SQLite et le bundle, un point de
terminaison dont le contrôleur prend un `VerifiedWebhook`, et un client HTTP qui remet chaque requête au même noyau.
`WebhookEndpointTest` envoie avec `WebhookSender` et reçoit — les deux schémas, une clé trouvée au rechargement, une
nouvelle tentative traitée une fois, chaque refus — ; `WebhookTransportTest` envoie par le `webhook.transport` du
composant Webhook et vérifie les livraisons avec le `WebhookAssertionsTrait` de FrameworkBundle ;
`RemoteSigningKeysTest` signe avec les clés d'un magasin distant, interrogé une fois ; `ConfigurationTest` démarre
et refuse. Quand le paquet est installé seul, là où FrameworkBundle est un prérequis de développement, la suite est
sautée.

```sh
vendor/bin/phpunit packages/standard-webhooks-bundle/tests
```

Deux tests d'intégration, `MySqlProcessedWebhooksTest` et `PostgreSqlProcessedWebhooksTest`, revendiquent deux
identifiants qui ne diffèrent que par la casse sur un vrai serveur, et le premier lit la collation `ascii_bin` de
l'identifiant dans l'`information_schema` de MySQL. Ils s'exécutent quand `PHIL_TEST_MYSQL_URL` et
`PHIL_TEST_POSTGRESQL_URL` nomment les serveurs, comme les fixe `phil-dev services test`, et sont sautés sinon.

Le protocole lui-même est testé dans `phil/standard-webhooks`, contre les vecteurs de la RFC 8032 et de Standard
Webhooks.
