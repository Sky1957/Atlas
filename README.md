# Atlas

![Logo d’Atlas](docs/logo.svg)

Atlas est une application web de suivi de projet : des tableaux, des listes et des cartes à glisser-déposer, pour une personne ou une équipe. Elle s’installe sur votre serveur et vos données y restent.

![Un tableau Atlas avec quatre listes, des cartes colorées, des étiquettes et des échéances](docs/apercu.png)

- **Simple à héberger** : PHP 8.1 ou plus récent, avec une base SQLite, MySQL ou MariaDB. Ni framework, ni Composer, ni Node.
- **En direct** : les changements d’une personne apparaissent chez les autres en deux secondes environ.
- **Sur tous les écrans** : ordinateur, tablette et téléphone.
- **En français**.

## Sommaire

- [Visite guidée](#visite-guidée)
- [Toutes les fonctionnalités](#toutes-les-fonctionnalités)
- [Installation](#installation)
- [Configuration](#configuration)
- [E-mails et A2F](#e-mails-et-a2f)
- [Discord](#discord)
- [Mises à jour](#mises-à-jour)
- [Sauvegardes](#sauvegardes)
- [Sécurité](#sécurité)
- [Dépannage](#dépannage)
- [Organisation des fichiers](#organisation-des-fichiers)
- [Licence](#licence)

## Visite guidée

### La connexion

La page prend les couleurs du thème choisi. On se connecte avec un mot de passe, un code ou les deux.

![La page de connexion, avec le logo en grand à gauche et le formulaire à droite](docs/connexion.png)

### L’accueil

Chaque tableau s’affiche en miniature, avec ses listes, son avancement, ses membres et sa prochaine échéance. À côté : les cartes qui vous sont confiées, les plus pressées d’abord, et l’activité récente.

![La page d’accueil d’un espace, avec les tableaux en miniature, les cartes de la personne et l’activité récente](docs/accueil.png)

### Les cartes

Une carte contient une description, des membres, des étiquettes, des dates, des checklists, des pièces jointes et des commentaires avec @mentions.

![Une carte ouverte avec sa description, sa checklist et ses commentaires](docs/carte.png)

### Le diagramme de Gantt

Les cartes sont les tâches, les éléments de checklist sont les sous-tâches. La personne, le début et la fin se modifient directement dans le diagramme ; le statut en est déduit.

![Le diagramme de Gantt d’un tableau sur douze mois](docs/gantt.png)

### Le tableau blanc

Chaque tableau a une surface de dessin sans limite de taille : notes, textes, formes, flèches, dessin à main levée et images. Elle s’exporte en PNG.

![Un tableau blanc avec des notes, des flèches et des formes](docs/tableau-blanc.png)

### Le menu d’une liste

Tout ce qui concerne une liste est au même endroit, avec sa couleur et ses automatisations.

![Le menu d’une liste ouvert, avec ses actions, ses couleurs et ses automatisations](docs/menu-liste.png)

### L’automatisation

Les règles agissent toutes seules, pour une personne précise ou pour tout le monde. Par exemple : « quand Léa appuie sur le bouton Je prends, ajouter l’étiquette Design ». Les boutons de carte lancent plusieurs actions d’un clic.

![La fenêtre Automatisation avec deux règles actives](docs/automatisation.png)

### Les couleurs et les thèmes

Le sélecteur de couleur d’Atlas est le même partout : tableaux, listes, étiquettes, couvertures, espaces, tableau blanc et thèmes. Le texte posé sur une couleur passe seul en clair ou en foncé pour rester lisible.

![Le sélecteur de couleur ouvert sur la couleur d’une liste](docs/couleurs.png)

Dix thèmes sont fournis, clairs et sombres. Un éditeur, dans le profil, permet de créer le sien avec cinq couleurs. Le thème suit le compte sur tous ses appareils.

![Les dix thèmes et l’éditeur de thème](docs/themes.png)

![Le même tableau avec le thème sombre Nuit polaire](docs/theme-sombre.png)

### Le panel admin

Statistiques, comptes, permissions, sécurité, e-mails, Discord et mises à jour se règlent depuis le site.

![La vue d’ensemble du panel admin](docs/admin.png)

![La liste des comptes dans le panel admin](docs/utilisateurs.png)

### Sur téléphone

![Un tableau et une carte sur téléphone](docs/telephone.png)

## Toutes les fonctionnalités

**Tableaux et cartes**
- Espaces de travail, tableaux et listes à organiser librement, favoris et archives.
- Menu de chaque liste : la copier, la déplacer, déplacer ou archiver toutes ses cartes, choisir sa couleur.
- Listes à réduire, à épingler ou à suivre, chacun pour soi.
- Étiquettes, priorité, dates, membres, checklists, commentaires et @mentions.
- Pièces jointes (10 Mo maximum par fichier) et image de couverture, à recadrer à la souris, au doigt ou au clavier.
- Recherche (`Ctrl+K`), filtres, menu rapide au clic droit, glisser-déposer à la souris et au doigt.
- Diagramme de Gantt et tableau blanc pour chaque tableau.
- Mise à jour en direct, sans rien régler sur le serveur.

**Automatisation et notifications**
- Tri automatique d’une liste chaque jour ou chaque lundi : échéance, nom ou date de création. Rien à programmer sur le serveur, le tri se fait à la première ouverture du tableau.
- Trente et une interactions possibles pour déclencher une règle : boutons, cartes, étiquettes, membres, échéances, checklists, commentaires, pièces jointes.
- Boutons de carte, visibles par tous ou réservés aux membres de la carte.
- Cloche de notifications : mentions, affectations, listes suivies, échéances proches et, pour les administrateurs, nouvelle version d’Atlas.
- Envoi des tableaux et de l’activité vers un salon Discord.

**Équipe et administration**
- Trois rôles (administrateur, manager, membre), puis des permissions réglables pour chaque personne.
- Connexion par mot de passe, par code, ou les deux (A2F), avec une application d’authentification ou par e-mail.
- Photo de profil au choix de chaque personne, à recadrer, affichée à la place de ses initiales.
- Comptes à créer, désactiver ou supprimer, avec transfert de leurs tableaux et cartes.
- Statistiques, journal d’audit exportable en CSV, entretien de la base.
- Mises à jour depuis GitHub en un clic, avec l’historique des versions et leurs notes.

## Installation

### Ce qu’il faut

Un serveur avec Nginx ou Apache, PHP 8.1 ou plus récent, et ces extensions PHP :

| Besoin | Extensions PHP |
| --- | --- |
| Base SQLite | `pdo_sqlite`, `mbstring` |
| Base MySQL ou MariaDB | `pdo_mysql`, `mbstring` |
| E-mails (SMTP) | `openssl` |
| Discord | `curl` |
| Mises à jour depuis le panel admin | `curl`, `openssl`, `zip`, `tokenizer` |

PHP doit pouvoir écrire dans `data/`. Pour les mises à jour depuis le panel admin, il doit aussi pouvoir écrire dans les fichiers d’Atlas.

### En résumé

1. Téléchargez la dernière version dans les Releases de ce dépôt et copiez les fichiers sur le serveur.
2. Configurez [Nginx](#nginx) ou [Apache](#apache), puis activez [HTTPS](#https-et-vérification).
3. Ouvrez `/install`. Atlas demande un code : il est dans le fichier `data/install-code.php`, sur le serveur.
4. Choisissez la base, créez le compte administrateur, puis l’espace de travail.

**Quelle base choisir ?** SQLite n’a rien à installer et convient à la plupart des équipes. Pour MySQL ou MariaDB, créez d’abord une base vide et un utilisateur qui y a accès. Atlas crée les tables et garde les identifiants dans `data/database.php`.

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

### Premiers pas

1. Créez les comptes dans `Panel admin > Utilisateurs` et choisissez leur rôle.
2. Créez un tableau avec `Créer`, puis ajoutez ses membres avec `Partager`.
3. Réglez l’envoi d’e-mails et Discord si vous en avez besoin.

## Configuration

Presque tout se règle depuis le site. Les réglages propres au serveur vont dans `data/local.php`, un fichier à créer que les mises à jour ne remplacent jamais :

```php
<?php
const DB_PATH = '/var/lib/atlas/atlas.sqlite';
```

| Réglage | Rôle |
| --- | --- |
| `DB_PATH` | Place la base SQLite ailleurs, par exemple hors du dossier public. PHP doit pouvoir écrire dans le dossier choisi. Les pièces jointes restent dans `data/uploads/`. |
| `DISABLE_2FA` | À `true`, tout le monde se connecte avec son mot de passe seul. Sert de secours, voir [Compte bloqué](#compte-bloqué). |
| `GITHUB_TOKEN` | Seulement si le dépôt des mises à jour est privé, voir [Dépôt privé](#dépôt-privé). |

Déplacez la base **avant** l’installation, ou arrêtez le serveur et déplacez le fichier vous-même.

## E-mails et A2F

### Régler l’envoi d’e-mails

Ouvrez `Panel admin > E-mails` et recopiez les réglages SMTP de votre fournisseur. Atlas envoie un essai et enregistre seulement si le serveur l’accepte. Le mot de passe SMTP est gardé dans `data/mail-config.php`.

Les e-mails partent mis en forme, avec une version en texte simple. Ils ne contiennent ni lien, ni pisteur, ni image chargée depuis internet : le logo (`assets/logo-email.png`) est joint au message.

### Choisir sa connexion

Chaque personne règle la sienne dans `Mon profil > Codes et A2F`. Elle ajoute une application d’authentification, les codes par e-mail, ou les deux, puis choisit :

| Mode | Pour se connecter |
| --- | --- |
| Mot de passe seul | Le mot de passe. L’A2F est désactivée. |
| Mot de passe + code | Les deux. C’est le plus sûr. |
| Code à la place du mot de passe | Un code suffit. Le mot de passe reste utilisable en secours. |

L’A2F donne dix codes de secours, utilisables une fois chacun. Si l’envoi d’e-mails est arrêté, les comptes qui n’ont que les codes par e-mail se connectent avec leur mot de passe seul.

### Mot de passe oublié

Le lien `Mot de passe oublié ?` de la page de connexion envoie un code à 8 chiffres, valable 10 minutes, puis permet de choisir un nouveau mot de passe. Les autres appareils du compte sont déconnectés.

- L’envoi d’e-mails doit être réglé. Sinon, la page dit de s’adresser à un administrateur, qui peut changer le mot de passe dans `Panel admin > Utilisateurs > Gérer`.
- La page répond la même chose que le compte existe ou non. Un compte désactivé ne reçoit rien.
- L’A2F reste demandée. Si le compte reçoit ses codes A2F par e-mail, il faut aussi un code de l’application ou un code de secours pour changer le mot de passe : la boîte mail seule ne suffit pas.

### Code refusé

- **Code à la place du mot de passe** ne marche que pour les comptes réglés sur ce mode. Si le vôtre est en « Mot de passe + code », tapez d’abord votre mot de passe.
- Un code d’application ne sert qu’une fois. Attendez le suivant.
- L’application et le serveur doivent être à la même heure, à 30 secondes près. Atlas affiche l’heure du serveur quand il refuse un code. Pour la régler sous Debian ou Ubuntu : `sudo timedatectl set-ntp true`, puis `timedatectl` pour vérifier.
- Si l’application contient plusieurs entrées Atlas, seule la dernière ajoutée est bonne.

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

Ouvrez `Panel admin > Mises à jour`. Une pastille et une notification dans la cloche signalent les nouvelles versions aux administrateurs, et `Installer` fait le reste. Atlas vérifie la nouvelle version, copie les anciens fichiers et la base SQLite, puis remplace les fichiers. Vos comptes, tableaux et pièces jointes sont conservés.

L’historique, sous la mise à jour, liste les versions publiées avec leur date et leurs notes. La version installée y est signalée. Il sert seulement à lire : pour revenir à une version précédente, voir [Revenir en arrière](#revenir-en-arrière).

- Avec MySQL ou MariaDB, sauvegardez la base vous-même avant.
- Si Atlas a été installé avec `git clone`, utilisez `git pull`.

### Dépôt privé

Si ce dépôt est public, il n’y a rien à régler. S’il est privé, chaque installation a besoin d’un jeton GitHub « fine-grained » limité à ce dépôt, avec `Contents: Read-only`, dans `data/local.php` :

```php
<?php
const GITHUB_TOKEN = 'github_pat_...';
```

### Publier une nouvelle version

1. Augmentez `APP_VERSION` dans `config.php`, par exemple `1.14.0`.
2. Envoyez les fichiers à la racine de ce dépôt, et supprimez-y ceux qui n’existent plus. Ajoutez aussi leur nom à `OBSOLETE_FILES` dans `config.php` : les installations existantes les retireront. Vérifiez que `.htaccess` et `data/.htaccess` sont bien dans le dépôt : l’envoi par le site de GitHub peut oublier les fichiers dont le nom commence par un point.
3. Créez une Release avec le tag `v1.14.0`. Le numéro doit être le même, sinon Atlas refuse la mise à jour.

### Revenir en arrière

Les trois dernières sauvegardes sont dans `data/backups/`, ou à côté de la base si `DB_PATH` a été déplacé.

1. Arrêtez le serveur.
2. Recopiez le contenu de `fichiers/` par-dessus Atlas.
3. Si besoin, remplacez la base par le `atlas.sqlite` de la sauvegarde et supprimez `atlas.sqlite-wal` et `atlas.sqlite-shm`. Les changements faits depuis la sauvegarde seront perdus.

## Sauvegardes

Les copies faites pendant une mise à jour ne remplacent pas une vraie sauvegarde. Copiez régulièrement ailleurs :

- le dossier `data/`, qui contient la base SQLite, les pièces jointes et les réglages ;
- la base SQLite à part, si `DB_PATH` a été déplacé ;
- la base MySQL ou MariaDB, avec `mysqldump`.

## Sécurité

- Mots de passe hachés, essais de connexion limités.
- Sessions fermées après 30 minutes sans activité, et au plus tard après 8 heures (durées réglables).
- Jeton CSRF sur chaque action et droits vérifiés par le serveur.
- Pièces jointes accessibles seulement aux personnes qui ont accès au tableau.
- A2F au choix de chaque compte ou obligatoire, codes à usage unique et essais limités.
- Changer un mot de passe déconnecte les autres appareils du compte.
- Installation protégée par un code que seul le propriétaire du serveur peut lire.

### Régler la sécurité

`Panel admin > Sécurité` permet aux administrateurs de choisir :

| Réglage | Au départ | Choix possibles |
| --- | --- | --- |
| A2F obligatoire | Non | Non, administrateurs, tout le monde |
| Connexion par code seul | Autorisée | Autorisée, interdite |
| Longueur des mots de passe | 12 caractères | 10 à 20, pour les nouveaux mots de passe |
| Essais avant blocage | 8 | 5 à 15 |
| Durée du blocage | 15 minutes | 15 minutes à 1 heure |
| Déconnexion sans activité | 30 minutes | 15 minutes à 8 heures |
| Durée maximale d’une session | 8 heures | 4 heures à 7 jours |

- Avant de rendre l’A2F obligatoire, activez la vôtre. Les autres comptes se connectent toujours, mais n’ont accès qu’à leur profil tant qu’ils ne l’ont pas réglée. En cas de problème, voir [Compte bloqué](#compte-bloqué).
- `Déconnecter tout le monde` ferme toutes les sessions sauf la vôtre. Pour une seule personne, ouvrez son compte dans `Utilisateurs > Gérer`.
- Chaque changement est inscrit dans le journal d’audit. Les réglages sont gardés dans `data/security-config.php`.
- Au-dessus de 30 minutes sans activité, les sessions sont gardées dans `data/sessions/`, car Debian et Ubuntu effacent plus tôt celles du dossier commun.

Le dossier `data/` contient la base, les pièces jointes, les mots de passe de connexion et les jetons. **Ne le publiez jamais** : le `.gitignore` l’exclut, mais un glisser-déposer sur le site de GitHub ne tient pas compte de ce fichier. Vérifiez aussi qu’une adresse comme `/data/database.php` est refusée sur votre serveur.

## Dépannage

| Problème | Solution |
| --- | --- |
| Erreur 500 | Le détail est dans `php-errors.log`, à côté de la base (`data/` par défaut), ou dans le journal de PHP. Avec SQLite, la cause la plus fréquente est que PHP ne peut pas écrire dans `data/`. |
| « La page n’est pas redirigée correctement » | Avec Cloudflare, ouvrez `SSL/TLS > Vue d’ensemble` et choisissez `Complet (strict)`. En mode `Flexible`, Cloudflare appelle le serveur en HTTP, qui renvoie vers HTTPS, sans fin. Avec un proxy, vérifiez qu’il pointe vers le serveur d’Atlas et non vers lui-même. |
| Toutes les pages sauf l’accueil donnent une erreur 404 | Avec Apache, vérifiez `mod_rewrite` et `AllowOverride All`. Avec Nginx, vérifiez que `snippets/atlas.conf` est inclus. |
| Le panel admin dit que les données sont peut-être téléchargeables | Les règles de [`nginx-router.conf.example`](nginx-router.conf.example) manquent dans la configuration de Nginx. |
| Un fichier de moins de 10 Mo est refusé | Augmentez `upload_max_filesize`, `post_max_size` et, avec Nginx, `client_max_body_size`. |
| Une mise à jour est refusée | La raison s’affiche dans `Panel admin > Mises à jour`. Rien n’est modifié tant que la nouvelle version n’est pas vérifiée et sauvegardée. |
| « Aucune version publiée » | Le dépôt n’a pas encore de Release, ou il est privé et le jeton manque. |
| Repartir de zéro | Supprimez `data/database.php` et la base. Tous les comptes et tableaux seront perdus. |

## Organisation des fichiers

| Emplacement | Contenu |
| --- | --- |
| `index.php` | Les tableaux et l’accueil |
| `router.php` | Les adresses du site |
| `config.php` | Les réglages et le numéro de version |
| `db.php` | La base et ses tables |
| `functions.php` | Fonctions communes, comptes, droits et automatisations |
| `update.php` | Les mises à jour |
| `app/` | Les pages et services : `account.php` (connexion, profil), `action.php` (les modifications), `admin.php`, `attachment.php`, `discord.php`, `install.php`, `mail.php` (SMTP), `security.php` (réglages de sécurité), `theme.php` (thèmes et couleurs), `twofa.php` (codes et A2F), `whiteboard.php`. Le serveur web refuse d’y accéder directement. |
| `assets/` | Styles, scripts, logo et icônes dessinés pour Atlas, et la police Marcellus avec sa licence |
| `docs/` | Les images de ce fichier |
| `LICENSE`, `NOTICE` | La licence et la mention de l’auteur |
| `data/` | Les données privées de votre installation, jamais publiées |

## Licence

Atlas, créé par [Sky1957 et The1957Dev](https://github.com/Sky1957/Atlas). Copyright 2026 Sky1957 et The1957Dev.

Le code source est disponible sous licence Apache 2.0, avec la [Commons Clause](https://commonsclause.com/) et une condition sur la mention de l’auteur. Ce n’est pas une licence « open source », car la vente est interdite.

| Vous pouvez | Vous ne pouvez pas |
| --- | --- |
| Utiliser Atlas gratuitement, aussi dans une entreprise | Vendre Atlas, modifié ou non |
| Modifier Atlas pour vos besoins | Vendre un service dont la valeur vient surtout d’Atlas, comme son hébergement ou son assistance |
| Partager gratuitement votre version, avec les fichiers `LICENSE` et `NOTICE` | Retirer ou cacher la mention de l’auteur |

Chaque installation affiche « Atlas, créé par Sky1957 et The1957Dev » avec le lien vers ce dépôt, sur la page de connexion et dans l’interface. Une version modifiée l’indique à côté, par exemple « Version modifiée par Léa », et ne se présente pas comme l’Atlas officiel.

Ce résumé ne remplace pas le texte complet, dans [`LICENSE`](LICENSE).

## Contact

Pour contacter Sky1957 et The1957Dev : [sky@civena.fr](mailto:sky@civena.fr)

Pour un bug ou une idée, ouvrez plutôt une [issue](https://github.com/Sky1957/Atlas/issues/new/choose). Pour une faille de sécurité, utilisez le [signalement privé](https://github.com/Sky1957/Atlas/security/advisories/new).
