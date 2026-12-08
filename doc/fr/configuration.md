<!-- phil-dev source-sha256=a60ed5d4701007f4f1ef6335964d3dd72c20b48e5ae26684357b81481fdc64f7 -->
# Configuration

```yaml
# config/packages/phil_standard_webhooks.yaml
phil_standard_webhooks:
    # The keys this application signs with: whsk_ (v1a) or whsec_ (v1). The first is the current one; during a
    # rotation, the others sign beside it, so that receivers that know only the old key keep accepting.
    signing_keys: ['%env(WEBHOOK_SIGNING_KEY)%']
    # The id of a service of the application's own, a SigningKeySource, that reads the signing keys from a remote
    # store in place of signing_keys. null, the default, signs with signing_keys.
    signing_key_source: null
    # How many seconds the keys of signing_key_source are kept in memory before the store is asked again. 300 when
    # left out.
    signing_key_lifetime: 300
    # The keys deliveries are verified with: whpk_ (v1a) or whsec_ (v1).
    verification_keys: ['%env(PARTNER_PUBLIC_KEY)%']
    # How many seconds a delivery's timestamp may be from the clock, either way. 300 when left out.
    tolerance: 300
    # This receiver's name: an envelope must give it as its "audience". null, the default, accepts any.
    audience: shop
    # The largest body of a delivery, in bytes, read before it is verified: a larger one is answered 413 unread.
    # 1048576 (1 MiB) when left out.
    max_body_bytes: 1048576
    # The name of the configured receiver, which keys its processed ids apart from those of the other receivers, one
    # per sender, that share the table. "default" when left out.
    receiver: default
    # The Doctrine connection that keeps the processed ids; null keeps them elsewhere. "default" when left out,
    # null without DoctrineBundle.
    connection: default
    # How long a processed id is kept, an ISO 8601 duration of at least twice the tolerance; with symfony/scheduler,
    # the daily schedule phil_standard_webhooks forgets the older ones. "P7D" when left out.
    processed_retention: P7D
    # Whether deliveries may go to a loopback, private, link-local or reserved address. false when left out.
    allow_private_networks: false
    # Whether deliveries may go to an http URL rather than https only. false when left out.
    allow_plain_http: false
    # Whether deliveries may go to localhost or under .localhost, with allow_private_networks. false when left out.
    allow_localhost: false
    # Whether the webhook.transport service of symfony/webhook signs per Standard Webhooks with signing_keys, and
    # sends where WebhookSender sends, under the same allow_* options; true also sets the component's
    # signature_format to standard and, without allow_private_networks, enables its no_private_network, unless the
    # application sets its own. false when left out.
    webhook_transport: false
```

Chaque clé est facultative : une application qui ne fait que recevoir ne configure aucune clé de signature, une
application qui ne fait qu'envoyer aucune clé de vérification. **Les clés sont lues à leur première utilisation**, pas
à la construction du conteneur, pour qu'elles puissent venir de variables d'environnement ; une clé illisible fait
échouer la première livraison qui en a besoin. Les clés de vérification sont lues par la première requête dont le
contrôleur prend un argument `VerifiedWebhook`, et par aucune autre : une clé illisible fait répondre ce point de
terminaison de webhooks par une erreur serveur, jamais une autre page de l'application.

`audience` et `receiver` nomment deux choses différentes : `audience` est cette application, telle que les enveloppes la
nomment ; `receiver` est le récepteur configuré, l'unique expéditeur que ses clés vérifient, sous lequel ses
identifiants sont revendiqués.

