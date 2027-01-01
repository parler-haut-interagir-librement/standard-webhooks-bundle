<!-- phil-dev source-sha256=3f22afe15d2e9522a89689e19f9b5a72fec82c4baea09f18e3852ea401aeb066 -->
# Référence

| Type | Genre | Rôle |
|---|---|---|
| `PhilStandardWebhooksBundle` | `final class`, `AbstractBundle` | Alias `phil_standard_webhooks` ; la configuration et les services |
| `Application\SigningKeys` | `final readonly class`, `SigningKeySource` | Les clés de signature configurées : la courante, et les autres d'une rotation ; leur propre source |
| `Application\SigningKeySource` | interface | D'où viennent les clés de signature : `signingKeys()`, demandée avant chaque signature |
| `Application\Library` | `final class` | Les types de la bibliothèque qu'enregistre le bundle, par nom |
| `Application\ProcessedRetention` | `final readonly class` | `processed_retention` : une durée ISO 8601 d'au moins deux fois la tolérance ; `before()`, le moment avant lequel les identifiants sont oubliés |
| `Application\PurgeProcessedWebhooks` | message Messenger | La purge quotidienne ; il ne transporte rien |
| `Infrastructure\Http\VerifiedWebhookResolver` | résolveur d'arguments de contrôleur | Un argument `VerifiedWebhook`, vérifié ; `413`, `400` ou `401` ; le corps borné avant d'être lu en entier ; le récepteur construit seulement pour un tel argument ; chaque refus signalé au canal d'abus de phil/rate-limit-bundle quand ce bundle définit son rapporteur |
| `Infrastructure\Http\WebhookSender` | service | Une tentative signée par le client HTTP de Symfony, vers des URL `https` hors des réseaux privés, sauf permission |
| `Infrastructure\Webhook\StandardWebhooksRequestSigner` | `RequestConfiguratorInterface` de `symfony/webhook` | À la place de `webhook.signer` : le corps sérialisé, signé avec les clés de la `SigningKeySource` et l'identifiant de l'événement ; `SUBSCRIBER_SECRET`, le seul secret donné à un abonné |
| `Infrastructure\Webhook\GuardedWebhookTransport` | `TransportInterface` de `symfony/webhook` | Autour de `webhook.transport` : les URL que `WebhookSender` refuse, refusées ; les échecs en `DeliveryFailed` |
| `Infrastructure\Http\DeliveryFailed` | exception, une `WebhookException` | Une livraison non confirmée, refusée, ou non signée faute de ses clés : son identifiant, l'état s'il y en a un, si elle est `retryable`, les secondes à attendre d'abord si le récepteur en demande, `retryAfter`, et la `cause`, la classe d'une erreur de transport ou de celle du magasin |
| `Infrastructure\Doctrine\DbalProcessedWebhooks` | `ProcessedWebhookRepository` | Les identifiants traités d'un récepteur dans leur table ; `forReceiver()`, `purge()` |
| `Infrastructure\Doctrine\ProcessedWebhookTable` | schéma | `phil_standard_webhooks_processed`, à clé le récepteur et l'identifiant |
| `Infrastructure\Doctrine\ProcessedWebhookSchemaListener` | écouteur Doctrine | La table dans le schéma de l'ORM |
| `Infrastructure\Messenger\PurgeProcessedWebhooksHandler` | handler Messenger | Oublie les identifiants traités depuis plus longtemps que la rétention |
| `Infrastructure\Messenger\RetryAfterSendWebhookHandler` | gestionnaire Messenger, autour de `webhook.messenger.send_handler` | La nouvelle tentative d'un `SendWebhookMessage` retardée de l'attente que demande son récepteur, dans les `max_retries` de la stratégie ; aucune pour un échec permanent |
| `Infrastructure\Scheduler\ProcessedWebhooksSchedule` | `ScheduleProviderInterface` de `symfony/scheduler` | La planification `phil_standard_webhooks` : `PurgeProcessedWebhooks` une fois par jour |
| `Infrastructure\Keys\CachedSigningKeySource` | `SigningKeySource` | Autour du magasin de `signing_key_source`, de `signing_key_secret` ou de `signing_key_ring` : ses clés gardées en mémoire `signing_key_lifetime` secondes, et le remplaçant `signing_key_grace` secondes de plus quand il échoue ; un échec non retenu |
| `Infrastructure\Keys\SymfonySecretSigningKeys` | `SigningKeySource` | Les clés d'un secret du coffre de Symfony, `signing_key_secret`, séparées par des espaces ou des sauts de ligne ; révélées à chaque appel |
| `Infrastructure\Keys\KeyRingSigningKeys` | `SigningKeySource` | Les clés d'un anneau de phil/secrets-rotation-bundle, `signing_key_ring` : chaque matériau un secret HMAC `v1`, le courant d'abord ; lues à chaque appel |
| `Infrastructure\Console\GenerateKeyCommand` | commande console | `phil:standard-webhooks:generate-key` |

Les types du protocole — `WebhookReceiver`, `VerifiedWebhook`, les clés, les exceptions — sont ceux de
`phil/standard-webhooks` : voyez sa référence (`doc/reference.md` de `phil/standard-webhooks`).
