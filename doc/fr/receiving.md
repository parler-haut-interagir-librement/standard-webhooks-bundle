<!-- phil-dev source-sha256=e3bb771e77b40dd5f9bba65b5e2748020c97944f8a59a9bf42f4a1f167dc6755 -->
# Réception

Un argument de contrôleur typé `Phil\StandardWebhooks\VerifiedWebhook` est la livraison de la requête, vérifiée par le
`WebhookReceiver` configuré avant que le contrôleur ne s'exécute : l'horodatage selon la tolérance, une signature sous
les clés — rechargées une fois avant de refuser —, l'audience.

| La livraison | La réponse, avant le contrôleur |
|---|---|
| Un corps plus grand que `max_body_bytes`, 1 Mio par défaut | `413` |
| Mal formée : un en-tête absent ou illisible | `400` |
| Refusée : périmée, signée par aucune clé de confiance, destinée à une autre audience | `401`, avec la raison dans `X-Rejection-Reason` : `timestamp_outside_tolerance`, `no_valid_signature`, `audience_mismatch` |

Le corps est borné avant d'être lu en entier ou d'être haché : un `Content-Length` au-dessus de la limite reçoit `413`
avant qu'un octet soit lu, et un corps qui se révèle plus long reçoit `413` dès que l'octet au-delà de la limite est lu.
Un expéditeur, signé ou non, ne peut pas faire retenir ni hacher au point de terminaison plus que la limite. Ne relevez
`max_body_bytes` que pour un expéditeur dont les événements sont plus gros ; Standard Webhooks conseille de petites
charges utiles qui nomment ce qui a changé.

Avec phil/rate-limit-bundle installé et son canal d'abus actif, chacun de ces refus y est aussi signalé :
`standard_webhooks.too_large`, `standard_webhooks.malformed`, et `standard_webhooks.rejected` avec sa `reason`. Le canal
nomme l'expéditeur par son réseau anonymisé et journalise une ligne par client et route à chaque fenêtre, si bien qu'un
point de terminaison inondé de livraisons forgées lève une seule alerte
([phil/rate-limit-bundle](https://github.com/parler-haut-interagir-librement/rate-limit-bundle/blob/main/doc/fr/abuse.md)).

Le contrôleur revendique ensuite l'identifiant, traite l'événement et répond `2xx`, dans une même transaction : une
nouvelle tentative d'une livraison déjà traitée trouve son identifiant revendiqué, et elle est confirmée sans être
traitée deux fois.

```php
use Doctrine\DBAL\Connection;
use Phil\StandardWebhooks\{ProcessedWebhookRepository, VerifiedWebhook};
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class InvoiceWebhookController
{
    public function __construct(
        private ProcessedWebhookRepository $processed,
        private Connection $connection,
        private ClockInterface $clock,
        private Invoices $invoices,
    ) {}

    #[Route('/webhooks', methods: ['POST'])]
    public function __invoke(VerifiedWebhook $webhook): Response
    {
        $envelope = $webhook->envelope();

        if ('invoice.paid' !== $envelope->type) {
            return new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY);  // permanent: never 2xx
        }

        $this->connection->transactional(function () use ($webhook, $envelope): void {
            if ($this->processed->claim($webhook->id, $this->clock->now())) {
                $this->invoices->markPaid($envelope->data['id']);
            }
        });

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
```

Une application qui a plusieurs expéditeurs, chacun avec ses propres clés, construit un `WebhookReceiver` par
expéditeur et l'appelle depuis ses contrôleurs ; la documentation de réception de la bibliothèque
(`doc/receiving.md` de `phil/standard-webhooks`) décrit l'ordre des opérations et chaque refus. Chaque expéditeur revendique ses identifiants sous son propre récepteur,
pour que l'expéditeur qui envoie le premier l'identifiant de l'événement d'un autre ne puisse pas faire ignorer cet
événement :

```php
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\DbalProcessedWebhooks;

// The configured receiver claims under `receiver`; another sender under a name of its own.
$partner = $this->processed->forReceiver('partner');   // $this->processed: DbalProcessedWebhooks

if ($partner->claim($webhook->id, $this->clock->now())) {
    // process the partner's event
}
```

Bornez aussi le corps de ces points de terminaison, avant que le récepteur le hache : lisez-le avec une limite, comme le
fait le résolveur.

## D'un émetteur Symfony 8.2

Une application qui envoie par le composant Webhook de Symfony sans ce bundle signe selon Standard Webhooks à son
`signature_format: standard`, et ses livraisons se vérifient ici :

- son secret de `routing` est la clé de vérification du récepteur : une clé `whsec_` est la même des deux côtés ; tout
  autre secret sert d'octets bruts à l'émetteur, et le récepteur se fie alors à `whsec_` suivi de ces octets en base64 ;
- son corps est la charge utile de l'événement, à laquelle s'ajoute le nom de l'événement sous `type`. La charge utile
  est à la racine du corps, non sous `data` : `$webhook->envelope()->data` est vide, sauf si la charge utile de
  l'émetteur a sa propre clé `data` ; décodez donc `$webhook->rawBody` pour lire ses autres clés. Un `timestamp`, un
  `data` ou un `audience` à la racine, d'un autre type que celui de l'enveloppe, rend l'enveloppe illisible.

Une enveloppe illisible reçoit `400` avant le contrôleur quand un `audience` est configuré, puisque le récepteur la lit
pour vérifier le destinataire ; sinon, `$webhook->envelope()` lance `InvalidWebhookValue` dans le contrôleur.

À `legacy`, le format par défaut de l'émetteur, le corps n'a aucun `type` et la signature n'est pas celle de Standard
Webhooks : la livraison est refusée comme `no_valid_signature` (`401`). À `transitional`, l'émetteur ajoute une
signature historique et un en-tête `Webhook-Event` au corps standard ; ce récepteur ne vérifie que la signature `v1`,
horodatée, et lit le type dans le corps. Ne gardez un émetteur à `transitional` que le temps d'une migration : sa
signature historique ne porte aucun horodatage, et un récepteur qui l'accepte encore peut recevoir de nouveau la même
livraison.
