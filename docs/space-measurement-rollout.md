# Mesure par espace : premier lot et critères de mise en service

## Configuration (premier lot)
- Intégrations → Mesure : le propriétaire peut créer, modifier et supprimer plusieurs destinations Meta dans son espace. ID immuable. Choix explicites : Lead, CompleteRegistration, InitiateCheckout, Purchase.
- L’API authentifiée déduit l’espace avec le résolveur existant ; elle n’utilise jamais un ID d’espace fourni dans le corps. Les démos sont exclues. Chaque jeton est chiffré par Laravel et ne revient jamais dans les réponses. Les brouillons n’envoient aucun événement.
- Les pixels historiques et la branche spécifique au troisième pixel BootCamps sont indépendants de ce lot.

## Activation Meta (lot suivant)
1. Vérifier le contrôle de la destination et le périmètre du jeton, puis envoyer uniquement des données synthétiques via Test Events ; ne pas présenter l’acceptation API comme une attribution.
2. Autoriser explicitement le routage par destination, événement et espace. Bloquer les collisions avec les destinations historiques pour cet espace. Vérifier la preuve de consentement applicable et la date de début. Ne pas réutiliser rétroactivement un nouveau consentement ni rejouer les achats précédents.
3. Brancher les événements sources vérifiés avec livraison dédupliquée, reprise contrôlée, diagnostics minimisés et arrêt par destination. Un achat vient d’un paiement confirmé ; valider le montant et la devise réellement débités. Ajouter un test de révocation, d’isolation, de retry et de non-régression des pixels existants.
4. Ajouter le canal navigateur par destination seulement après couverture CSP domaine, consentement et paire event_id navigateur/serveur. Pas de scripts libres en espace privé.

## Fournisseurs suivants
L’approche de configuration native s’inspire de [PixelYourSite](https://www.pixelyoursite.com/docs). Ajouter GA4 et Google Ads ensuite (sans double comptage des achats), puis TikTok et LinkedIn. Les connecteurs doivent chacun spécifier leurs identifiants publics, credentials, événements autorisés, journal de test et politique de minimisation, sans modifier le contrat métier des paiements.
