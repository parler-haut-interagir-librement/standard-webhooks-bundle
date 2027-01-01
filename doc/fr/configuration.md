<!-- phil-dev source-sha256=1847060c3ef0b86e533fb3f42b6c378b4e1c325f66448db863f2c96122ba5ee6 -->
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
    # The name of a secret of Symfony's vault (framework.secrets) that holds the signing keys in place of
    # signing_keys, separated by spaces or line breaks, the current one first. null, the default, signs with
    # signing_keys.
    signing_key_secret: null
    # The name of a secret of phil/secrets-rotation-bundle whose key ring holds the signing keys in place of
    # signing_keys, each material a v1 HMAC secret, the current one first. null, the default, signs with signing_keys.
    signing_key_ring: null
    # How many seconds the keys of signing_key_source, signing_key_secret or signing_key_ring are kept in memory
    # before the store is asked again. 300 when left out.
    signing_key_lifetime: 300
    # How many seconds past their lifetime the last keys of the store keep signing while it fails; past them, a
    # delivery fails with a retryable DeliveryFailed. 0 fails at once; 900 when left out.
    signing_key_grace: 900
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
    # The ports deliveries may go to, 1 to 16; a list given replaces the default one. localhost, when allowed, keeps
    # any port. 80 and 443 when left out.
    allowed_ports: [80, 443]
    # Whether the webhook.transport service of symfony/webhook signs per Standard Webhooks with signing_keys, and
    # sends where WebhookSender sends, under the same allow_* and allowed_ports options; true also sets the component's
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
l'application elle-même fait confiance, comme un noyau de test à `http://localhost` avec `allow_localhost`. Avec
`webhook_transport: true`, elles protègent de la même façon les livraisons de `webhook.transport`,
`allow_private_networks` par le `webhook.no_private_network` propre au composant, dont l'application peut régler
l'`allow_list` ([sending.md](sending.md#par-le-composant-webhook)).

Avant la mise à niveau vers la 0.9, donnez dans `allowed_ports` les autres ports de vos récepteurs : sans cela, leurs
livraisons sont refusées, sans nouvelle tentative.

