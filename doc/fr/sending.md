<!-- phil-dev source-sha256=9b4dee3c6f199304a4933e03ba1d18b8f4b55f512aa66c29809eb03a043fda3d -->
# Envoi

`WebhookSender::send()` fait une tentative d'une livraison : le corps, signé avec les clés de signature configurées à
l'heure courante, est envoyé en `POST` JSON qui ne suit aucune redirection et dure au plus dix secondes, quel que
soit le rythme du récepteur.

```php
use Phil\StandardWebhooksBundle\Infrastructure\Http\{DeliveryFailed, WebhookSender};

$body = json_encode(['type' => 'invoice.paid', 'timestamp' => $now->format(DATE_RFC3339), 'data' => ['id' => 'inv_1'], 'audience' => 'shop'], JSON_THROW_ON_ERROR);

try {
    $id = $sender->send('https://shop.example/webhooks', $body);
} catch (DeliveryFailed $failed) {
    // $failed->id: retry later with it; $failed->status: the answer, null when there was none
    // $failed->retryable: whether to retry; $failed->retryAfter: the seconds to wait first, null when not asked
}
```

| Argument | Ce que c'est |
|---|---|
| `$url` | Le point de terminaison du récepteur |
| `$body` | Les octets exacts signés et envoyés |
| `$id` | `null` pour une nouvelle livraison, qui reçoit `WebhookId::generate()` ; **l'identifiant de la première tentative pour une nouvelle tentative**, pour que la déduplication du récepteur l'absorbe |
| `$headers` | Des en-têtes de plus ; `Content-Type` remplace `application/json`, les trois en-têtes de signature ne peuvent pas être remplacés |
| `$keys` | Les `SigningKeys` propres au récepteur, à la place des clés communes : voyez [Plusieurs récepteurs](#plusieurs-récepteurs) |

Il retourne l'identifiant de la livraison ; il lance `DeliveryFailed` quand le récepteur répond hors de `2xx`, ne répond
pas, ou a une URL que l'expéditeur refuse, ou quand le magasin des clés de signature échoue au-delà de leur délai de
grâce. `DeliveryFailed::$retryable` dit lequel. Un `4xx` autre que `408` et `429`, ou une URL refusée, est permanent : la
même livraison échoue de la même façon. Un `408`, un `429`, un `5xx`, une absence de réponse ou des clés indisponibles
valent une nouvelle tentative, avec le même identifiant, selon le calendrier de l'application — une stratégie de
nouvelles tentatives de Messenger, une boîte d'envoi et un planificateur —, dans la fenêtre de déduplication du
récepteur.

### L'attente que demande un récepteur

Un récepteur qui limite son débit, ou qui est en panne pour un moment, peut dire quand revenir par `Retry-After`, en
nombre de secondes ou en date HTTP. `DeliveryFailed::$retryAfter` la donne en secondes pour une réponse qui vaut une
nouvelle tentative : ne réessayez pas plus tôt. Elle est nulle quand l'en-tête est absent ou illisible, ou ne demande
aucune attente, et d'un jour au plus, pour qu'un récepteur ne puisse pas laisser ses livraisons des années dans une
file. Une date qui n'existe pas, ou dont le jour de la semaine est faux, est illisible.

```php
$delay = max($schedule->delay($attempt), $failed->retryAfter ?? 0);
```

Chaque attente est journalisée au niveau `notice` par le service `logger`, quand l'application en a un, avec
l'identifiant de la livraison, le code d'état et les secondes ; ni l'URL du récepteur ni l'en-tête tel qu'il a été
reçu ne le sont.

L'URL d'un récepteur contient souvent le secret du récepteur, dans son chemin ou sa requête, et le client HTTP écrit
l'URL dans ses erreurs de transport. Le message d'une `DeliveryFailed` montre donc chaque URL comme
`Phil\Url\ShownAddress`, par sa seule origine — `https://hooks.example.com/…`, avec le port quand il y en a un, `/…`
tenant lieu de ce qui suivait —, sur une seule ligne d'au plus 500 octets, et l'erreur de transport n'est pas son
exception précédente : `DeliveryFailed::$cause` en nomme la classe. L'échec, où qu'il soit journalisé ou
gardé, ne répète jamais le secret du récepteur.

Deux autres endroits contiennent l'URL entière. Le client HTTP de Symfony l'écrit au niveau `info`, sur le canal
`http_client`, à chaque requête et à chaque réponse : exclure ce canal des gestionnaires qui gardent les journaux, y
compris ceux qui écrivent toutes les lignes dès qu'une erreur survient. Et avec
[`webhook.transport`](#par-le-composant-webhook), un `SendWebhookMessage` en file ou en échec porte l'abonné, URL
comprise : qui lit la file, ou le transport des échecs, la lit.

```yaml
# config/packages/monolog.yaml
when@prod:
    monolog:
        handlers:
            main:
                channels: ['!event', '!http_client']
```

## Des URL de récepteurs données par d'autres

L'URL d'un récepteur est d'habitude enregistrée par un tiers — un abonné, une boutique partenaire. Utilisée telle
quelle, elle permettrait à ce tiers de faire envoyer par l'application des requêtes à l'intérieur de son propre
réseau : vers un point de terminaison de métadonnées d'infonuagique (`169.254.169.254`), vers un service interne, le
code d'état ou l'erreur de transport revenant comme réponse. L'expéditeur, par conséquent :

- n'envoie qu'à des URL `https` ; un autre schéma donne un `DeliveryFailed` sans nouvelle tentative possible,
  `the receiver's URL is not an https URL to a host name`. `allow_plain_http: true` accepte aussi `http` ;
- lit l'URL avec phil/url, comme un navigateur la lit, et l'envoie sous sa forme canonique : une URL avec un nom
  d'utilisateur ou un mot de passe, ou dont l'hôte est une adresse IP (avec des points, en un seul nombre comme
  `2130706433`, en IPv6) ou un seul nom comme `metadata`, est refusée de la même façon, avant toute requête, quelle
  que soit la configuration. Nommez un récepteur du réseau interne par un nom d'hôte, `hooks.internal.example`.
  `localhost` et les noms sous `.localhost` sont aussi refusés à moins de `allow_localhost: true`, pour un récepteur
  du poste de développement, qui a alors aussi besoin de `allow_private_networks: true` ;
- n'envoie qu'aux ports 80 et 443, pour que l'URL ne puisse pas atteindre un autre service d'un hôte public ;
  `allowed_ports: [443, 8443]` remplace la liste. Un autre port est refusé de la même façon, `the receiver's URL names a
  port that is not allowed`. `localhost`, quand il est permis, garde tout port ;
- enveloppe le client HTTP dans le `NoPrivateNetworkHttpClient` de Symfony, qui refuse un hôte qui se résout en une
  adresse de bouclage, privée, de lien local ou réservée, avant que rien ne soit envoyé : un `DeliveryFailed` sans
  état, dont le message dit que l'hôte `is blocked`. `allow_private_networks: true` retire la protection ; il a
  besoin de `symfony/http-client`, que le service `http_client` apporte déjà.

Validez aussi une URL quand elle est enregistrée, et ne relayez jamais le message d'un `DeliveryFailed` au tiers qui
a enregistré l'URL : il nomme le code d'état ou l'erreur de transport, ce qu'une exploration interne lirait.

Sans le service `http_client` (`framework.http_client`), `send()` lance une `LogicException` ; sans clé de signature
aussi. Les clés de signature peuvent venir d'un magasin distant, ou d'un secret du coffre de Symfony, plutôt que de
`signing_keys` : voyez
[Configuration](configuration.md#des-clés-de-signature-dans-un-magasin-distant).

## Plusieurs récepteurs

Chaque livraison est signée avec les mêmes `signing_keys`, quel que soit son destinataire, à moins d'en donner d'autres à
`send()`. **Ne donnez jamais un même secret `whsec_` à deux récepteurs** : chacun pourrait signer une fausse livraison à
l'autre. Donnez à chaque récepteur sa propre clé par `$keys`. Lisez-la dans votre coffre au moment d'envoyer, jamais dans
le message :

```php
use Phil\StandardWebhooksBundle\Application\SigningKeys;

$sender->send($receiverUrl, $body, $id, keys: SigningKeys::fromStrings([$receiverKey]));
```

Avec une clé `whsk_` commune à plusieurs, un récepteur ne peut pas signer, mais il peut transmettre telle quelle une
livraison reçue, et l'autre l'accepte tant que son horodatage est dans la tolérance. Mettez une `audience` dans le corps,
différente pour chaque récepteur, et que chacun exige la sienne. `webhook.transport` signe toujours avec les clés
communes : une clé dans un `Subscriber` voyagerait avec chaque message en file. Employez-y une clé `whsk_` et une
`audience`.

## Par le composant Webhook

Le composant Webhook de Symfony envoie un `RemoteEvent` à un `Subscriber` par son service `webhook.transport`, en
direct ou mis en file comme un `SendWebhookMessage` pour Messenger. Avec `webhook_transport: true` et
`symfony/webhook` installé, le bundle signe aussi ces livraisons, selon Standard Webhooks, avec les mêmes
`signing_keys`, ou la même `signing_key_source` :

```yaml
phil_standard_webhooks:
    signing_keys: ['%env(WEBHOOK_SIGNING_KEY)%']
    webhook_transport: true
```

```php
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;
use Symfony\Component\Webhook\Subscriber;

$subscriber = new Subscriber('https://shop.example/webhooks', StandardWebhooksRequestSigner::SUBSCRIBER_SECRET);
$event = new RemoteEvent('invoice.paid', 'msg_2Lh7Xk', ['timestamp' => $now->format(DATE_RFC3339), 'data' => ['id' => 'inv_1'], 'audience' => 'shop']);

$bus->dispatch(new SendWebhookMessage($subscriber, $event));   // or $transport->send($subscriber, $event)
```

`webhook_transport: true` règle le `signature_format` du composant (`webhook.signature_format`, ou
`framework.webhook.signature_format`) à `standard` : le composant met alors le nom de l'événement dans le corps, sous
le `type` qu'un récepteur exige et que la signature couvre, et n'envoie aucun en-tête `Webhook-Event`, qu'aucune
signature ne couvrirait. Le réglage est ajouté en tête, de sorte que le `signature_format` de l'application l'emporte :

| Le `signature_format` de l'application | Ce que reçoivent les récepteurs |
|---|---|
| Aucun | `standard` : la charge utile à la racine du corps, avec `type` |
| `transitional` | Le même corps, et un en-tête `Webhook-Event` à côté |
| `legacy` | Aucun `type` : un récepteur de ce bundle ne peut pas lire l'enveloppe ([Réception](receiving.md#dun-émetteur-symfony-82)) |

La valeur est lue avant la fusion de la configuration : donnez `webhook_transport` en booléen, non en paramètre ni en
variable d'environnement. Le signataire du bundle remplace la signature du composant par la sienne quel que soit le
format, de sorte qu'un récepteur bâti sur l'analyseur de requêtes de Symfony vérifie ces livraisons à `standard` ou à
`transitional`. Ne gardez un récepteur à `transitional` que le temps d'une migration : il accepte aussi la signature
historique, qui ne porte aucun horodatage et peut être rejouée.

Les services du composant sont décorés, non remplacés :

- son `webhook.signer` cède la place à `StandardWebhooksRequestSigner`, qui signe le corps que le composant a
  sérialisé avec chaque clé de signature configurée, à l'heure de l'horloge, avec l'identifiant de l'événement comme
  `webhook-id` : le même identifiant à chaque tentative d'un même événement, que la déduplication du récepteur
  absorbe. Les trois en-têtes de signature remplacent tout en-tête du même nom, quelle que soit sa casse ; la requête
  ne suit aucune redirection et dure au plus dix secondes ;
- son `webhook.transport` est enveloppé, au plus près du client HTTP, dans `GuardedWebhookTransport`, qui refuse les
  URL que `WebhookSender` refuse, sous les mêmes `allow_plain_http`, `allow_localhost` et `allowed_ports`, et échoue avec la même
  `DeliveryFailed` : une réponse hors de `2xx` donne son état, l'absence de réponse l'erreur de transport, chaque URL
  réduite à son origine ;
- avec `symfony/messenger` installé, son `webhook.messenger.send_handler` est enveloppé dans
  `RetryAfterSendWebhookHandler` : quand le récepteur demande [une attente](#lattente-que-demande-un-récepteur), la
  nouvelle tentative du message est retardée d'autant, au lieu du délai de la stratégie de nouvelles tentatives, dont
  `max_retries` borne toujours les tentatives. Le gestionnaire échoue alors avec la
  `RecoverableMessageHandlingException` de Messenger, dont l'exception précédente est la `DeliveryFailed`. Un échec qui
  n'est pas `retryable` n'est pas réessayé : le gestionnaire échoue avec `UnrecoverableMessageHandlingException`, et le
  message va tout de suite au transport des échecs, d'où `messenger:failed:retry` peut le renvoyer. Sans transport des
  échecs, Messenger le retire et le journalise au niveau `critical`. Un hôte qui mène à une adresse privée est réessayé,
  car son adresse peut changer ;
- sauf avec `allow_private_networks: true`, la protection propre au composant est activée,
  `webhook.no_private_network.enabled: true` : son `webhook.http_client` enveloppe le client HTTP du transport dans
  `NoPrivateNetworkHttpClient`, qui refuse un hôte qui se résout en une adresse de bouclage, privée, de lien local ou
  réservée avant tout envoi, un `DeliveryFailed` sans état dont le message dit que l'hôte `is blocked`.

La protection est ajoutée en tête comme `signature_format`, de sorte que le `no_private_network` de l'application
l'emporte. Son `allow_list` laisse le transport joindre des adresses données, en notation CIDR, pendant que toute autre
adresse privée reste refusée ; son `subnets` remplace la liste des sous-réseaux privés :

```yaml
webhook:
    no_private_network:
        allow_list: ['10.20.0.0/16']   # the internal receivers, and no other private address
```

`allow_private_networks` est lu avant la fusion de la configuration, comme `webhook_transport` : donnez-le en booléen.
Toute autre valeur, un paramètre ou une variable d'environnement, garde la protection. `WebhookSender` n'est pas celui
du composant : il garde son propre `NoPrivateNetworkHttpClient`, que l'`allow_list` du composant n'atteint pas.

**Le secret de l'abonné n'est jamais une clé.** Un `SendWebhookMessage` voyage sérialisé dans le transport de
Messenger, abonné et secret compris : chaque abonné reçoit `StandardWebhooksRequestSigner::SUBSCRIBER_SECRET`, un nom
qui dit que les livraisons sont signées avec `signing_keys`, et tout autre secret est refusé par une `LogicException`
qui ne le répète pas. L'identifiant de l'événement doit être un identifiant de webhook (`WebhookId`), vérifié avant
toute requête.

Le composant enregistre chaque livraison pour les tests avant que la protection ne la voie, de sorte que
`assertWebhookSent()` et `assertWebhookCount()` de `WebhookAssertionsTrait` voient toutes les livraisons envoyées, y
compris les refusées.

### Lequel utiliser

| | `WebhookSender` | `webhook.transport` |
|---|---|---|
| Requiert | `symfony/http-client` | `symfony/webhook`, `webhook_transport: true` |
| Entrée | Les octets exacts à signer et à envoyer | Un `RemoteEvent`, sérialisé en JSON par le composant |
| Identifiant de livraison | Généré, ou celui de la première tentative pour une nouvelle tentative | L'identifiant de l'événement |
| Nouvelles tentatives | Le calendrier de l'application, d'après `DeliveryFailed::$retryable` et `$retryAfter` | La stratégie de nouvelles tentatives de Messenger pour `SendWebhookMessage`, son délai remplacé par l'attente que demande le récepteur ; aucune pour un échec permanent |
| Assertions de test | Celles du client HTTP | `WebhookAssertionsTrait` |

Utilisez `WebhookSender` quand l'application construit elle-même le corps, a besoin d'autres en-têtes, ou réessaie
selon un calendrier à elle ; utilisez `webhook.transport` quand les livraisons passent déjà par Messenger, ou pour les
vérifier avec les assertions de test du composant. Les deux peuvent servir côte à côte : ils partagent les clés et la
protection.
