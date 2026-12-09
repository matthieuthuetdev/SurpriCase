# SurpriCase

Application Symfony 7.4 pour créer et partager un calendrier de l’Avent de 25 cases.

## Démarrer en local

Le projet requiert PHP 8.2 ou supérieur avec PDO MySQL, MySQL/MariaDB en local, et Composer.

```sh
composer install
symfony server:start
```

Démarre Apache et MySQL dans le panneau XAMPP. La base `calendrier_avent` et ses tables sont créées automatiquement à la première requête avec les paramètres locaux de `.env.local` (`root`, mot de passe vide par défaut). Un compte commence avec zéro calendrier. Les formules coûtent 3,99 € (Léger), 4,99 € (Standard) et 5,99 € (Pro). La commande de démonstration crée immédiatement les calendriers après la saisie des coordonnées, sans paiement. Les photos sont enregistrées sous `public/uploads/` et les données locales sont ignorées par Git.

Les e-mails sont envoyés directement par PHPMailer via SMTP pendant la requête HTTP ou la commande Console. Aucun worker ni Symfony Mailer n’est utilisé. Pour Gmail, `MAILER_DSN` utilise `smtp.gmail.com`, le port `587` et TLS. Renseigne `MAILER_USER` avec l’adresse Gmail et `MAILER_PASSWORD` avec un mot de passe d’application Google. Google exige la validation en deux étapes pour en créer un. Le fichier sendmail livré avec XAMPP utilise des valeurs d’exemple et ne suffit pas à envoyer des e-mails.

## Courriels

Un code de connexion à six chiffres expire après dix minutes. Pour envoyer les rappels quotidiens, lancer `php bin/console app:calendar:send-reminders` une fois par jour avec le planificateur de tâches du serveur. Les rappels sont envoyés aux calendriers dont l’option est activée et qui ont une adresse destinataire. Cette commande est facultative; les codes de connexion sont envoyés directement à la demande.

Pour annoncer une nouveauté aux abonnés :

```sh
php bin/console app:newsletter:send "Une nouveauté" "Le site propose désormais…"
```

## État des offres

Après la saisie des destinataires, SurpriCase crée la commande et affiche son récapitulatif ainsi que les informations de facturation à vérifier. Le bouton « Valider et payer » ouvre Stripe Checkout, qui héberge la saisie des coordonnées bancaires. La commande devient payée lorsque Stripe confirme le règlement (webhook signé ou vérification serveur de la session de retour), sans attendre le versement ultérieur des fonds sur le compte bancaire. Un e-mail confirme la réussite ou l’échec signalé par Stripe. La page d’administration conserve l’historique des tentatives et ouvre une fiche de préparation de facture avec les coordonnées à copier. L’émission et l’envoi du document restent manuels jusqu’à la configuration complète des informations légales du vendeur et de la fiscalité. En environnement test, les paiements sont fictifs et aucune facture commerciale ne doit être émise.

### Paiements de test Stripe

Installez les variables suivantes dans `.env.local` en local ou dans le gestionnaire de secrets de l’hébergeur. `PAYMENT_ENABLED` doit rester à `0` tant que le parcours et le webhook n’ont pas été validés. Pour les premiers essais, utilisez exclusivement une clé `sk_test_...` et `PAYMENT_MODE=test`.

```ini
PAYMENT_ENABLED=1
PAYMENT_MODE=test
STRIPE_SECRET_KEY=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...
```

Pour les tests en local, installez Stripe CLI puis lancez `stripe listen --forward-to http://localhost/SurpriCase/SurpriCase/public/stripe/webhook` (adaptez le chemin au dossier servi par Apache). Copiez le secret `whsec_...` affiché par la CLI dans `.env.local`. Sur le site en ligne, l’endpoint en mode test doit pointer vers `https://surpricase.fr/stripe/webhook` et écouter `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired` et `payment_intent.payment_failed`. Ajoutez ce dernier événement à la destination Stripe existante pour recevoir les e-mails d’échec des paiements par carte. Les secrets test et live sont distincts. Le code refuse les clés live : le mode réel restera bloqué tant que le vendeur, la fiscalité et l’émission des factures ne seront pas configurés et validés.