| Refusé à la construction | Message |
|---|---|
| Une clé que le bundle ne connaît pas | `Unrecognized option "…" under "phil_standard_webhooks"` |
| `audience: ''` | `The audience is a name, or null to accept any` |
| `tolerance: 0` | `Should be greater than or equal to 1` |
| `max_body_bytes: 0` | `Should be greater than or equal to 1` |
| `signing_key_source: ''` | `The signing_key_source is the id of a service, or null to sign with signing_keys` |
| `signing_key_lifetime: 0` | `Should be greater than or equal to 1` |
| `signing_key_secret: 'WEBHOOK-KEYS'` | `The signing_key_secret is the name of a secret, letters, digits and "_"` |
| `signing_key_grace: -1` | `Should be greater than or equal to 0` |
| Deux de `signing_keys`, `signing_key_source`, `signing_key_secret` et `signing_key_ring` | `The signing keys come from one of signing_keys, signing_key_source, signing_key_secret and signing_key_ring, not from several` |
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
l'application. Donnez à chaque récepteur sa propre clé : voyez
[Plusieurs récepteurs](sending.md#plusieurs-récepteurs).

## Les services

| Service | Ce que c'est |
|---|---|
| `Phil\StandardWebhooks\WebhookReceiver` | Public ; sur `VerificationKeyProvider`, la tolérance et l'audience |
| `Phil\StandardWebhooks\VerificationKeyProvider` | Un alias de `Phil\StandardWebhooks\FixedKeys`, les clés configurées |
| `Phil\StandardWebhooks\Signer`, `Phil\StandardWebhooks\Verifier` | Ceux de la bibliothèque |
| `Phil\StandardWebhooksBundle\Application\SigningKeys` | Les clés de signature configurées |
| `Phil\StandardWebhooksBundle\Application\SigningKeySource` | Un alias de `SigningKeys`, ou de `CachedSigningKeySource` avec `signing_key_source`, `signing_key_secret` ou `signing_key_ring` ; ce avec quoi les expéditeurs signent |
| `Phil\StandardWebhooksBundle\Infrastructure\Keys\CachedSigningKeySource` | Avec `signing_key_source`, `signing_key_secret` ou `signing_key_ring` ; le magasin, interrogé une fois par `signing_key_lifetime`, ses dernières clés le remplaçant `signing_key_grace` secondes de plus |
| `Phil\StandardWebhooksBundle\Infrastructure\Keys\SymfonySecretSigningKeys` | Avec `signing_key_secret` ; le secret, révélé par `secrets.local_vault`, sinon par `secrets.vault` |
| `Phil\StandardWebhooksBundle\Infrastructure\Keys\KeyRingSigningKeys` | Avec `signing_key_ring` ; l'anneau, lu par `KeyRings` de phil/secrets-rotation-bundle |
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
nouvelle au moins aussi longtemps.

Quand le magasin ne peut pas répondre — sa source lève une `RuntimeException` —, les dernières clés qu'il a données
continuent de signer `signing_key_grace` secondes après leur durée de vie, 900 par défaut, et le magasin est
interrogé de nouveau une fois par durée de vie entre-temps : aucune clé ne signe plus longtemps que la durée de vie et
le délai de grâce réunis après que le magasin l'a donnée pour la dernière fois. Passé ce délai, ou quand le magasin
n'a jamais répondu, la livraison n'est pas envoyée : `WebhookSender::send()`, et le signataire de
`webhook.transport`, lèvent une `DeliveryFailed` `retryable`, au `status` nul, l'exception du magasin nommée par sa
classe dans `cause` et tenue hors de la chaîne, puisque son message peut porter l'adresse ou les identifiants du
magasin. L'échec n'est pas retenu : la livraison suivante interroge de nouveau le magasin. Toute autre exception,
comme une clé mal formée, est une erreur et non une panne, et atteint l'appelant telle quelle.

### Des clés de signature dans un secret du coffre de Symfony

Avec `framework.secrets`, les clés peuvent être un secret du coffre de l'application, posé par `secrets:set` et
déployé avec le code, plutôt qu'un magasin à elle :

```bash
bin/console secrets:set WEBHOOK_SIGNING_KEYS   # whsk_current whsk_previous, separated by spaces or line breaks
```

```yaml
# config/packages/phil_standard_webhooks.yaml
phil_standard_webhooks:
    signing_key_secret: WEBHOOK_SIGNING_KEYS
```

Le bundle révèle le secret depuis `secrets.vault`, le coffre chiffré de l'environnement, une fois par
`signing_key_lifetime`, plutôt que par `%env()%`, qu'un conteneur résout une fois par processus : un travailleur voit
une nouvelle valeur du secret sans redémarrer. La clé courante vient en premier ; les autres signent à côté pendant
une rotation. Un secret absent, indéchiffrable ou sans clé est un magasin indisponible, couvert par le délai de grâce ;
une clé mal formée est refusée. Comme pour tout secret de Symfony, le coffre local, `secrets.local_vault`, passe en
premier : une valeur posée par `secrets:set --local`, ou par une variable d'environnement de ce nom, remplace le secret
sur cette machine ; celle-là est lue une fois par processus. Un gestionnaire de secrets — Vault, AWS Secrets Manager —
demande toujours une `signing_key_source` propre à l'application.

### Des clés de signature dans un anneau de phil/secrets-rotation-bundle

Avec [phil/secrets-rotation-bundle](https://github.com/parler-haut-interagir-librement/secrets-rotation-bundle), les
clés sont un secret de son inventaire, que son calendrier et ses commandes font tourner plutôt qu'une personne :

```yaml
# config/packages/phil_secrets_rotation.yaml
phil_secrets_rotation:
    secrets:
        webhooks:
            retirement: after
            retirement_window: P7D     # the time every receiver takes to learn the new key
            max_age: P90D
            placement: true            # a new key waits until the receivers are given it

# config/packages/phil_standard_webhooks.yaml
phil_standard_webhooks:
    signing_key_ring: webhooks
```

Chaque matériau de l'anneau est un secret HMAC `v1`, `whsec_` suivi de ses octets en base64 : la clé courante signe
d'abord, la clé préparée et les précédentes signent à côté, pour qu'un destinataire qui n'en connaît qu'une continue
d'accepter. Le générateur du secret doit donner de 24 à 64 octets, comme les 32 octets aléatoires par défaut. L'anneau
est lu par `KeyRings` une fois par `signing_key_lifetime`, et remplace son magasin `signing_key_grace` secondes de
plus : un anneau pas encore initialisé, ou un magasin illisible, est un magasin indisponible, couvert par la grâce.
`signing_key_ring` refuse de construire le conteneur sans `PhilSecretsRotationBundle` enregistré. Une clé publiée par
une rotation — Ed25519, `v1a` — ne se lit pas dans un anneau : sa clé publique doit atteindre les destinataires par un
document de clés.