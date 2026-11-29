<!-- phil-dev source-sha256=03e0e15dfd546200f302a2a3184643fba93ad2906da776fc986ff37593a0ab56 -->
# Envoi

`WebhookSender::send()` fait une tentative d'une livraison : le corps, signé avec les clés de signature configurées à
l'heure courante, est envoyé en `POST` JSON qui ne suit aucune redirection et attend au plus dix secondes.

```php
use Phil\StandardWebhooksBundle\Infrastructure\Http\{DeliveryFailed, WebhookSender};

$body = json_encode(['type' => 'invoice.paid', 'timestamp' => $now->format(DATE_RFC3339), 'data' => ['id' => 'inv_1'], 'audience' => 'shop'], JSON_THROW_ON_ERROR);

try {
    $id = $sender->send('https://shop.example/webhooks', $body);
} catch (DeliveryFailed $failed) {
    // $failed->id: retry later with it; $failed->status: the answer, null when there was none
}
```

| Argument | Ce que c'est |
|---|---|
| `$url` | Le point de terminaison du récepteur |
| `$body` | Les octets exacts signés et envoyés |
| `$id` | `null` pour une nouvelle livraison, qui reçoit `WebhookId::generate()` ; **l'identifiant de la première tentative pour une nouvelle tentative**, pour que la déduplication du récepteur l'absorbe |
| `$headers` | Des en-têtes de plus ; `Content-Type` remplace `application/json`, les trois en-têtes de signature ne peuvent pas être remplacés |

Il retourne l'identifiant de la livraison ; il lance `DeliveryFailed` quand le récepteur répond hors de `2xx`, ne
répond pas, ou a une URL que l'expéditeur refuse. `DeliveryFailed::$retryable` dit lequel. Un `4xx` ou une URL
refusée est permanent : la même livraison échoue de la même façon. Un `5xx` ou une absence de réponse vaut une
nouvelle tentative, avec le même identifiant, selon le calendrier de l'application — une stratégie de nouvelles
tentatives de Messenger, une boîte d'envoi et un planificateur —, dans la fenêtre de déduplication du récepteur.

L'URL d'un récepteur contient souvent le secret du récepteur, dans son chemin ou sa requête, et le client HTTP écrit
l'URL dans ses erreurs de transport. Le message d'une `DeliveryFailed` garde donc chaque URL réduite à son origine —
`https://hooks.example.com`, avec le port quand il y en a un —, sur une seule ligne d'au plus 500 caractères, et
l'erreur de transport n'est pas son exception précédente : `DeliveryFailed::$cause` en nomme la classe. Un journal ou
un message Messenger en échec garde l'échec sans le secret du récepteur.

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
- enveloppe le client HTTP dans le `NoPrivateNetworkHttpClient` de Symfony, qui refuse un hôte qui se résout en une
  adresse de bouclage, privée, de lien local ou réservée, avant que rien ne soit envoyé : un `DeliveryFailed` sans
  état, dont le message dit que l'hôte `is blocked`. `allow_private_networks: true` retire la protection ; il a
  besoin de `symfony/http-client`, que le service `http_client` apporte déjà.

Validez aussi une URL quand elle est enregistrée, et ne relayez jamais le message d'un `DeliveryFailed` au tiers qui
a enregistré l'URL : il nomme le code d'état ou l'erreur de transport, ce qu'une exploration interne lirait.

Sans le service `http_client` (`framework.http_client`), `send()` lance une `LogicException` ; sans clé de signature
aussi.

## Par le composant Webhook

Le composant Webhook de Symfony envoie un `RemoteEvent` à un `Subscriber` par son service `webhook.transport`, en
direct ou mis en file comme un `SendWebhookMessage` pour Messenger. Avec `webhook_transport: true` et
`symfony/webhook` installé, le bundle signe aussi ces livraisons, selon Standard Webhooks, avec les mêmes
`signing_keys` :

```yaml
phil_standard_webhooks:
    signing_keys: ['%env(WEBHOOK_SIGNING_KEY)%']
    webhook_transport: true

webhook:
    # the event's name in the body, under "type", which the signature covers
    signature_format: standard
```

```php
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;
use Symfony\Component\Webhook\Subscriber;

$subscriber = new Subscriber('https://shop.example/webhooks', StandardWebhooksRequestSigner::SUBSCRIBER_SECRET);
$event = new RemoteEvent('invoice.paid', 'msg_2Lh7Xk', ['timestamp' => $now->format(DATE_RFC3339), 'data' => ['id' => 'inv_1']]);

$bus->dispatch(new SendWebhookMessage($subscriber, $event));   // or $transport->send($subscriber, $event)
```

Les services du composant sont décorés, non remplacés :

- son `webhook.signer` cède la place à `StandardWebhooksRequestSigner`, qui signe le corps que le composant a
  sérialisé avec chaque clé de signature configurée, à l'heure de l'horloge, avec l'identifiant de l'événement comme
  `webhook-id` : le même identifiant à chaque tentative d'un même événement, que la déduplication du récepteur
  absorbe. Les trois en-têtes de signature remplacent tout en-tête du même nom, quelle que soit sa casse ; la requête
  ne suit aucune redirection et attend au plus dix secondes ;
- son `webhook.transport` est enveloppé, au plus près du client HTTP, dans `GuardedWebhookTransport`, qui refuse les
  URL que `WebhookSender` refuse, sous les mêmes `allow_plain_http` et `allow_localhost`, et échoue avec la même
  `DeliveryFailed` : une réponse hors de `2xx` donne son état, l'absence de réponse l'erreur de transport, chaque URL
  réduite à son origine ;
- le client HTTP du transport est enveloppé dans `NoPrivateNetworkHttpClient`, sauf avec `allow_private_networks: true`
  ou si le composant le protège déjà avec `webhook.no_private_network`.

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
| Nouvelles tentatives | Le calendrier de l'application, d'après `DeliveryFailed::$retryable` | La stratégie de nouvelles tentatives de Messenger pour `SendWebhookMessage` |
| Assertions de test | Celles du client HTTP | `WebhookAssertionsTrait` |

Utilisez `WebhookSender` quand l'application construit elle-même le corps, a besoin d'autres en-têtes, ou réessaie
selon un calendrier à elle ; utilisez `webhook.transport` quand les livraisons passent déjà par Messenger, ou pour les
vérifier avec les assertions de test du composant. Les deux peuvent servir côte à côte : ils partagent les clés et la
protection.
