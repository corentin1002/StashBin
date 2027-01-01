# Structure du projet

*[English](STRUCTURE.md) · **Français*** · [← README](../README.fr.md)

À quoi sert chaque fichier. Les règles que suit le code, et les pièges rencontrés, sont dans [CONTRIBUTING.md](../CONTRIBUTING.md) (en anglais).

```
config.php          réglages (authentification, expirations, taille max,
                    chemin de la base, langue de repli)
docs/               administrer une instance, l'API, et cette page
containers/         banc d'essai multi-versions (voir containers/README.md)
├── stashbin.sh     pilote unique : up, user, logs, down, reset, clean,
│                   list, test
├── Containerfile.apache    Apache + mod_php
├── Containerfile.nginx     nginx + PHP-FPM
├── nginx.conf              configuration du serveur nginx
└── *-entrypoint.sh         démarrage des deux piles
public/             document root : pages, API, assets
├── index.php       création de secret (authentifié)
├── view.php        lecture publique
├── api.php         API JSON (création, lecture)
├── delete.php      page de confirmation derrière le lien de suppression
├── secrets.php     inventaire du créateur : états et journal des accès
├── account.php     changer son propre mot de passe
├── tokens.php      créer et révoquer ses tokens d'API
├── invite.php      choisir un mot de passe par une invitation
├── admin.php       état et santé de l'instance (administrateurs)
├── users.php       comptes (administrateurs)
├── invitations.php créer un utilisateur, et les liens en attente (administrateurs)
├── login.php       connexion ; logout.php, déconnexion
├── sso.php         l'aller vers le fournisseur de connexion unique, et le retour
├── about.php       but, version, licence, code source, installation sur téléphone
├── manifest.php    ce qu'il faut au navigateur pour l'installer comme application
└── assets/         style.css, app.css (barre, listes, administration), dark.css
    └── js/         un module par page, et ce qu'ils partagent (common.js) :
                    crypto.js, tout le chiffrement ; link.js, la preuve du lien ;
                    content.js, texte et fichiers réunis ; upload.js, receive.js,
                    l'envoi et la réception ; limits.js, picked.js, result.js,
                    des morceaux de la page de création ; qr.js, le QR code ;
                    arrived.js, chargé en dernier, pour dire que tout est là
tests/              jeu de test complet (voir son README)
├── run.sh          lanceur unique : construit, joue, nettoie
├── unit.test.php   fonctions de src/
├── api.test.php    règles métier de l'API
├── security.test.php  garanties de sécurité
├── noauth.test.php    comportement de l'instance ouverte
├── directory.test.php  connexion avec un annuaire d'entreprise
├── sso.test.php        connexion par un fournisseur OpenID Connect
├── browser.test.mjs   cryptographie et parcours, dans un vrai navigateur
├── unit/, api/, security/, directory/, sso/, browser/   les tests de chaque suite, par sujet
├── clients/        stash.ps1 depuis une session PowerShell, sous Windows aussi
├── vector*.json    exemples complets, sur lesquels chaque client est vérifié
└── lib.php         assertions et client HTTP, sans dépendance
src/                code partagé, un fichier par domaine, chargé par bootstrap.php
├── config.php, database.php        réglages, connexion et schéma
├── request.php, response.php       ce qui entre, ce qui sort
├── session.php, credentials.php    qui est connecté ; mots de passe, invitations
├── attempts.php                    la connexion, et le frein à qui devine
├── company.php                     comptes de l'entreprise, et jusqu'à quand
├── ldap.php, directory.php         interroger un annuaire ; s'y connecter
├── oidc.php, sso.php               interroger un fournisseur OpenID Connect ; s'y connecter
├── accounts.php, inventory.php     comptes ; secrets d'un créateur
├── tokens.php                      tokens d'API
├── creation.php                    ce que traverse une demande de création
├── pastes.php, reading.php         un secret stocké, supprimé ; lu
├── maintenance.php                 purge
├── storage.php                     place restante sur le disque, et qui la prend
├── rules.php                       ce que l'administrateur exige des nouveaux secrets
├── encryption.php                  chiffrer pour un programme, si c'est autorisé
├── theme.php                       clair ou sombre
├── mail.php                        envoi d'une invitation
└── health.php, html.php, i18n.php  contrôles de santé ; HTML commun ; langue
src/db/             un fichier par moteur offert (sqlite.php, mysql.php, pgsql.php)
src/lang/           un fichier par langue offerte (fr.php fait référence)
clients/            stash.py, stash.ps1 et stash.php : créent un secret depuis un
                    script ou un terminal ; chacun se suffit à lui-même
bin/user.php        gestion des comptes en CLI
bin/directory.php   dit si l'annuaire de l'entreprise est utilisable
bin/sso.php         dit si la connexion unique est utilisable
bin/purge.php       efface les secrets expirés, pour cron
data/               base SQLite (créée automatiquement ; inutilisée sur serveur)
└── .htaccess       « Require all denied » : garde-fou si le document root
                    est mal configuré et pointe sur la racine du projet
```
