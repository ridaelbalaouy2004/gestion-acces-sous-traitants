# CIMAR — Gestion des accès et de la conformité des sous-traitants

![Laravel 13](https://img.shields.io/badge/Laravel-13.x-FF2D20?logo=laravel&logoColor=white)
![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)
![Tailwind CSS 4](https://img.shields.io/badge/Tailwind_CSS-4.x-06B6D4?logo=tailwindcss&logoColor=white)
![MySQL et TiDB Cloud](https://img.shields.io/badge/MySQL-TiDB_Cloud-4479A1?logo=mysql&logoColor=white)
![S3 et Supabase Storage](https://img.shields.io/badge/Stockage-S3%20%7C%20Supabase-3ECF8E?logo=supabase&logoColor=white)
![Docker](https://img.shields.io/badge/Docker-compatible-2496ED?logo=docker&logoColor=white)

Application Laravel de gestion des accès et de la conformité documentaire des entreprises sous-traitantes, adaptée au contexte industriel de Ciments du Maroc (CIMAR). Elle centralise les dossiers des entreprises, de leurs salariés, engins et outillages, ainsi que la soumission, l'examen et l'historique des justificatifs requis.

## Sommaire

- [Fonctionnalités](#fonctionnalités)
- [Architecture et technologies](#architecture-et-technologies)
- [Installation locale](#installation-locale)
- [Configuration de production](#configuration-de-production)
- [Création du Gestionnaire Principal](#création-du-gestionnaire-principal)
- [Déploiement Docker](#déploiement-docker)
- [Tests et qualité](#tests-et-qualité)

## Fonctionnalités

### Gestionnaire Principal et Gestionnaires délégués

- Tableau de bord et suivi des dossiers des Prestataires.
- Gestion des comptes Gestionnaires, de leurs permissions granulaires et de leurs affectations aux Prestataires par le Gestionnaire Principal.
- Consultation et traitement des dossiers d'entreprises, salariés, engins et outillages selon les permissions attribuées.
- Validation, retour pour correction ou rejet des éléments soumis, avec historique des changements de workflow.
- Import, revue et validation des lignes issues des listes Excel.
- Téléchargement des documents et export ZIP des dossiers complets, soumis aux permissions correspondantes.

Le système de rôles et permissions est celui de l'application (modèles internes `Role` et `Permission`) ; le dépôt ne déclare pas Spatie Laravel Permission.

### Prestataires

- Espace authentifié pour gérer les entreprises rattachées au compte.
- Gestion des salariés, habilitations, formations, engins et outillages.
- Téléversement, consultation et téléchargement contrôlés des justificatifs, avec gestion des versions et suivi des statuts.
- Import en masse depuis des fichiers Excel et suivi de la revue des lignes.
- Notifications applicatives consultables dans l'espace connecté et alertes email pour les échéances documentaires.

Les notifications de workflow sont stockées dans la base de données. Les alertes d'expiration sont également envoyées par email. Aucun transport de diffusion temps réel (broadcast/WebSocket) n'est configuré dans le dépôt.

### Responsable Sécurité

- Tableau de bord dédié.
- Consultation des dossiers validés, des informations sur les équipes de sécurité et de leurs justificatifs, avec recherche, tri et téléchargement des documents autorisés.

## Architecture et technologies

### Backend

- PHP `^8.3` et Laravel `^13.17`.
- Eloquent ORM et migrations Laravel.
- MySQL configuré dans l'exemple d'environnement; une base MySQL compatible telle que TiDB Cloud peut être utilisée.
- Contrôles d'accès par rôles, permissions granulaires, middleware et périmètres d'affectation.
- Notifications Laravel en base de données et par email pour les alertes d'expiration.
- Traitement des fichiers Excel avec PhpSpreadsheet; export de dossiers en ZIP.

### Frontend

- Vues Blade et Laravel Vite Plugin.
- Vite 8 et Tailwind CSS 4.
- JavaScript natif sous forme de modules ES.

Alpine.js n'est pas une dépendance du `package.json` actuel et n'est pas utilisé par les scripts applicatifs recensés.

### Stockage et infrastructure

- Les documents privés utilisent le disque logique `documents_private`, piloté par `FILESYSTEM_DISK`. Le mode local conserve les fichiers dans `storage/app/private/documents`.
- Le pilote S3 est fourni par `league/flysystem-aws-s3-v3`; la configuration accepte un endpoint S3 compatible, notamment Supabase Storage. Les objets du disque privé sont configurés en visibilité privée.
- La connexion MySQL peut recevoir un certificat d'autorité SSL via `MYSQL_ATTR_SSL_CA`.
- Le `Dockerfile` s'appuie sur l'image officielle `php:8.3-apache`, installe Composer et Node.js 22, compile les assets Vite et configure Apache pour servir `public/`.
- En environnement `production`, l'application force la génération des URL en HTTPS. Configurez aussi `APP_URL` avec l'URL HTTPS publique.

## Installation locale

Prérequis : PHP 8.3 ou supérieur avec les extensions requises par Laravel et PhpSpreadsheet, Composer 2, Node.js/npm, et un serveur MySQL local (ou une autre connexion Laravel configurée).

1. Cloner le dépôt et se placer à sa racine :

   ```bash
   git clone https://github.com/ridaelbalaouy2004/gestion-acces-sous-traitants.git
   cd gestion-acces-sous-traitants
   ```

2. Installer les dépendances PHP et JavaScript :

   ```bash
   composer install
   npm install
   npm run build
   ```

3. Créer le fichier d'environnement et le configurer :

   ```bash
   cp .env.example .env
   ```

   Sous Windows PowerShell, utilisez `Copy-Item .env.example .env`. Configurez au minimum `APP_NAME`, `APP_ENV=local`, `APP_URL`, `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` et `DB_PASSWORD`. Créez au préalable une base vide pour le développement.

4. Générer la clé et préparer le schéma ainsi que les données de développement :

   ```bash
   php artisan key:generate
   php artisan migrate --seed
   ```

   Le seeder `DevelopmentUserSeeder` ne crée ses comptes de démonstration que si l'environnement Laravel est `local` ou `development`. Ces comptes sont réservés au développement; ne lancez pas le seeder de démonstration en production.

5. Démarrer le serveur de développement :

   ```bash
   php artisan serve
   ```

   Ouvrez l'URL affichée par Artisan. La route `/` redirige les utilisateurs connectés vers leur espace et les autres vers la page de connexion.

> N'exécutez `migrate --seed` que sur la base locale prévue pour le développement. Sur une base existante ou de production, vérifiez les migrations et les seeders avant toute opération.

## Configuration de production

Définissez les variables dans le gestionnaire de secrets de la plateforme d'hébergement. Ne versionnez jamais de fichier `.env`, de clé ou de mot de passe.

| Variable | Utilisation |
| --- | --- |
| `APP_ENV` | `production` pour activer le comportement HTTPS de production. |
| `APP_KEY` | Clé Laravel générée de façon sécurisée; conserver la même valeur lors des redéploiements. |
| `APP_DEBUG` | `false` en production. |
| `APP_URL` | URL publique HTTPS de l'application. |
| `DB_CONNECTION` | `mysql` pour MySQL ou TiDB Cloud. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE` | Adresse, port et nom de la base distante. |
| `DB_USERNAME`, `DB_PASSWORD` | Identifiants de connexion à fournir comme secrets. |
| `MYSQL_ATTR_SSL_CA` | Chemin du certificat CA si la connexion TLS l'exige; dans l'image Docker, le bundle système est disponible sous `/etc/ssl/certs/ca-certificates.crt`. |
| `FILESYSTEM_DISK` | `s3` pour le stockage S3 distant; `local` pour le stockage local. |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | Identifiants d'accès au stockage S3, à garder secrets. |
| `AWS_DEFAULT_REGION`, `AWS_BUCKET` | Région et nom du bucket du fournisseur. |
| `AWS_ENDPOINT` | Endpoint S3 du fournisseur; à renseigner pour Supabase Storage. |
| `AWS_USE_PATH_STYLE_ENDPOINT` | Mettre `true` pour Supabase Storage et les fournisseurs qui requièrent l'adressage path-style. |
| `AWS_URL` | URL publique éventuelle; les documents de `documents_private` restent configurés en privé. |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT` | Transport SMTP requis pour l'envoi des alertes email. |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | Identifiants SMTP, à stocker comme secrets. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Adresse et nom d'expéditeur des emails. |

Pour TiDB Cloud, utilisez les paramètres MySQL fournis par TiDB et configurez le certificat CA demandé par votre cluster. La configuration `mysql` transmet `MYSQL_ATTR_SSL_CA` à PDO lorsque l'extension `pdo_mysql` est chargée.

Pour Supabase Storage, configurez `FILESYSTEM_DISK=s3`, l'endpoint S3, le bucket, les identifiants, la région demandée par le fournisseur et `AWS_USE_PATH_STYLE_ENDPOINT=true`. Vérifiez que le bucket et les politiques d'accès correspondent à l'usage privé de l'application avant la mise en service.

## Création du Gestionnaire Principal

Après le déploiement du schéma, lancez la commande dans un terminal interactif ou une session d'administration :

```bash
php artisan app:create-admin admin@exemple.ma "Nom du Gestionnaire"
```

La commande demande le mot de passe deux fois sans l'afficher. Elle crée ou met à jour le compte, le marque comme vérifié et actif, lui attribue le rôle `gestionnaire` et toutes les permissions disponibles, puis le désigne Gestionnaire Principal si aucun principal n'existe. Si un autre Gestionnaire Principal est déjà désigné, la commande refuse de le remplacer; utilisez alors le transfert prévu dans l'application.

## Déploiement Docker

L'image compile les assets lors de la construction et vérifie la présence de `public/build/manifest.json`. Le fichier `.dockerignore` exclut notamment `.env`, `vendor`, `node_modules` et `.git`; les paramètres doivent être injectés au démarrage par la plateforme, jamais intégrés à l'image.

Construire et lancer l'image localement :

```bash
docker build -t cimar-gestion-acces .
docker run --rm --env-file .env -p 8080:80 cimar-gestion-acces
```

Le conteneur démarre Apache sur le port 80. Son script d'entrée crée le lien de stockage (sans bloquer le démarrage en cas d'échec), efface le cache de configuration, exécute `php artisan migrate --force`, puis exécute les seeders idempotents `RoleSeeder` et `PermissionSeeder`. Il ne crée pas de compte de démonstration. En production, prévoyez un stockage persistant ou distant pour les fichiers et une base distante sauvegardée. Tenez compte du fait que les migrations sont exécutées à chaque démarrage du conteneur et coordonnez les déploiements en conséquence.

## Tests et qualité

Exécuter la suite de tests :

```bash
php artisan test
```

Vérifier et corriger le formatage PHP avec Laravel Pint :

```bash
./vendor/bin/pint
```

Sous Windows PowerShell :

```powershell
vendor\bin\pint
```

Compiler les assets frontend :

```bash
npm run build
```
