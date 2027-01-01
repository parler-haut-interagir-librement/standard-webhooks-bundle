<!-- phil-dev source-sha256=2781fc43aac9c23e513cb90840649a61c11caca9cb833866907bcc789d57302c -->
# Journal des modifications

[English](CHANGELOG.md)

Tous les changements notables de `phil/standard-webhooks-bundle` sont consignés dans ce fichier.

Les mises à jour suivent les principes de [Keep a CHANGELOG](https://keepachangelog.com/).

## 0.9.0-alpha - 2027-01-01

### Sécurité

- `WebhookSender::send()` prend les clés d'un récepteur, `$keys`, à la place des clés communes : des récepteurs qui
  partageaient un secret `whsec_` pouvaient signer de fausses livraisons les uns aux autres. La documentation le dit
  ([plusieurs récepteurs](doc/fr/sending.md#plusieurs-récepteurs)).
- **Rupture.** Les livraisons ne vont qu'aux ports 80 et 443 : l'URL d'un tiers pouvait atteindre un autre service d'un
  hôte public. Donnez les autres dans `allowed_ports`. `localhost`, quand il est permis, garde tout port.

- Une livraison dure au plus dix secondes en tout : seul le silence du récepteur était borné, si bien qu'un récepteur
  qui répondait peu à peu pouvait retenir un worker, et les livraisons des autres avec lui.
- La documentation dit où l'URL entière d'un récepteur, et le secret qu'elle peut porter, s'écrit encore : le canal
  `http_client` des journaux, et le `SendWebhookMessage` en file. Elle promettait qu'aucun journal ne la gardait. Voir
  [le réglage de Monolog](doc/fr/sending.md).

### Modifié

- Les dépendances de développement acceptent `phil/secrets-rotation-bundle` 0.3, la version mineure qu'ouvre sa branche
  principale, en plus de la 0.2.
- La mise à niveau depuis la 0.1 conseille une sauvegarde, et dit quand le retour arrière échoue.

### Corrigé

- Avec `webhook_transport: true`, une livraison refusée pour de bon, par un `404`, un `410`, un autre `4xx` que `408` et
  `429`, une redirection ou une URL que l'expéditeur refuse, n'est plus réessayée : le gestionnaire lève
  `UnrecoverableMessageHandlingException` de Messenger, dont l'exception précédente est la `DeliveryFailed`, et le
  message va au transport des échecs.
- Un `Retry-After` dont la date n'existe pas, ou dont le jour de la semaine est faux, est ignoré, comme le dit la
  documentation : il était déplacé à un autre jour, et pouvait retenir une livraison jusqu'à un jour.

## 0.8.0-alpha - 2026-12-26

### Ajouté

- `DeliveryFailed::$retryAfter` : les secondes que le récepteur demande d'attendre par `Retry-After`, un nombre ou une
  date HTTP, pour une réponse qui vaut une nouvelle tentative ; un jour au plus, `null` quand il n'en demande pas.
  `WebhookSender` et `webhook.transport` la journalisent.
- Avec `webhook_transport: true` et `symfony/messenger` installé, la nouvelle tentative d'un `SendWebhookMessage`
  attend aussi longtemps que le récepteur le demande, au lieu du délai de la stratégie de nouvelles tentatives, dont
  `max_retries` s'applique toujours. L'échec est alors une `RecoverableMessageHandlingException`, dont l'exception
  précédente est la `DeliveryFailed`.

### Modifié

- `signing_key_ring` exige `phil/secrets-rotation-bundle` 0.2, qui ne laisse plus signer des clés qui ont fui quand une
  compromission échoue à mi-chemin ; les versions antérieures sont refusées.
- Requiert `psr/log`, que `symfony/http-kernel` apporte déjà, et `ext-ctype`, que PHP active par défaut.
- Les dépendances de développement acceptent `phil/rate-limit-bundle` 0.4, la version mineure qu'ouvre sa branche
  principale, ainsi que 0.3.3.
- Les dépendances de développement prennent `phil/secrets-rotation` 0.2, la version mineure qu'ouvre sa branche
  principale, et aucune plus ancienne.

### Corrigé

- Une `DeliveryFailed` pour une réponse `408` ou `429` est `retryable` : elle passait pour un refus permanent, et un
  récepteur qui limite son débit perdait la livraison.
- `signing_key_secret` lit le coffre local, `secrets.local_vault`, avant le coffre chiffré, comme Symfony le fait pour ses
  secrets : une clé posée par `secrets:set --local`, ou par l'environnement, était ignorée, et une machine de
  développement signait avec la clé partagée. La variable d'environnement de ce nom, quand un serveur en a une, remplace
  maintenant le secret.

## 0.7.1-alpha - 2026-12-22

### Corrigé

- Les clés de signature sont gardées pendant le temps prévu autour d'un changement d'heure, quand l'horloge est dans un
  fuseau qui en a un : l'écart était d'une heure.

## 0.7.0-alpha - 2026-12-18

### Ajouté

- `signing_key_ring` : le nom d'un secret de `phil/secrets-rotation-bundle` dont l'anneau de clés tient les clés de
  signature, chaque matériau un secret HMAC `v1`, le courant d'abord, la clé préparée et les précédentes signant à
  côté ; `KeyRingSigningKeys` le lit par `KeyRings` une fois par `signing_key_lifetime`, couvert par
  `signing_key_grace`. Une rotation du secret, par le calendrier ou les commandes de ce bundle, atteint les expéditeurs
  sans déploiement. Un seul de `signing_keys`, `signing_key_source`, `signing_key_secret` et `signing_key_ring` ; un
  anneau sans `PhilSecretsRotationBundle` enregistré est refusé à la construction.
- `signing_key_secret` : le nom d'un secret du coffre de Symfony (`framework.secrets`) qui tient les clés de
  signature, séparées par des espaces ou des sauts de ligne, la clé courante en premier ; `SymfonySecretSigningKeys`
  le révèle depuis `secrets.vault` une fois par `signing_key_lifetime`, pour qu'un travailleur en cours voie une
  nouvelle valeur sans redémarrer. Une seule option parmi `signing_keys`, `signing_key_source` et
  `signing_key_secret` ; plusieurs sont refusées à la construction.
- `signing_key_grace`, 900 secondes par défaut : quand le magasin de `signing_key_source` ou de `signing_key_secret`
  échoue, les dernières clés qu'il a données continuent de signer aussi longtemps après leur durée de vie, le magasin
  étant interrogé de nouveau une fois par durée de vie entre-temps ; 0 échoue tout de suite.
- `DeliveryFailed::unsigned()` : passé le délai de grâce, ou quand le magasin n'a jamais répondu,
  `WebhookSender::send()` et le signataire de `webhook.transport` lèvent une `DeliveryFailed` `retryable` sans code
  d'état, l'exception du magasin nommée par sa classe dans `cause` et tenue hors de la chaîne.

### Modifié

- Une `RuntimeException` du magasin des clés de signature n'atteint plus telle quelle l'appelant de
  `WebhookSender::send()` : elle devient une `DeliveryFailed` `retryable`, pour que le calendrier de nouvelles
  tentatives de l'application la couvre comme une livraison sans réponse. Les autres exceptions, comme une clé mal
  formée, atteignent toujours l'appelant telles quelles.

- `ProcessedRetention` n'a plus la propriété publique `$interval` : `before()` soustrait `$seconds`, la durée
  comparée à la tolérance.
- Les dépendances de développement prennent `phil/secrets-rotation` et `phil/secrets-rotation-bundle` 0.1, pour les
  tests de `signing_key_ring`.
- Accepte `phil/url` 0.3, la version mineure qu'ouvre sa branche principale, ainsi que 0.2.

### Sécurité

- Refuse `symfony/http-client` et `symfony/webhook` avant la 8.2.2 quand ils sont installés : le paquet s'en sert à
  l'exécution quand l'application les a, et les versions de sécurité de Symfony du 2026-12-16 corrigent les avis sur les
  versions antérieures, qui ne sont plus acceptées. Les avis corrigés : `symfony/http-client` `CVE-2026-151740` (élevé),
  `CVE-2026-149624`, `CVE-2026-149625`, `CVE-2026-149634`, `CVE-2026-149651`, `CVE-2026-149652`, `CVE-2026-151737`,
  `CVE-2026-151741` et `CVE-2026-149626` ; `symfony/webhook` `CVE-2026-149651`.

## 0.6.0-alpha - 2026-12-16

### Modifié

- Exige `phil/url` 0.2, la version mineure publiée le 2026-12-15, et aucune plus ancienne.
- Accepte `phil/standard-webhooks` 0.2, la version mineure publiée le 2026-12-16, comme la 0.1.

### Sécurité

- La purge quotidienne n'oublie plus un identifiant traité tant qu'un rejeu de sa livraison est encore accepté.
  `processed_retention` était comparée à deux fois la tolérance en secondes, un mois comptant pour 31 jours, mais la
  purge la soustrayait au calendrier : un mois depuis le 1er mars faisait 28 jours, et un jour qui traverse un
  changement de décalage horaire, 23 heures. La purge oublie maintenant les identifiants plus vieux que le même nombre
  de secondes.
- Exige `symfony/http-foundation` et `symfony/http-kernel` en 8.2.2 : les versions de sécurité de Symfony du 2026-12-16
  corrigent les avis sur les versions antérieures, qui ne sont plus acceptées. Les avis corrigés :
  `symfony/http-foundation` `CVE-2026-149603` (élevé), `CVE-2026-149628` (élevé), `CVE-2026-151726` (élevé),
  `CVE-2026-149601`, `CVE-2026-149602`, `CVE-2026-149622`, `CVE-2026-151222` et `CVE-2026-150267` ;
  `symfony/http-kernel` `CVE-2026-149617` (élevé), `CVE-2026-149618`, `CVE-2026-149623`, `CVE-2026-149630`,
  `CVE-2026-149636`, `CVE-2026-149646`, `CVE-2026-150097` et `CVE-2026-151743`.

## 0.5.0-alpha - 2026-12-11

### Ajouté

- Avec phil/rate-limit-bundle, chaque livraison que refuse `VerifiedWebhookResolver` est signalée à son canal d'abus
  commun : `standard_webhooks.too_large`, `standard_webhooks.malformed`, et `standard_webhooks.rejected` avec sa
  raison ; le canal nomme l'expéditeur par son réseau anonymisé. Le résolveur prend le rapporteur en dernier argument.

### Modifié

- Le signalement au canal commun d'abus demande `phil/rate-limit-bundle` 0.3, la première version qui a
  `AbuseReporter`.

## 0.4.2-alpha - 2026-12-08

### Ajouté

- `signing_key_source` : l'identifiant d'un service propre à l'application, un `SigningKeySource`, qui lit les clés
  de signature dans un magasin distant — un gestionnaire de secrets, un KMS, un coffre — à la place de
  `signing_keys` ; les deux à la fois sont refusés à la construction. `WebhookSender` et le signataire de
  `webhook.transport` signent avec ce qu'il rend. `CachedSigningKeySource` le lui demande au plus une fois par
  `signing_key_lifetime` secondes, 300 par défaut, garde ses clés en mémoire seulement, jamais dans un cache partagé,
  et ne retient pas un échec.
- `SigningKeySource`, le port ; `SigningKeys` l'implémente, comme sa propre source, et reste sa valeur par défaut.

### Modifié

- `WebhookSender` et `StandardWebhooksRequestSigner` reçoivent un `SigningKeySource` à la place de `SigningKeys`, qui
  en est un ; le message d'une clé de signature manquante nomme aussi `signing_key_source`.

- Exige `phil/url` 0.1.6-alpha, publiée en même temps que cette version ; les versions antérieures ne sont plus
  acceptées.

### Sécurité

- Le message d'un `DeliveryFailed` pour une livraison sans réponse montre chaque URL de l'erreur de transport avec
  `Phil\Url\ShownAddress::in()`, comme le font les autres paquets PHIL : `/…` remplace désormais le chemin, la
  requête, le fragment ou les informations d'utilisateur qui suivaient l'origine, `https://hooks.example.com/…`, et le
  message est coupé à 500 octets entre deux caractères, jamais au milieu de l'un d'eux.

## 0.4.1-alpha - 2026-12-02

### Ajouté

- `processed_retention`, `P7D` par défaut : combien de temps un identifiant traité est gardé, une durée ISO 8601 d'au
  moins deux fois la `tolerance`, puisqu'une première tentative peut être traitée jusqu'à une tolérance avant son
  horodatage et un rejeu accepté jusqu'à une tolérance après ; une durée plus courte, ou une valeur qui n'est pas une
  durée, est refusée à la construction. `ProcessedRetention` la contient.
- Avec `symfony/scheduler`, l'horaire `phil_standard_webhooks`, `ProcessedWebhooksSchedule` : une fois par jour,
  `PurgeProcessedWebhooks`, qui ne porte rien, et `PurgeProcessedWebhooksHandler`, qui oublie les identifiants traités
  il y a plus longtemps que `processed_retention`. L'horaire garde son état et n'envoie que la dernière exécution
  manquée après un arrêt, les valeurs par défaut ajoutées en tête de `scheduler.schedules` pour que celles de
  l'application l'emportent. Sans connexion, rien n'est planifié.

## 0.4.0-alpha - 2026-12-01

### Sécurité

- `webhook_transport: true` fixe le `signature_format` du composant Webhook à `standard`, ajouté en tête pour que le
  réglage propre à l'application l'emporte. Au format `legacy` par défaut du composant, le nom de l'événement voyageait
  dans un en-tête `Webhook-Event` que la signature ne couvre pas et le corps n'avait pas de `type`, si bien que les
  récepteurs de ce bundle ne pouvaient lire l'enveloppe d'une livraison envoyée par `webhook.transport`. La
  documentation décrit la réception depuis un expéditeur Symfony 8.2, dont la charge utile est à la racine du corps, et
  le fait de réserver `transitional`, qui accepte la signature ancienne sans horodatage, à une migration.

### Modifié

- `webhook_transport: true` sans `allow_private_networks` active la garde propre au composant Webhook,
  `webhook.no_private_network.enabled: true`, ajoutée en tête pour que le `no_private_network` propre à l'application
  l'emporte : son `allow_list` laisse le transport atteindre des adresses privées données, et `enabled: false` retire
  la garde. `GuardWebhookClientPass` et son service `phil_standard_webhooks.webhook_http_client` sont retirés ; le
  `webhook.http_client` du composant contient le `NoPrivateNetworkHttpClient`. `WebhookSender` garde sa propre garde.

## 0.3.0-alpha - 2026-11-29

### Ajouté

- `webhook_transport`, `false` par défaut : avec `symfony/webhook`, le `webhook.transport` du composant Webhook signe
  selon Standard Webhooks avec `signing_keys`, pour que les livraisons passent par `SendWebhookMessage` et Messenger, et
  que `WebhookAssertionsTrait` les voie dans les tests. `StandardWebhooksRequestSigner` décore `webhook.signer`, avec
  l'identifiant de l'événement comme `webhook-id` ; un abonné reçoit
  `StandardWebhooksRequestSigner::SUBSCRIBER_SECRET`, jamais une clé, et tout autre secret est refusé sans être répété.
  `GuardedWebhookTransport` décore `webhook.transport` et refuse les URL que refuse `WebhookSender`, sous les mêmes
  `allow_plain_http` et `allow_localhost`, avec le même `DeliveryFailed` ; `GuardWebhookClientPass` enveloppe son client
  HTTP dans `NoPrivateNetworkHttpClient` à moins de `allow_private_networks`. Sans `symfony/webhook`,
  `webhook_transport: true` est refusé à la construction.

### Sécurité

- `DeliveryFailed` pour une livraison sans réponse garde chaque URL de l'erreur de transport sous la forme de son
  origine seule (schéma, hôte et port), sur une ligne d'au plus 500 caractères, et ne contient plus l'erreur de
  transport comme exception précédente : le nouveau `DeliveryFailed::$cause` nomme sa classe. Le secret d'un récepteur
  dans le chemin ou la requête de son URL, que le client HTTP écrit dans ses erreurs, n'atteint plus un journal ni un
  message Messenger en échec.

### Modifié

- Les dépendances de développement demandent la dernière version mineure de chaque dépendance (`doctrine/orm` 3.8,
  `doctrine/dbal` 4.6, `doctrine/doctrine-bundle` 3.4, `symfony/http-client-contracts` 3.8).

## 0.2.0-alpha - 2026-11-20

Les identifiants traités ont pour clé le récepteur et l'identifiant, un changement de la table à
migrer, et un corps de plus de 1 Mio reçoit `413` avant d'être lu en entier. Voir
[Mise à niveau depuis la 0.1](doc/fr/storage.md#mise-à-niveau-depuis-la-01).

### Ajouté

- `receiver`, `default` par défaut : le nom du récepteur configuré, qui sépare ses identifiants traités de ceux des
  autres récepteurs, un par expéditeur, qui partagent la table ; de 1 à 64 lettres, chiffres, `_`, `.` ou `-`.
- `DbalProcessedWebhooks::forReceiver()` et `$receiver`, son deuxième argument : les identifiants d'un autre récepteur,
  sur la même connexion ; un nom qui n'en est pas un est refusé avec une `InvalidArgumentException`.
- `max_body_bytes`, 1 Mio par défaut, et `VerifiedWebhookResolver::MAX_BODY_BYTES`, son troisième argument : le plus
  grand corps lu avant qu'une livraison soit vérifiée.
- `ProcessedWebhookTable::RECEIVER_MAX_LENGTH`, `RECEIVER_PATTERN` et `DEFAULT_RECEIVER`.

### Modifié

- La table `phil_standard_webhooks_processed` a une colonne `receiver`, `VARCHAR(64)`, `'default'` par défaut, en
  `ascii_bin` sur MySQL et MariaDB, et sa clé primaire est `(receiver, id)`. La migration ajoute la colonne, que les
  lignes déjà présentes prennent comme `default`, et remplace la clé primaire ; une application qui configure un autre
  `receiver` y déplace ces lignes. `doctrine:migrations:diff` l'écrit à partir de l'écouteur de schéma ; le SQL pour
  PostgreSQL, MySQL et MariaDB se trouve dans [Mise à niveau depuis la 0.1](doc/fr/storage.md#mise-à-niveau-depuis-la-01).
- `claim()` insère le récepteur à côté de l'identifiant : `ON CONFLICT (receiver, id) DO NOTHING` sur PostgreSQL.
  `purge()` oublie les identifiants de chaque récepteur.

### Sécurité

- Les identifiants traités partageaient une seule clé pour tous les expéditeurs : un expéditeur qui devinait
  l'identifiant de l'événement d'un autre expéditeur, et l'envoyait en premier, faisait accuser réception de
  l'événement véritable sans qu'il soit jamais traité. Chaque récepteur réclame ses identifiants à part.
- Le corps d'une livraison était lu en entier et haché avant toute vérification, quelle que soit sa taille : un
  `Content-Length` au-delà de `max_body_bytes` reçoit `413` avant qu'un octet soit lu, et un corps est lu jusqu'à un
  octet au-delà de la limite, puis reçoit `413`.

## 0.1.1-alpha - 2026-11-11

### Sécurité

- `WebhookSender` lit l'URL du récepteur par `phil/url`, comme un navigateur la lit, et non plus par `parse_url()`, qui
  ne lisait que son schéma, et l'envoie sous sa forme canonique. Une URL avec un nom d'utilisateur ou un mot de passe,
  ou dont l'hôte est une adresse IP — en notation pointée, un seul nombre comme `2130706433`, IPv6 — ou un nom simple
  comme `metadata`, ou avec le port 0, est refusée avant toute requête, quelle que soit la configuration, comme un
  `DeliveryFailed` qui ne peut être réessayé.

### Ajouté

- L'option `allow_localhost`, `false` par défaut, et le `$allowLocalhost` de `WebhookSender` : `true`, en développement
  et en tests, permet à un récepteur d'être sur `localhost` ou sous `.localhost` ; il faut aussi
  `allow_private_networks`, puisque ces noms se résolvent en l'adresse de boucle locale. Une adresse IP reste refusée.

### Modifié

- `allow_private_networks: true` laisse l'expéditeur atteindre un nom d'hôte qui se résout en une adresse privée ; une
  adresse IP écrite dans l'URL est refusée tout de même. Le refus se lit `the receiver's URL is not an https URL to a
  host name`, ou `… an http or https URL to a host name` avec `allow_plain_http`.
- Le paquet exige `phil/url` 0.1.3.

## 0.1.0-alpha - 2026-11-11

### Ajouté

- `SigningKeys`, dont `fromStrings()` garde les clés hors d'une trace de pile.
- `VerifiedWebhookResolver`, qui reçoit une `ClockInterface` et le récepteur sous forme de fermeture, construit
  seulement pour un argument `VerifiedWebhook` : une clé de vérification illisible fait échouer le point d'accès du
  webhook avec une erreur de serveur, et aucune clé n'est analysée par une requête sans webhook.
- `WebhookSender`, qui reçoit une `ClockInterface` et n'envoie qu'à des URL `https`, par
  `NoPrivateNetworkHttpClient`, qui refuse les adresses de boucle locale, privées, lien-local et réservées ;
  `allow_plain_http` et `allow_private_networks` lèvent l'une ou l'autre garde. `DeliveryFailed` dit s'il peut être
  réessayé (`retryable`), avec `refused()`.
- `DbalProcessedWebhooks`, `ProcessedWebhookTable` et `ProcessedWebhookSchemaListener` ; sur MySQL et MariaDB, la
  colonne de l'identifiant est en `ascii` avec la collation binaire `ascii_bin`, pour que deux identifiants qui
  diffèrent par la casse soient deux identifiants.
- `PhilStandardWebhooksBundle`, alias d'extension `phil_standard_webhooks`, clés `signing_keys`,
  `verification_keys`, `tolerance`, `audience`, `connection`, `allow_plain_http` et `allow_private_networks` ; il
  câble le service `clock` du conteneur, sans se replier sur l'heure du système. Le protocole lui-même — en-têtes,
  clés, signatures, vérification, réception et les ports — est `phil/standard-webhooks`, sous
  `Phil\StandardWebhooks`, que le bundle exige.
- `GenerateKeyCommand`.
- La documentation dans `doc/`, un fichier par sujet, indexée par le README.
- `CONTRIBUTING.md`, `SECURITY.md` et `CODE_OF_CONDUCT.md`.
