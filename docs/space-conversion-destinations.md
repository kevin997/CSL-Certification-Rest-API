# KURSA : destinations de mesure par espace

## Référence produit

[PixelYourSite](https://www.pixelyoursite.com/docs) fournit un modèle utile : plusieurs destinations, déclencheurs d’événements, tests par plateforme et paramètres de consentement. Pour le MVP KURSA, aucun JavaScript fourni par un espace n’est exécuté dans Study Room, les écrans formateur ou l’administration. [GTM](https://www.pixelyoursite.com/docs/gtm-settings-setup) est un mode de routage alternatif, pas un destinataire à dupliquer avec un envoi natif.

## Architecture cible

- Admin de l’espace : nom de destination, plateforme, ID public/règle de conversion, jeton ou secret côté serveur, événements activés, mode navigateur/serveur si pris en charge, diagnostic de test et arrêt par destination. Plusieurs lignes Meta ou autres sont possibles ; aucun partage inter-espaces.
- API : contexte d’espace vérifié et droits d’administration ; unicité espace + plateforme + destination, propriété vérifiée et audit des changements. Secrets chiffrés, jamais retournés ni logués. Autoriser uniquement les endpoints propres à chaque fournisseur et protéger les URLs en sortie.
- Événements canoniques : PageViewed, ContentViewed, LeadSubmitted, RegistrationCompleted, CheckoutStarted, PaymentConfirmed. Achat seulement après paiement confirmé, montant et devise réellement débités, pas une saisie client ni un retour navigateur. Rapprochement et livraison idempotente par événement + destination avec coupure par destination. Consentement par usage, retrait respecté et données minimisées.
- Tests : événements synthétiques Meta Test Events et équivalents, retour d’API distingué de réception dans le tableau de bord et de l’attribution. Le test ou la configuration d’une destination ne doit jamais modifier les autres.

| Priorité | Destination | Paramètres et points clés |
| --- | --- | --- |
| 1 | [Meta Pixel / CAPI](https://developers.facebook.com/documentation/ads-commerce/conversions-api/get-started) | ID dataset, jeton séparé, event_name/event_id commun quand les deux canaux sont activés, règles séparées pour les portefeuilles |
| 2 | [GA4](https://developers.google.com/analytics/devguides/collection/ga4/reference/events) | ID de mesure, secret Measurement Protocol si applicable, transaction_id pour purchase, pas d’e-mail ou téléphone |
| 2 | [Google Ads](https://support.google.com/google-ads/answer/6386790) | Action et libellé par conversion. Ne pas compter à la fois l’import GA4 et l’événement direct comme conversions principales |
| 3 | [TikTok](https://ads.tiktok.com/resources/help/article/event-deduplication) | Pixel, jeton Events API, event_id concordant entre navigateur et serveur |
| 3 | [LinkedIn](https://learn.microsoft.com/en-us/linkedin/marketing/conversions/deduplication?view=li-lms-2026-08) | Insight Tag et règles de conversion explicites ; intégration KURSA propre |
| 4 | Pinterest, Microsoft Ads, Reddit, GTM | Après validation des besoins, sans cumul du même envoi natif/GTM |

## BootCamps : étape distincte

Le troisième dataset Meta 2123955181806097 est isolé, désactivé par défaut, et son jeton doit être enregistré dans le gestionnaire de secrets du backend. Il n’est pas ajouté à la liste navigateur actuelle. Vérifier le portefeuille propriétaire et que le compte publicitaire ciblé peut utiliser ce dataset ([partage Meta](https://developers.facebook.com/docs/business-management-apis/business-asset-management/guides/business-pixel-sharing)). Les événements éligibles suivent la mesure BootCamps existante, avec date UTC de démarrage et sans accord distinct par visiteur. Pas de reprise d’achats antérieurs à cette date. Les envois actuels ne sont pas modifiés.