`allow_private_networks` et `allow_plain_http` protègent l'expéditeur contre la falsification de requête côté serveur
([sending.md](sending.md#des-url-de-récepteurs-données-par-dautres)). Ne les activez que pour des récepteurs auxquels
l'application elle-même fait confiance, comme un noyau de test à `http://localhost` avec `allow_localhost`. Avec `webhook_transport: true`, elles
protègent de la même façon les livraisons de `webhook.transport`, `allow_private_networks` par le
`webhook.no_private_network` propre au composant, dont l'application peut régler l'`allow_list`
([sending.md](sending.md#par-le-composant-webhook)).

| Refusé à la construction | Message |
|---|---|
| Une clé que le bundle ne connaît pas | `Unrecognized option "…" under "phil_standard_webhooks"` |
| `audience: ''` | `The audience is a name, or null to accept any` |
| `tolerance: 0` | `Should be greater than or equal to 1` |
| `max_body_bytes: 0` | `Should be greater than or equal to 1` |
| `signing_key_source: ''` | `The signing_key_source is the id of a service, or null to sign with signing_keys` |
| `signing_key_lifetime: 0` | `Should be greater than or equal to 1` |
| `signing_key_source` à côté de `signing_keys` | `The signing keys come from signing_keys or from signing_key_source, not from both` |
| `receiver: 'shop partner'`, ou de plus de 64 octets | `The receiver is a name of 1 to 64 letters, digits, "_", "." or "-"` |
| `processed_retention: PT5M` avec `tolerance: 300` | `A retention of PT5M, 300 seconds, is shorter than twice the timestamp tolerance, 600 seconds` |
| `processed_retention: '7 days'` | `A retention is an ISO 8601 duration, such as "P7D"` |
| `webhook_transport: true` sans `symfony/webhook` | `Signing the deliveries of webhook.transport needs symfony/webhook` |

## Générer des clés

```bash
bin/console phil:standard-webhooks:generate-key        # v1a: whsk_… for the sender, whpk_… for the receivers
bin/console phil:standard-webhooks:generate-key v1     # v1: one whsec_… shared by the sender and one receiver
```

La commande affiche les clés une seule fois et ne garde rien : placez le secret dans le magasin de secrets de
l'application.

## Les services

| Service | Ce que c'est |
|---|---|
| `Phil\StandardWebhooks\WebhookReceiver` | Public ; sur `VerificationKeyProvider`, la tolérance et l'audience |
| `Phil\StandardWebhooks\VerificationKeyProvider` | Un alias de `Phil\StandardWebhooks\FixedKeys`, les clés configurées |
| `Phil\StandardWebhooks\Signer`, `Phil\StandardWebhooks\Verifier` | Ceux de la bibliothèque |
| `Phil\StandardWebhooksBundle\Application\SigningKeys` | Les clés de signature configurées |
| `Phil\StandardWebhooksBundle\Application\SigningKeySource` | Un alias de `SigningKeys`, ou de `CachedSigningKeySource` avec `signing_key_source` ; ce avec quoi les expéditeurs signent |
| `Phil\StandardWebhooksBundle\Infrastructure\Keys\CachedSigningKeySource` | Avec `signing_key_source` ; la source de l'application, interrogée une fois par `signing_key_lifetime` |
| `Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender` | Public ; sur le service `http_client` |
| `Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner` | Avec `webhook_transport: true` ; décore `webhook.signer` |
| `Phil\StandardWebhooksBundle\Infrastructure\Webhook\GuardedWebhookTransport` | Avec `webhook_transport: true` ; décore `webhook.transport`, à l'intérieur de l'enregistrement que fait le composant pour les tests |
| `webhook.http_client` | Celui du composant, avec `webhook_transport: true` et sans `allow_private_networks`, sauf si l'application désactive `webhook.no_private_network` ; le client HTTP du transport, dans `NoPrivateNetworkHttpClient` |
| `Phil\StandardWebhooks\ProcessedWebhookRepository` | Public ; un alias de `DbalProcessedWebhooks`, avec une connexion et le `receiver` configuré |
| `Phil\StandardWebhooksBundle\Infrastructure\Scheduler\ProcessedWebhooksSchedule` | Avec une connexion et `symfony/scheduler` ; la planification `phil_standard_webhooks` |
| `Phil\StandardWebhooksBundle\Infrastructure\Messenger\PurgeProcessedWebhooksHandler` | Avec la planification ; traite `PurgeProcessedWebhooks` |

## Les clés qui changent

Les clés configurées sont fixes. Pour des clés publiées par un expéditeur et récupérées — un document de clés, une
rotation sans déploiement —, écrivez un `VerificationKeyProvider` et créez un alias vers lui : le récepteur l'utilise
alors, et le recharge une fois avant de refuser une livraison. Les points d'extension de la bibliothèque
(`doc/extension-points.md` de `phil/standard-webhooks`) en montrent un.

```yaml
# config/services.yaml
services:
    App\Webhook\PublishedKeyProvider: ~
    Phil\StandardWebhooks\VerificationKeyProvider: '@App\Webhook\PublishedKeyProvider'
```

Il en va de même pour `Phil\StandardWebhooks\ProcessedWebhookRepository`, pour garder les identifiants traités
ailleurs.

### Des clés de signature dans un magasin distant

Pour des clés de signature gardées dans un gestionnaire de secrets, un KMS ou un coffre, et renouvelées là sans
déploiement, écrivez une `Phil\StandardWebhooksBundle\Application\SigningKeySource` et nommez son service dans
`signing_key_source`, à la place de `signing_keys`. `WebhookSender` et, avec `webhook_transport: true`,
`webhook.transport` signent avec ce qu'elle rend, la clé courante en premier.

```php
namespace App\Webhook;

use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;

final readonly class VaultSigningKeys implements SigningKeySource
{
    public function __construct(private VaultClient $vault)
    {
    }

    public function signingKeys(): SigningKeys
    {
        // The current key first, then those that still sign during a rotation.
        return SigningKeys::fromStrings($this->vault->read('webhooks/signing-keys'));
    }
}
```

```yaml
# config/packages/phil_standard_webhooks.yaml
phil_standard_webhooks:
    signing_key_source: App\Webhook\VaultSigningKeys
    signing_key_lifetime: 300
```

Le bundle interroge la source au plus une fois par `signing_key_lifetime` secondes de chaque processus, et garde ses
clés **en mémoire seulement**, jamais dans un cache partagé, où elles survivraient au processus. Une rotation atteint
donc un travailleur en cours dans un délai d'une durée de vie : gardez l'ancienne clé en signature à côté de la
nouvelle au moins aussi longtemps. Quand le magasin ne peut pas répondre, son exception atteint l'appelant de
`WebhookSender::send()`, et non une `DeliveryFailed`, puisque aucun récepteur n'a été sollicité ; la livraison n'est
pas envoyée, l'échec n'est pas retenu, et l'application réessaie selon son propre calendrier.
