# Weight Project

Weight Project est une application web de suivi personnel conçue pour centraliser les données qui accompagnent une évolution de poids : pesées, habitudes quotidiennes, hydratation, sommeil, alimentation et activité physique.

L’application aide à observer ses tendances et à mesurer sa progression dans le temps. Elle ne remplace pas l’avis, le diagnostic ou l’accompagnement d’un professionnel de santé.

## Fonctionnalités

- Création de compte avec une adresse e-mail et un mot de passe.
- Inscription et connexion avec Google OAuth.
- Association d’un compte Google à un compte existant.
- Profil de suivi personnel rattaché à chaque utilisateur.
- Enregistrement et consultation des pesées.
- Suivi de l’hydratation, du sommeil, des repas et de l’activité physique.
- Bilans quotidiens pour regrouper les informations d’une journée.
- Création de jalons et validation automatique lors de l’ajout d’une pesée.
- Motivations personnelles indépendantes des objectifs, classables par ordre d’importance.
- Tableau de bord synthétique.
- Projections indicatives de l’objectif et des jalons à partir de la tendance récente.
- Graphiques dédiés au poids, à l’hydratation, au sommeil, aux repas et aux bilans quotidiens.
- Génération de rapports sur une période donnée.
- Export des rapports aux formats JSON et PDF.
- Sauvegarde complète des données du profil au format JSON.
- Import d’une sauvegarde JSON avec validation du fichier avant remplacement.
- Gestion du compte : modification de l’adresse e-mail et du mot de passe, puis suppression du compte.
- Mode sombre enregistré dans les préférences de l’utilisateur.
- Interface responsive avec navigation adaptée aux appareils mobiles.
- Application web installable sur téléphone et ordinateur (PWA), avec écran hors connexion respectueux des données personnelles.
- Rappels Web Push facultatifs, désactivés par défaut et configurables par fréquence.
- 52 succès personnels, avec progression, notifications intégrées et réglages de visibilité.
- Guide facultatif « Mes premiers pas », avec 11 missions et quatre étapes.
- Page « Mon compte » organisée en quatre onglets, avec enregistrement automatique du thème, du mode des succès et des rappels.
- Suite de tests automatisés avec génération d’un rapport HTML.

## Déploiement

Le déploiement repose sur Docker et Docker Compose. Le fichier `.env` du serveur doit contenir les valeurs propres à l’environnement de production, notamment les accès à la base de données, les secrets Symfony et les identifiants Google OAuth.

Les variables spécifiques à l’authentification Google et au reverse proxy doivent notamment être renseignées ainsi :

```dotenv
GOOGLE_CLIENT_ID=votre-identifiant-google
GOOGLE_CLIENT_SECRET=votre-secret-google
GOOGLE_REDIRECT_URI=https://votre-domaine/connect/google/check
TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR
WEB_PUSH_VAPID_SUBJECT=https://votre-domaine
WEB_PUSH_VAPID_PUBLIC_KEY=votre-cle-publique
WEB_PUSH_VAPID_PRIVATE_KEY=votre-cle-privee
```

L’URI indiquée dans `GOOGLE_REDIRECT_URI` doit être ajoutée à la liste des URI de redirection autorisés du client OAuth dans Google Cloud.

Les clés Web Push doivent être générées une seule fois, puis conservées dans le `.env` du serveur. La clé privée ne doit jamais être ajoutée à Git :

```bash
docker compose exec -T php-fpm php bin/console project:notifications:generate-keys
```

Une fois le fichier `.env` de production configuré, lancer le script de déploiement depuis la racine du projet :

```bash
chmod +x deploy.sh
./deploy.sh
```

Le script :

1. démarre les conteneurs Docker ;
2. attend que MariaDB soit disponible ;
3. installe les dépendances PHP dans le conteneur `php-fpm` ;
4. exécute les migrations Doctrine ;
5. vide le cache Symfony.

Lorsque l’application est placée derrière un reverse proxy HTTPS, celui-ci doit transmettre les en-têtes `X-Forwarded-For`, `X-Forwarded-Host`, `X-Forwarded-Proto` et `X-Forwarded-Port`.

Pour envoyer les rappels arrivés à échéance, exécuter la commande suivante toutes les heures avec le planificateur du serveur :

```bash
docker compose exec -T --user www-data php-fpm php bin/console project:notifications:send --quiet
```

### Modération communautaire

Dans **Administration → Communauté**, les signalements sont regroupés par profil ou publication. Les administrateurs voient le motif et la date de chaque dépôt, sans les identités des déclarants. Les retraits administratifs conservent une trace d’unicité indépendante de l’historique.

Installer la tâche suivante toutes les heures dans le planificateur du serveur, comme pour les rappels. L’accès est rétabli dès l’échéance d’une suspension temporaire selon les autres restrictions, puis la tâche enregistre l’expiration et purge les données arrivées à terme. Elle peut être relancée sans répéter une expiration.

```bash
docker compose exec -T --user www-data php-fpm php bin/console project:community:moderation:clean --quiet
```

Les dossiers en attente sont conservés jusqu’à leur traitement. Les dossiers classés sans suite expirent après 90 jours, et les dossiers avec sanction ainsi que leurs décisions après 12 mois à compter de la fin de la sanction ou de son exécution si elle est ponctuelle. Les suspensions permanentes actives n’ont pas d’échéance. Une trace minimale d’un signalement conserve l’unicité tant que sa cible et les comptes concernés existent. La suppression d’un compte efface ses dossiers, ses décisions en tant que membre et ses signalements par cascade.