## Préparation à la mise en ligne

- Le document root du site doit viser `public/`, jamais la racine du projet. Le serveur doit fournir PHP 8.2+, `pdo_mysql`, `mbstring`, `fileinfo`, `openssl` et `mod_rewrite` (ou une configuration équivalente pour PHP-FPM).
- Copie les variables de `.env.production.example` dans le gestionnaire de secrets de l’hébergeur. Ne téléverse pas `.env.local`, `vendor/`, les sauvegardes, ou des secrets dans Git. Utilise `APP_ENV=prod`, `APP_DEBUG=0`, un `APP_SECRET` aléatoire et une base de données dédiée avec un mot de passe distinct.
- Crée la base et son utilisateur auprès de l’hébergeur. Configure `DATABASE_AUTO_CREATE=0` et `DATABASE_AUTO_MIGRATE=0` pour les requêtes HTTP. Après avoir sauvegardé la base, exécute une fois `php bin/console app:database:migrate --env=prod`, puis vide le cache de production avec `php bin/console cache:clear --env=prod`.
- Pour envoyer automatiquement les invitations programmées, configure une tâche cron qui exécute `php bin/console app:calendar:send-scheduled-invitations --env=prod` toutes les 5 minutes. Les heures sont dans le fuseau Europe/Paris. Le bouton admin peut aussi envoyer toute la file immédiatement.
- Configure HTTPS avant d’ouvrir les inscriptions. `public/uploads/` doit être accessible en écriture par PHP, sauvegardé, et persistant lors des mises à jour. Le SMTP doit également être configuré dans les variables privées pour les codes de connexion et les rappels.
- Pour transférer l’installation locale, exporte la base MySQL et copie les images de `public/uploads/` vers le nouvel hébergement avant de basculer le domaine. Les fichiers d’environnement locaux restent sur le poste.

## Commandes, paiements et factures à venir

Les migrations ajoutent les profils de facturation acheteur et vendeur, les commandes et leurs lignes tarifaires figées en centimes, les références de calendrier, les tentatives/événements de paiement, les factures et leurs lignes immuables, les statuts de transmission par e-mail, les références de facturation électronique et les copies PDF à conserver hors du répertoire public. Les montants sont en centimes EUR; le calcul de TVA est marqué `unconfigured` tant que le régime du vendeur et la règle de prix n’ont pas été configurés. Le schéma ne déclenche pas d’encaissement et aucune facture n’est émise pour les commandes de démonstration.

Avant d’émettre des factures, il faudra renseigner l’identité légale et l’adresse du vendeur, le SIREN/SIRET, le régime et les mentions de TVA, puis configurer la numérotation et les règles de taxe avec un professionnel compétent. La réforme française prévoit la réception électronique pour toutes les entreprises depuis le 1er septembre 2026 et l’émission électronique / e-reporting pour les TPE-PME au plus tard le 1er septembre 2027; le stockage de champs ne remplace pas une plateforme agréée ni la génération d’un format structuré conforme. Voir [le calendrier officiel](https://www.impots.gouv.fr/professionnel/questions/partir-de-quand-suis-je-concerne-par-la-reforme-de-la-facturation) et [les plateformes agréées](https://www.impots.gouv.fr/facturation-electronique-et-plateformes-agreees).

La publication réelle reste liée au choix d’un hébergeur, d’un domaine et aux informations légales du vendeur. Les achats restent gratuits/simulés jusqu’à l’intégration ultérieure du paiement.

## Deployment updates

Run `php update.php` from the repository root (the directory containing `.git` and the `SurpriCase` application directory). The script enables `MAINTENANCE=1` in `SurpriCase/.env.local`, pulls `main`, installs the locked Composer dependencies, runs database migrations, clears the production cache, checks the homepage over HTTPS, and then disables maintenance. You may pass another HTTPS URL and branch: `php update.php https://example.com/ feature-branch`.

The account running the script needs write access to `.env.local`, Git, Composer, PHP with cURL, and database access. If any step fails, the site stays in maintenance; fix the issue and rerun the script. Existing saved calendars, photos, and account data are preserved. Visitors interrupted while submitting a form are told to verify whether it was saved before submitting again.
