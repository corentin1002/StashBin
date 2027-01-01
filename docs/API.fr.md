# L'API

*[English](API.md) · **Français*** · [← README](../README.fr.md)

Un script peut créer des secrets avec un token. Il ne peut rien faire d'autre : ni suppression, ni liste, ni administration.

**L'API est fermée tant que l'administrateur ne l'ouvre pas**, par `'api' => true` dans `config.php`, ou `STASHBIN_API=1`. Fermée, elle répond `api_closed` à qui présente un token ou un compte, y compris un token déjà créé. Lire un secret par son lien reste possible, comme depuis un navigateur. Les tokens remarchent si on la rouvre, sauf s'ils ont été révoqués. Nos propres pages continuent de fonctionner.

**Créez le token** depuis le menu du compte, dans **Tokens d'API** : un nom pour le reconnaître, et une date d'expiration si vous le souhaitez. Il s'affiche une seule fois, est stocké haché, et peut y être révoqué à tout moment. Donnez un token à chaque script. Il s'envoie en `Authorization: Bearer` ([RFC 6750](https://www.rfc-editor.org/rfc/rfc6750)), et les secrets qu'il crée apparaissent dans votre liste. Changer de mot de passe ne révoque pas vos tokens ; un administrateur qui désactive le compte les supprime.

Le token dit qui vous êtes, il ne chiffre rien. **Le secret doit être chiffré avant d'être envoyé**, ce que font les clients fournis. Choisissez selon ce que la machine possède :

| Sur la machine | Utilisez | Qui chiffre |
|---|---|---|
| Linux ou macOS, avec Python | [`clients/stash.py`](../clients/stash.py) | votre machine |
| Windows | [`clients/stash.ps1`](../clients/stash.ps1) | votre machine |
| PHP | [`clients/stash.php`](../clients/stash.php) | votre machine |
| Rien d'autre que `curl` | [l'API directement](#avec-curl-seul) | le serveur, si vous l'autorisez |

L'identifiant et le mot de passe d'un compte fonctionnent aussi (`curl -u`, HTTP Basic ; `STASHBIN_USER` et `STASHBIN_PASS` pour les clients), mais ils ouvrent tout ce que ce compte peut faire : préférez un token.

## Avec un client fourni

Chacun est un fichier unique, à copier là où il sert. Il chiffre le secret, l'envoie et affiche le lien ; le serveur ne voit jamais ni le texte, ni les fichiers, ni la clé.

**Linux et macOS**, avec Python ≥ 3.8. Sous Linux, il n'y a rien à installer : le script utilise la bibliothèque OpenSSL du système. Sous macOS, ou si le script le demande, ajoutez le paquet `cryptography` (`python3 -m pip install cryptography`, `apt install python3-cryptography` ou `dnf install python3-cryptography`) :

```bash
export STASHBIN_URL=https://stash.example.com
read -rs STASHBIN_TOKEN; export STASHBIN_TOKEN   # collez le token, puis Entrée : il reste hors de l'historique
python3 stash.py --expire=1d --burn          # demande le secret, qui ne s'affiche pas
printf %s "$password" | python3 stash.py --expire=1d --burn
# https://stash.example.com/view.php?id=…#…
```

**Windows**, avec le PowerShell livré avec lui (5.1) ou PowerShell 7. La première ligne autorise les scripts dans cette fenêtre, et nulle part ailleurs :

```powershell
Set-ExecutionPolicy -Scope Process Bypass
$env:STASHBIN_URL = 'https://stash.example.com'
$token = Read-Host 'Token' -AsSecureString          # reste hors de l'historique
$env:STASHBIN_TOKEN = (New-Object PSCredential 'x', $token).GetNetworkCredential().Password
.\stash.ps1 -Expire 1d -Burn                 # demande le secret, qui ne s'affiche pas
$password | .\stash.ps1 -Expire 1d -Burn
```

**PHP** ≥ 8.1 avec `openssl` : `php stash.php`, avec les mêmes options que `stash.py`. Sans tube, il demande lui aussi le secret, mais la saisie est visible.

| `stash.py`, `stash.php` | `stash.ps1` | |
|---|---|---|
| `--expire=1d` | `-Expire 1d` | `1h`, `1d`, `1w`, `1m`, ou une date avec son heure et son fuseau : `2027-01-31T18:00+01:00` |
| `--burn` | `-Burn` | Détruit dès sa lecture |
| `--reads=3` | `-Reads 3` | Détruit à la troisième lecture, jusqu'à 100 |
| `--file=a.pdf --file=b.pem` | `-File a.pdf, b.pem` | Joint des fichiers, jusqu'à 50. Aucun texte n'est alors lu |
| `--stdin` | `-Stdin` | Avec des fichiers, envoie aussi le texte de l'entrée standard. Sans cette option, ce qui s'y trouve est refusé : dans une boucle, ce serait la suite de la liste |
| `--generate=20` | `-Generate 20` | Génère un mot de passe de cette longueur, de 12 à 64 caractères, et le donne avec le lien |
| `--json` | `-Json` | Affiche aussi le lien de suppression, ainsi que le mot de passe généré |
| `--encrypt` | `-Encrypt` | [Chiffre sans envoyer](#en-chiffrant-soi-même) |
| `--help` | `-Help` | Rappelle tout cela |

Lancé depuis un autre programme (`powershell -File stash.ps1 …`), `stash.ps1` ne prend qu'un seul fichier. PowerShell 5.1 demande .NET Framework 4.7.2, livré avec Windows depuis 2018 ; sous Windows Server 2016, installez-le d'abord.

On peut demander au lecteur un mot de passe, mêlé au chiffrement : le vôtre, dans la variable `STASHBIN_SECRET_PASS`, ou un que le client génère, avec `--generate`.

Dans un terminal, le lien s'accompagne de son **QR code**, à scanner avec un téléphone. Un script qui récupère la sortie (`lien=$(python3 stash.py …)`) ne reçoit que le lien : un mot de passe généré va sur la sortie d'erreur, ou à côté du lien avec `--json`.

## Avec curl seul

Ici, le texte part tel quel, en HTTPS, et **le serveur le voit passer**. C'est refusé (`encryption_disabled`) tant que vous ne l'autorisez pas par `'server_encryption' => true` dans `config.php`.

```bash
read -rs STASHBIN_TOKEN   # collez le token, puis Entrée

curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @- <<'JSON'
{"secret": "le texte à partager", "expire": "1d", "burn": true}
JSON
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1,"link":"https://stash.example.com/view.php?id=…#…"}
```

Écrit ainsi, en bash ou en zsh, ni le token ni le secret n'apparaissent dans la liste des commandes en cours, que tout utilisateur de la machine peut lire. Le texte tapé entre les deux `JSON`, lui, reste dans l'historique du terminal : dans un script, ou pour un secret important, prenez-le dans une variable ou un fichier.

| Champ | Valeur |
|---|---|
| `secret` | Le texte à partager, obligatoire |
| `expire` | `1h`, `1d`, `1w` ou `1m`, sauf si `expirations` en décide autrement ; `default_expiration` s'il est omis. Ou `custom`, avec `expires_at` |
| `expires_at` | L'instant de l'expiration, un horodatage Unix (`date -d '2027-01-31 18:00' +%s`), seulement avec `"expire": "custom"` |
| `burn` | `true` pour le détruire dès sa lecture, `false` s'il est omis |
| `max_reads` | Combien de fois il peut être lu avant d'être détruit, de 1 à 100 ; sans limite s'il est omis, quoi que propose le formulaire du site. `1` équivaut à `burn` |
| `password` | Celui que le lecteur devra saisir, aucun s'il est omis |

La réponse est un `201`, et `link` est le lien à envoyer. `expires` (un horodatage Unix) et `max_reads` disent ce qui a été compris, `null` signifiant sans limite. Une instance peut imposer des [règles](ADMINISTRATION.fr.md#règles-des-nouveaux-secrets), comme un nombre de lectures maximal : ce qui ne les suit pas est refusé (`against_rules`). Un champ absent de ce tableau est refusé en étant nommé (`unknown_field`), pour qu'une faute de frappe ne laisse jamais un secret moins protégé que demandé. Créer se fait toujours en `POST` : `curl` s'en charge dès qu'il y a un `-d`, les autres outils doivent le préciser. Un `GET` lit un secret, et répond `invalid_id` si aucun n'est indiqué.

Le serveur chiffre aussitôt le secret et n'en garde aucune trace : ni le texte ni la clé ne s'écrivent dans la base, un journal ou un fichier. Mais qui contrôle le serveur pourrait le lire au passage, ce qui n'est vrai d'aucun autre secret. La requête est limitée à 8 Kio : plus grosse, elle est refusée, mais PHP a pu la mettre dans un fichier temporaire, effacé aussitôt. Derrière un proxy qui change l'adresse, `link` n'est juste qu'une fois `public_url` réglé. Les fichiers joints ne passent pas par là : utilisez un client. Pour envoyer le texte contenu dans un fichier : `jq -Rs '{secret: .}' fichier | curl … -d @-`.

## En chiffrant soi-même

Pour que le serveur ne voie rien, chiffrez d'abord et laissez `curl` envoyer le résultat. Aucun réglage n'est nécessaire :

```bash
# 1. Chiffrer, sur votre machine : la requête va dans secret.json, la clé dans key.txt.
#    À eux deux, ils sont le secret : personne d'autre ne doit pouvoir les lire
umask 077
printf %s "$secret" | python3 stash.py --encrypt --expire=1d --burn > secret.json 2> key.txt

# 2. Envoyer
curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @secret.json
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1}

# 3. Le lien : l'« id » reçu, puis la clé, qui n'est jamais partie
echo "https://stash.example.com/view.php?id=ID#$(cat key.txt)"
rm secret.json key.txt
```

Voici la requête la plus simple que puisse produire un client, dans n'importe quel langage. Les clients écrivent le format qui peut porter des fichiers, décrit plus bas (`"v": 3`), qu'il y en ait ou non, pour que le serveur ne puisse pas le savoir :

```json
{
  "payload": { "v": 1, "iv": "…", "salt": "…", "iter": 600000, "pwd": 0, "ct": "…" },
  "expire": "1d",
  "burn": true
}
```

- `K` fait 32 octets aléatoires, `salt` 16, `iv` 12. Tous, ainsi que `ct`, s'écrivent en base64url sans remplissage.
- La clé AES est le PBKDF2-SHA256 de `K` suivi du mot de passe s'il y en a un, sur `salt`, `iter` fois, pour 32 octets. `pwd` vaut `1` quand il y a un mot de passe.
- `ct` est le texte UTF-8 chiffré en AES-256-GCM, son étiquette de 16 octets à la fin.
- Le payload contient ces six champs et aucun autre, `iv` en exactement 16 caractères et `salt` en 22.
- `expire` est l'une des valeurs ci-dessus, ou `custom` avec `expires_at`, un horodatage Unix. `expire`, `burn` et `max_reads` peuvent être omis. `password` ne va pas avec un payload : il est refusé.
- `idempotency_key`, facultatif, permet de renvoyer la requête sans risque quand sa réponse s'est perdue : 22 à 64 caractères en base64url, tirés au hasard pour chaque secret (16 octets suffisent). La même clé avec le même payload redonne la première réponse au lieu de créer un second secret, avec la durée du premier, même si vous en demandez une autre : `expires` dit laquelle. Un autre nombre de lectures est refusé (`key_reused`). Gardez-la pour vous, comme le jeton de suppression, qui s'en déduit. Nos pages et les clients en envoient une et essaient deux fois d'eux-mêmes ; comme `--encrypt` en écrit une aussi, `curl --retry 3 --retry-all-errors` est sans risque avec `secret.json`. Elle ne va pas avec `secret`.
- `link_proof`, facultatif, protège le secret d'un lien abîmé, et de qui trouverait son identifiant sans la clé : le SHA-256 de `stashbin:link` suivi des 32 octets de `K`, en base64url. Le serveur en garde un haché, ne peut rien en déduire, et ne donne plus le secret qu'à une demande qui porte la même valeur dans un en-tête `X-Link-Proof`. Nos pages et les clients l'envoient. Il ne va pas avec `secret`, pour lequel le serveur le calcule lui-même.
- Avec `"v": 3`, qu'écrivent nos propres pages et les clients, des fichiers peuvent accompagner le texte. Ce qui est chiffré est alors : quatre octets pour la longueur d'un en-tête, gros-boutiste, l'en-tête, `{"text": "…", "files": [{"name": "rapport.pdf", "size": 1234}]}` en JSON UTF-8, puis les octets des fichiers à la suite ; sans fichier, `files` est vide. `stashbin:3` est donné à AES-GCM comme donnée additionnelle. Les secrets créés auparavant peuvent avoir `"v": 2` : un fichier au plus, un en-tête `{"text": "…", "name": "rapport.pdf"}` sans `name` s'il n'y en a pas, et `stashbin:2`.
- Un programme qui lit demande `api.php?id=ID&v=3`, avec l'en-tête `X-Link-Proof` ci-dessus, calculé d'après la clé du lien. Sans eux, un secret à ce format, ou créé avec une preuve, répond `409` et reste intact, pour qu'un programme incapable de le lire ne le consomme pas. Avec une autre clé, il répond `403` et reste intact aussi.
- **Cette demande consomme une lecture.** La réponse est `{"payload": {…}, "burn": true}` : `burn` dit que c'était la dernière, et `left` combien il en reste quand elles sont comptées. Pour regarder d'abord sans lire, ajoutez `&meta=1` : la réponse dit s'il faut un mot de passe (`pwd`), si le lire le détruit (`burn`), et combien de lectures il reste (`left`).
- Un programme qui lit peut redemander quand la réponse s'est perdue. Il tire 32 octets au hasard, et les envoie en base64url dans un en-tête `X-Reading`. Pendant dix minutes, la même demande avec le même en-tête obtient de nouveau le même secret, sans rien coûter de plus, et personne d'autre ne l'obtient ; une fois reçu, `POST api.php?id=ID&done=1` avec cet en-tête l'efface aussitôt. Sans l'en-tête, un secret à usage unique s'efface à l'envoi.
- La réponse est un `201` avec `id` et `delete_token`. Le lien est `view.php?id=ID#K` : **`K` ne va jamais au serveur**.

[`tests/vector.json`](../tests/vector.json) est un exemple complet pour vérifier un client, et [`tests/vector-files.json`](../tests/vector-files.json) un autre avec des fichiers. Une erreur est un objet JSON dont `error` s'adresse aux humains, et dont `code` ne change jamais :

| Statut | `code` | Signification |
|---|---|---|
| 400 | `bad_request`, `bad_payload`, `incomplete_payload` | Un champ manque ou n'est pas du bon type |
| 400 | `invalid_id` | En lecture seulement : ce ne peut pas être l'identifiant d'un secret |
| 400 | `unknown_field` | Un champ que l'API ne connaît pas, nommé dans `error` |
| 400 | `bad_reads` | `max_reads` n'est pas un entier de 1 à 100, ou contredit `burn` |
| 400 | `unknown_expiration`, `bad_expiry` | `expire` n'est pas proposé, ou `expires_at` est passé, ou envoyé sans `"expire": "custom"` |
| 401 | `bad_token` | Token inconnu, expiré ou révoqué, ou dont l'entreprise ne répond plus du propriétaire : il remarche quand celui-ci se reconnecte |
| 401 | `bad_credentials`, `unauthorized` | Mauvais identifiant ou mot de passe ; rien n'a été envoyé |
| 403 | `api_closed` | L'API n'est pas ouverte sur cette instance |
| 403 | `encryption_disabled` | `secret` a été envoyé, et `server_encryption` est désactivé |
| 403 | `against_rules` | Hors des [règles](ADMINISTRATION.fr.md#règles-des-nouveaux-secrets) de cette instance : il dure trop longtemps, ou peut être lu trop de fois ou sans limite. `error` dit ce qui est permis |
| 403 | `wrong_link` | En lecture seulement : la clé de ce lien n'est pas celle du secret, qui n'a pas été touché |
| 403 | `bad_csrf` | Sur une instance ouverte : aucun identifiant n'a été envoyé. N'importe lequel convient |
| 403 | `https_required` | L'appel a été fait en HTTP simple |
| 404 | `not_found` | En lecture seulement : ce secret n'a jamais existé, ou n'est plus là |
| 405 | `method_not_allowed` | Ni un `GET`, ni un `POST` |
| 409 | `key_reused` | Cette `idempotency_key` a déjà servi avec un autre contenu ou un autre nombre de lectures, ou pour un secret qui n'existe plus |
| 409 | `outdated_page` | En lecture seulement : ce secret se demande avec le `v` de son format, ou un plus grand, et avec `X-Link-Proof` |
| 413 | `too_large` | Au-delà de `max_size`, ou de 8 Kio avec `secret` |
| 415 | `json_expected` | Il manque `Content-Type: application/json` |
| 429 | `throttled` | Trop d'échecs de connexion, ou plusieurs appels à la fois avec un identifiant et un mot de passe. `Retry-After` dit combien de secondes attendre. Les tokens n'ont pas cette limite |
| 500 | `internal_error` | Quelque chose a échoué sur le serveur, dont le journal dit quoi. On ne sait pas si le secret a été créé : renvoyez-le avec la même `idempotency_key` |
| 503 | `directory_down` | L'annuaire de l'entreprise, ou le fournisseur de connexion unique, ne répond pas, et son dernier mot sur ce compte est trop ancien. Gardez le token, et réessayez plus tard |
| 507 | `storage_full` | Le serveur n'a plus de place : rien n'a été créé, et un secret en cours de lecture n'a pas été touché |

Sous Apache avec PHP-FPM, ajoutez `CGIPassAuth On` au bloc `<Directory>`, sinon PHP ne voit jamais le token et répond `unauthorized`. Sur une instance ouverte, n'importe quels identifiants conviennent, mais il faut en envoyer.
