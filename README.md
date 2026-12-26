# Atlas

Atlas est une application web de suivi de projet : des tableaux, des listes et des cartes à glisser-déposer, pour une personne ou une équipe. Elle s’installe sur votre PC ou votre serveur, avec PHP et une base SQLite, MySQL ou MariaDB.

![Un tableau Atlas avec ses listes et ses cartes](docs/apercu.png)

- [Fonctionnalités](#fonctionnalités)
- [Essayer sur son PC](#essayer-sur-son-pc)
- [Installer sur un serveur](#installer-sur-un-serveur)
- [Discord](#discord)
- [Mises à jour](#mises-à-jour)
- [Sécurité](#sécurité)
- [Organisation des fichiers](#organisation-des-fichiers)
- [Dépannage](#dépannage)

## Fonctionnalités

**Tableaux et cartes**
- Espaces de travail, tableaux et listes à organiser librement, favoris et archives.
- Cartes avec étiquettes, priorité, échéance, membres, checklists, commentaires et @mentions.
- Pièces jointes (10 Mo maximum par fichier) et image de couverture.
- Recherche, filtres, menu rapide au clic droit, glisser-déposer à la souris et au doigt.
- Un tableau blanc sans limite de taille par tableau.

**Automatisation et notifications**
- Règles du type « quand une carte est déplacée, ajouter une étiquette ».
- Boutons de carte qui lancent plusieurs actions d’un clic.
- Cloche de notifications : mentions, affectations, échéances proches.
- Envoi des tableaux et de l’activité vers un salon Discord.

**Équipe et administration**
- Trois rôles (administrateur, manager, membre), puis des permissions réglables pour chaque personne.
- Comptes à créer, désactiver ou supprimer, avec transfert de leurs tableaux et cartes.
- Statistiques, journal d’audit exportable en CSV, entretien de la base.
- Mises à jour depuis GitHub en un clic.
- Neuf thèmes, clairs et sombres, au choix dans le profil.

## Essayer sur son PC

Il faut PHP 8.1 ou plus récent.

**Windows** : double-cliquez sur `lancer.bat`. Il démarre Atlas et ouvre le navigateur. Si PHP n’est pas installé, il indique la commande à taper.

**Linux et macOS** : activez les extensions `pdo_sqlite` et `mbstring`, puis lancez depuis ce dossier :

```bash
php -S 127.0.0.1:8080 router.php
```

Ouvrez ensuite <http://127.0.0.1:8080>. La première fois, choisissez SQLite, créez votre compte administrateur, puis votre premier espace de travail.

`reset.bat` efface la base de test pour repartir de zéro.

## Installer sur un serveur

### Ce qu’il faut

| Besoin | Extensions PHP |
| --- | --- |
| Base SQLite | `pdo_sqlite`, `mbstring` |
| Base MySQL ou MariaDB | `pdo_mysql`, `mbstring` |
| Discord | `curl` |
| Mises à jour depuis le panel admin | `curl`, `openssl`, `zip`, `tokenizer` |

PHP doit pouvoir écrire dans `data/`. Pour les mises à jour depuis le panel admin, il doit aussi pouvoir écrire dans les fichiers d’Atlas.

### Étapes

1. Copiez les fichiers sur le serveur.
2. Configurez le serveur web (voir ci-dessous) et activez HTTPS.
3. Ouvrez `/install`. Atlas demande un code : il est dans le fichier `data/install-code.php`, sur le serveur.
4. Choisissez la base, créez le compte administrateur, puis l’espace de travail.

Pour MySQL ou MariaDB, créez d’abord une base vide et un utilisateur qui y a accès. Atlas crée les tables et garde les identifiants dans `data/database.php`.

### Apache

Le fichier `.htaccess` fourni suffit, si `mod_rewrite` est actif et que `AllowOverride All` est autorisé pour ce dossier.

### Nginx et Pterodactyl

Remplacez la règle `location /` de votre configuration par **toutes** les règles de [`nginx-router.conf.example`](nginx-router.conf.example). Elles dirigent les adresses vers `router.php` et bloquent l’accès aux données privées. Ne touchez pas à la partie PHP-FPM, puis rechargez Nginx.

Avec l’egg [`Ym0T/pterodactyl-nginx-egg`](https://github.com/Ym0T/pterodactyl-nginx-egg), les fichiers d’Atlas vont dans `/home/container/www/` et la configuration à modifier est `/home/container/nginx/conf.d/default.conf`. Redémarrez ensuite le serveur dans Pterodactyl.

### Réglages propres au serveur

Créez `data/local.php` pour les réglages de cette installation. Les mises à jour ne le remplacent jamais. Par exemple, pour placer la base SQLite hors du dossier public :

```php
<?php
const DB_PATH = '/home/container/app-data/atlas.sqlite';
```

La page d’aide se personnalise dans `help.php`, que les mises à jour ne remplacent pas non plus.

## Discord

1. Dans Discord, ouvrez les paramètres du salon, puis `Intégrations > Webhooks > Nouveau webhook`, et copiez son URL.
2. Dans Atlas, ouvrez `Panel admin > Discord`, collez l’URL et cochez les tableaux à montrer.

Atlas publie un message par tableau, qu’il modifie à chaque changement, ainsi que l’activité et un rappel quotidien des échéances. Le rappel part quand quelqu’un ouvre Atlas dans la journée. Discord ne peut pas modifier Atlas.

L’URL du webhook est un secret : toute personne qui l’a peut écrire dans le salon.

## Mises à jour

### Installer une nouvelle version

Ouvrez `Panel admin > Mises à jour`. Une pastille signale les nouvelles versions, et `Installer` fait le reste. Atlas copie d’abord les anciens fichiers et la base SQLite. Avec MySQL ou MariaDB, sauvegardez la base vous-même avant. Si Atlas a été installé avec `git clone`, utilisez `git pull`.

Tant que ce dépôt est privé, chaque installation a besoin d’un jeton GitHub. Créez un jeton « fine-grained » limité à ce dépôt, avec `Contents: Read-only`, et ajoutez-le dans `data/local.php` :

```php
<?php
const GITHUB_TOKEN = 'github_pat_...';
```

### Publier une nouvelle version

1. Augmentez `APP_VERSION` dans `config.php`, par exemple `1.1.0`.
2. Envoyez les fichiers à la racine de ce dépôt, et supprimez-y ceux qui n’existent plus. Ajoutez aussi leur nom à `OBSOLETE_FILES` dans `config.php` : les installations existantes les retireront.
3. Créez une Release avec le tag `v1.1.0`. Le numéro doit être le même, sinon Atlas refuse la mise à jour.

### Revenir en arrière

Les trois dernières sauvegardes sont dans `data/backups/`, ou à côté de la base si `DB_PATH` a été déplacé.

1. Arrêtez le serveur.
2. Recopiez le contenu de `fichiers/` par-dessus Atlas.
3. Si besoin, remplacez la base par le `atlas.sqlite` de la sauvegarde et supprimez `atlas.sqlite-wal` et `atlas.sqlite-shm`. Les changements faits depuis la sauvegarde seront perdus.

## Sécurité

- Mots de passe hachés, tentatives de connexion limitées, sessions qui expirent.
- Jeton CSRF sur chaque action et droits vérifiés par le serveur.
- Pièces jointes accessibles seulement aux personnes qui ont accès au tableau.
- Changer un mot de passe déconnecte les autres appareils du compte.

Le dossier `data/` contient la base, les pièces jointes, les mots de passe de connexion et les jetons. **Ne le publiez jamais** : le `.gitignore` l’exclut, mais un glisser-déposer sur le site de GitHub ne tient pas compte de ce fichier. Vérifiez aussi qu’une adresse comme `/data/database.php` est refusée sur votre serveur, et sauvegardez régulièrement `data/` et la base.

## Organisation des fichiers

- À la racine : `index.php` (les tableaux), `router.php` (les adresses), `config.php` (les réglages), `db.php` (la base), `functions.php` (fonctions communes, comptes et droits), `update.php` (les mises à jour) et `help.php` (la page d’aide).
- Dans `app/` : `account.php` (connexion, déconnexion, profil), `action.php` (les modifications), `admin.php`, `attachment.php`, `discord.php`, `install.php` et `whiteboard.php`. Ces pages s’ouvrent seulement par `router.php`.

## Dépannage

**Erreur 500** : le détail est dans `php-errors.log`, à côté de la base (`data/` par défaut), ou dans le journal de PHP. Avec SQLite, la cause la plus fréquente est que PHP ne peut pas écrire dans `data/`.

**La connexion tourne en boucle avec `php -S`** : la commande doit se terminer par `router.php`.

**Une mise à jour est refusée** : Atlas affiche la raison dans `Panel admin > Mises à jour`. Rien n’est modifié tant que la nouvelle version n’est pas vérifiée et sauvegardée.

**Réinstaller de zéro** : supprimez `data/database.php` et la base. Tous les comptes et tableaux seront perdus.

---

Atlas est développé par The1957Dev.
