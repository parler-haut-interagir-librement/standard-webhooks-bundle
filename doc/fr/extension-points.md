<!-- phil-dev source-sha256=b2a018a8913ddafc202e897381a68c9a1f64724ccb078369769105055ae95c44 -->
# Points d'extension

Ce qu'une application implémente, remplace, configure ou utilise. Les ports et leurs invariants sont ceux de
`phil/standard-webhooks`.

## Ports

Chacun est un alias que l'application fait pointer vers un service à elle — voyez
[Configuration](configuration.md#les-clés-qui-changent).

| Port | Fourni | Ce que fait celui de l'application |
|---|---|---|
| `Phil\StandardWebhooks\VerificationKeyProvider` | `FixedKeys`, les `verification_keys` configurées | Des clés qu'un expéditeur publie et renouvelle sans déploiement : le récepteur les recharge une fois avant de refuser une livraison ; `keys()` ne va jamais rien chercher |
| `Phil\StandardWebhooksBundle\Application\SigningKeySource`, nommée par `signing_key_source` | `SigningKeys`, les `signing_keys` configurées | Lit les clés de signature dans un magasin distant — un gestionnaire de secrets, un KMS, un coffre — ; interrogée au plus une fois par `signing_key_lifetime` |
| `Phil\StandardWebhooks\ProcessedWebhookRepository` | `DbalProcessedWebhooks`, sur `connection` | Garde les identifiants traités ailleurs ; `claim()` reste atomique dans la transaction de traitement, pour qu'une livraison soit traitée une seule fois |

## Configuration

| Option | Ce qu'elle étend |
|---|---|
| `signing_keys` | Les clés avec lesquelles l'application signe, la première étant la clé courante ; les autres signent à côté pendant une rotation |
| `signing_key_source`, `signing_key_lifetime`, `signing_key_grace` | Le service qui lit les clés de signature dans un magasin distant, combien de temps ses clés sont gardées en mémoire, et combien de temps de plus elles le remplacent quand il échoue |
| `signing_key_secret` | Le secret du coffre de Symfony qui tient les clés de signature, à la place d'un service propre à l'application |
| `signing_key_ring` | Le secret de phil/secrets-rotation-bundle dont l'anneau de clés tient les clés de signature, que ce bundle fait tourner |
| `verification_keys` | Les clés avec lesquelles les livraisons sont vérifiées |
| `tolerance`, `audience` | L'écart permis entre un horodatage et l'horloge, et le nom du récepteur |
| `connection` | Là où les identifiants traités sont gardés ; `null` pour un stockage propre à l'application |
| `processed_retention` | Combien de temps les identifiants traités sont gardés avant la purge quotidienne, au moins deux fois la tolérance |
| `scheduler.schedules.phil_standard_webhooks` (celles du Scheduler) | Avec état et la dernière exécution manquée seulement par défaut ; les options de l'application, comme un `lock_factory`, l'emportent |
| `allow_private_networks`, `allow_plain_http` | Si les livraisons peuvent aller vers des adresses privées et en HTTP simple — pour des récepteurs auxquels l'application elle-même fait confiance |
| `allowed_ports` | Les ports où peuvent aller les livraisons, 80 et 443 par défaut |
| `webhook_transport` | Si le `webhook.transport` du composant Webhook signe selon Standard Webhooks, avec `symfony/webhook` |
| `webhook.no_private_network` (celui du composant) | Activé par le bundle avec `webhook_transport` sauf avec `allow_private_networks` ; l'`allow_list`, le `subnets` ou l'`enabled` de l'application l'emporte |

## Services

| Service | Comment une application l'utilise |
|---|---|
| Un argument de contrôleur typé `VerifiedWebhook` | La livraison, vérifiée avant que le contrôleur ne s'exécute — voyez [Réception](receiving.md) |
| `Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender` | Envoie une livraison signée par `http_client` ; public — voyez [Envoi](sending.md) |
| `Phil\StandardWebhooks\WebhookReceiver` | Vérifie une livraison que l'application lit elle-même ; public |
| `webhook.transport`, avec `webhook_transport: true` | Le transport du composant Webhook, signé et protégé par le bundle ; ses abonnés portent `StandardWebhooksRequestSigner::SUBSCRIBER_SECRET` — voyez [Envoi](sending.md#par-le-composant-webhook) |