### Notifications communautaires

Renseigner `MAILER_DSN` avec le transport SMTP et `COMMUNITY_MAIL_FROM` avec une adresse d’expédition autorisée dans le fichier d’environnement du serveur. Planifier la commande suivante toutes les minutes. La file MariaDB est écrite dans la transaction métier. Le transport Symfony Mailer envoie les e-mails directement depuis cette file, sans worker Messenger supplémentaire.

```bash
docker compose exec -T --user www-data php-fpm php bin/console project:community:mail:send
```

Les échecs SMTP sont journalisés sans adresse de destinataire et réessayés avec un délai croissant. Un verrou empêche deux exécutions concurrentes d’envoyer la même ligne. Le Message-ID reste stable lors des nouvelles tentatives. Si SMTP accepte le message puis que le processus s’interrompt avant d’enregistrer le succès, une nouvelle tentative peut produire un doublon selon le serveur SMTP.

La tâche `project:community:moderation:clean` purge aussi les notifications de réactions après 90 jours. Les notifications de modération suivent la conservation de leur décision.

La sauvegarde de suivi JSON contient une section communautaire signée pour le compte et l’instance qui l’ont exportée. Elle contient les préférences et l’historique privé des objectifs. Elle n’inclut aucun contenu communautaire ni donnée de modération. Pour transférer le suivi vers un autre compte, retirer cette section avec les autres sections liées au compte. En l’absence de section communautaire, les réglages actuels sont conservés et les jalons sans correspondance certaine restent privés.

La suppression définitive du compte efface ses contributions et les références devenues inutiles. Les décisions concernant d’autres comptes restent soumises à leur durée de conservation et perdent la référence à un administrateur supprimé. Aucun historique identifiable du compte supprimé n’est archivé.

### Mise en service des succès V1

Après le déploiement et les migrations, lancer une fois `docker compose exec -T php-fpm php bin/console project:achievements:initialize --no-interaction`. La commande traite les comptes par lots et peut être relancée sans doublon. Elle n’émet aucun toast.

L’attribution rétroactive exploite les entrées et réglages conservés. Une suppression ancienne, un ancien changement de pseudo, un export, une copie Discord ou une installation sans trace ne peuvent pas être reconstitués. Le mode sombre et l’avatar personnalisé ne sont vérifiables que s’ils sont encore configurés. Quand la date exacte manque, par exemple pour une pesée rétrospective, l’attribution utilise la date de reprise.

L’installation est détectée via `appinstalled` sur les navigateurs qui le prennent en charge, ou au lancement de l’application installée en mode autonome, notamment sur iOS. Un navigateur sans installation ni signal fiable, par exemple Firefox sur ordinateur sans prise en charge PWA, ne peut pas attribuer ce succès. Le même compte peut le débloquer depuis un appareil compatible.

La section des succès d’une sauvegarde est signée pour le compte et l’instance qui l’ont exportée. Pour transférer le reste d’une sauvegarde vers un autre compte, retirer le champ facultatif `achievements` du JSON. Les compteurs et déblocages existants sont fusionnés lors d’une restauration et les anciennes sauvegardes restent acceptées.

Pour ajouter un succès, renseigner un identifiant stable, sa condition, son seuil, ses libellés, sa catégorie et son ordre dans `resources/achievements/catalog.json`. Réutiliser une condition existante ou la relier à une action dans le moteur. Pour remplacer un badge, déposer l’illustration locale et ajuster son champ `illustration` dans le catalogue. Le rendu accepte aussi un WebP.

Les tests d’intégration du lot utilisent une base dédiée avec `APP_ENV=test` et `TEST_TOKEN=_achievements_v1`. Créer cette base avec les droits du compte de test et exécuter les migrations avant de lancer PHPUnit avec ce même jeton.

### Guide « Mes premiers pas »

La migration du guide est appliquée par le déploiement habituel. Le premier affichage reprend automatiquement les succès et les données de suivi existants, sans commande supplémentaire. Les missions ignorées comptent dans l’avancement. La récompense est débloquée après confirmation de fin. Le guide est réglable depuis « Mon compte », indépendamment des succès.

La section JSON `discoveryGuide` est signée pour le compte et l’instance d’origine. Pour transférer les autres données vers un autre compte, retirer les champs facultatifs `achievements` et `discoveryGuide`.

Pour ajouter une mission, définir son identifiant stable, son étape et sa route dans `DiscoveryCatalog`. Renseigner un succès existant comme preuve ou brancher un déclencheur métier persistant si l’action est nouvelle. Conserver les identifiants déjà utilisés dans les sauvegardes.

## Fonctionnalités envisagées

- Objectifs plus détaillés avec indicateurs de progression.
- Comparaison de plusieurs périodes dans les graphiques et les rapports.
- Statistiques complémentaires pour mieux visualiser les tendances à long terme.

Cette feuille de route est indicative et pourra évoluer avec les besoins du projet.

## Technologies utilisées

- PHP
- Symfony
- Doctrine ORM
- PHPUnit
- MariaDB
- Twig
- JavaScript
- CSS
- Nginx
- Docker
- Docker Compose
- Google OAuth 2.0

## Licence

Ce projet est un outil personnel de suivi. Il n’a pas vocation à remplacer un accompagnement médical ou professionnel.
