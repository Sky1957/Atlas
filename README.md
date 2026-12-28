# Atlas

Atlas est une application web de suivi de projet : des tableaux, des listes et des cartes à glisser-déposer, pour une personne ou une équipe. Elle s’installe sur votre serveur, avec PHP 8.1 ou plus récent et une base SQLite, MySQL ou MariaDB.

![Un tableau Atlas avec ses listes et ses cartes](docs/apercu.png)

- [Fonctionnalités](#fonctionnalités)
- [Installer sur un serveur](#installer-sur-un-serveur)
- [E-mails et A2F](#e-mails-et-a2f)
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
- Diagramme de Gantt par tableau, sur douze mois : les cartes sont les tâches, les éléments de checklist sont les sous-tâches. Personne, début et fin se modifient dans le diagramme ; le statut en est déduit.
- Mise à jour en direct : ce que fait une personne apparaît en deux secondes environ chez toutes celles qui ont le tableau ouvert, sans recharger la page. Rien à régler sur le serveur.

**Automatisation et notifications**
- Règles du type « quand Léa appuie sur le bouton Je prends, ajouter l’étiquette Léa », pour une personne précise ou pour tout le monde. Une trentaine d’interactions possibles : boutons, cartes, étiquettes, membres, échéances, checklists, commentaires, pièces jointes.
- Boutons de carte qui lancent plusieurs actions d’un clic.
- Cloche de notifications : mentions, affectations, échéances proches.
- Utilisable sur téléphone, tablette et ordinateur.
- Envoi des tableaux et de l’activité vers un salon Discord.

**Équipe et administration**
- Trois rôles (administrateur, manager, membre), puis des permissions réglables pour chaque personne.
- Connexion par mot de passe, par code, ou les deux (A2F), avec une application d’authentification ou par e-mail.
- Comptes à créer, désactiver ou supprimer, avec transfert de leurs tableaux et cartes.
- Statistiques, journal d’audit exportable en CSV, entretien de la base.
- Mises à jour depuis GitHub en un clic.
- Dix thèmes, clairs et sombres, et un éditeur dans le profil pour créer le sien avec cinq couleurs. Le thème suit le compte sur tous ses appareils.
- Couleur libre pour les étiquettes, couvertures, listes, tableaux, espaces, barres du Gantt et dessins du tableau blanc. Le texte posé dessus passe seul en clair ou en foncé pour rester lisible.

## Installer sur un serveur

### Ce qu’il faut

| Besoin | Extensions PHP |
| --- | --- |
| Base SQLite | `pdo_sqlite`, `mbstring` |
| Base MySQL ou MariaDB | `pdo_mysql`, `mbstring` |
| E-mails (SMTP) | `openssl` |
| Discord | `curl` |
| Mises à jour depuis le panel admin | `curl`, `openssl`, `zip`, `tokenizer` |

PHP doit pouvoir écrire dans `data/`. Pour les mises à jour depuis le panel admin, il doit aussi pouvoir écrire dans les fichiers d’Atlas.

### Étapes

1. Copiez les fichiers sur le serveur.
2. Configurez le serveur web (voir ci-dessous) et activez HTTPS.
3. Ouvrez `/install`. Atlas demande un code : il est dans le fichier `data/install-code.php`, sur le serveur.
4. Choisissez la base, créez le compte administrateur, puis l’espace de travail.

Pour MySQL ou MariaDB, créez d’abord une base vide et un utilisateur qui y a accès. Atlas crée les tables et garde les identifiants dans `data/database.php`.

### Nginx

Commandes pour un VPS neuf sous Ubuntu 24.04, à lancer en root, avec les fichiers d’Atlas déjà copiés dans `/var/www/atlas`. Remplacez `atlas.exemple.fr` par votre domaine.

```bash
apt update
apt install -y nginx php-fpm php-cli php-sqlite3 php-mysql php-mbstring php-curl php-zip
chown -R www-data:www-data /var/www/atlas
cp /var/www/atlas/nginx-router.conf.example /etc/nginx/snippets/atlas.conf

DOMAINE=atlas.exemple.fr
V=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
printf 'upload_max_filesize = 12M\npost_max_size = 14M\n' > /etc/php/$V/fpm/conf.d/99-atlas.ini

cat > /etc/nginx/sites-available/atlas <<EOF
server {
    listen 80;
    server_name $DOMAINE;
    root /var/www/atlas;
    index index.php;
    client_max_body_size 14M;

    include snippets/atlas.conf;

    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php$V-fpm.sock;
    }
}
EOF

ln -sf /etc/nginx/sites-available/atlas /etc/nginx/sites-enabled/atlas
nginx -t && systemctl restart php$V-fpm nginx
```

Sur un serveur Nginx déjà configuré, remplacez la règle `location /` du site par **toutes** les règles de [`nginx-router.conf.example`](nginx-router.conf.example), sans toucher à la partie PHP-FPM, puis rechargez Nginx. Sans ces règles, Atlas s’ouvre quand même, mais n’importe qui peut télécharger la base dans `data/` : le panel admin affiche alors un avertissement.

### Apache

Le fichier `.htaccess` fourni contient les règles. Il faut `mod_rewrite` et `AllowOverride All` pour le dossier d’Atlas. Sur un VPS neuf sous Ubuntu 24.04, en root, avec les fichiers dans `/var/www/atlas` :

```bash
apt update
apt install -y apache2 libapache2-mod-php php-cli php-sqlite3 php-mysql php-mbstring php-curl php-zip
chown -R www-data:www-data /var/www/atlas

DOMAINE=atlas.exemple.fr
V=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
printf 'upload_max_filesize = 12M\npost_max_size = 14M\n' > /etc/php/$V/apache2/conf.d/99-atlas.ini

cat > /etc/apache2/sites-available/atlas.conf <<EOF
<VirtualHost *:80>
    ServerName $DOMAINE
    DocumentRoot /var/www/atlas
    <Directory /var/www/atlas>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
EOF

a2enmod rewrite headers
a2ensite atlas
apache2ctl configtest && systemctl restart apache2
```

### HTTPS et vérification

Si le domaine pointe directement vers le serveur, activez HTTPS avec Certbot. Derrière un proxy comme Nginx Proxy Manager, c’est lui qui gère le certificat.

```bash
apt install -y certbot python3-certbot-nginx    # avec Apache : python3-certbot-apache
certbot --nginx -d atlas.exemple.fr             # avec Apache : certbot --apache
```

Vérifiez ensuite que `https://atlas.exemple.fr/data/web.config` est refusé (404 avec Nginx, 403 avec Apache).

### Réglages propres au serveur

Créez `data/local.php` pour les réglages de cette installation. Les mises à jour ne le remplacent jamais. Par exemple, pour placer la base SQLite hors du dossier public, dans un dossier où PHP peut écrire :

```php
<?php
const DB_PATH = '/var/lib/atlas/atlas.sqlite';
```

## E-mails et A2F

### Régler l’envoi d’e-mails

Ouvrez `Panel admin > E-mails` et recopiez les réglages SMTP de votre fournisseur. Atlas envoie un essai et enregistre seulement si le serveur l’accepte. Le mot de passe SMTP est gardé dans `data/mail-config.php`.

### Choisir sa connexion

Chaque personne règle la sienne dans `Mon profil > Codes et A2F`. Elle ajoute une application d’authentification, les codes par e-mail, ou les deux, puis choisit :

| Mode | Pour se connecter |
| --- | --- |
| Mot de passe seul | Le mot de passe. L’A2F est désactivée. |
| Mot de passe + code | Les deux. C’est le plus sûr. |
| Code à la place du mot de passe | Un code suffit. Le mot de passe reste utilisable en secours. |

L’A2F donne dix codes de secours, utilisables une fois chacun. Si l’envoi d’e-mails est arrêté, les comptes qui n’ont que les codes par e-mail se connectent avec leur mot de passe seul.

### Compte bloqué

Un administrateur peut désactiver les codes d’un compte dans `Panel admin > Utilisateurs > Gérer`. Si c’est l’administrateur qui est bloqué, ajoutez cette ligne dans `data/local.php`, connectez-vous avec votre mot de passe, corrigez le réglage, puis retirez-la :

```php
const DISABLE_2FA = true;
```

## Discord

1. Dans Discord, ouvrez les paramètres du salon, puis `Intégrations > Webhooks > Nouveau webhook`, et copiez son URL.
2. Dans Atlas, ouvrez `Panel admin > Discord`, collez l’URL et cochez les tableaux à montrer.

Atlas publie un message par tableau, qu’il modifie à chaque changement, ainsi que l’activité et un rappel quotidien des échéances (cartes et sous-tâches). Les changements qui se suivent sur une même carte complètent le même message pendant cinq minutes ; un commentaire ouvre toujours un nouveau message. Le rappel part quand quelqu’un ouvre Atlas dans la journée. Discord ne peut pas modifier Atlas.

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
- A2F au choix de chaque compte, codes à usage unique et essais limités.
- Changer un mot de passe déconnecte les autres appareils du compte.

Le dossier `data/` contient la base, les pièces jointes, les mots de passe de connexion et les jetons. **Ne le publiez jamais** : le `.gitignore` l’exclut, mais un glisser-déposer sur le site de GitHub ne tient pas compte de ce fichier. Vérifiez aussi qu’une adresse comme `/data/database.php` est refusée sur votre serveur, et sauvegardez régulièrement `data/` et la base.

## Organisation des fichiers

- À la racine : `index.php` (les tableaux), `router.php` (les adresses), `config.php` (les réglages), `db.php` (la base), `functions.php` (fonctions communes, comptes et droits) et `update.php` (les mises à jour).
- Dans `assets/` : `app.css`, `app.js`, `whiteboard.js` et `icons.svg` (les icônes, dessinées pour Atlas).
- Dans `app/` : `account.php` (connexion, déconnexion, profil), `action.php` (les modifications), `admin.php`, `attachment.php`, `discord.php`, `install.php`, `mail.php` (SMTP), `theme.php` (thèmes et couleurs), `twofa.php` (codes et A2F) et `whiteboard.php`. Ces pages s’ouvrent seulement par `router.php`.

## Dépannage

**Erreur 500** : le détail est dans `php-errors.log`, à côté de la base (`data/` par défaut), ou dans le journal de PHP. Avec SQLite, la cause la plus fréquente est que PHP ne peut pas écrire dans `data/`.

**« La page n’est pas redirigée correctement »** : si le site passe par Cloudflare, ouvrez `SSL/TLS > Vue d’ensemble` et choisissez `Complet (strict)`. En mode `Flexible`, Cloudflare appelle le serveur en HTTP, qui renvoie vers HTTPS, sans fin.

**Une mise à jour est refusée** : Atlas affiche la raison dans `Panel admin > Mises à jour`. Rien n’est modifié tant que la nouvelle version n’est pas vérifiée et sauvegardée.

**Réinstaller de zéro** : supprimez `data/database.php` et la base. Tous les comptes et tableaux seront perdus.

---

Atlas est développé par The1957Dev.
