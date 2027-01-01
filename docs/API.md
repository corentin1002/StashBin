# The API

***English** · [Français](API.fr.md)* · [← README](../README.md)

A script can create secrets with a token. It can do nothing else: no deletion, no list, no administration.

**The API is closed until the administrator opens it**, with `'api' => true` in `config.php`, or `STASHBIN_API=1`. Closed, whoever presents a token or an account is answered `api_closed`, tokens already issued included. Reading a secret by its link stays possible, as from a browser. They work again if it is reopened, unless they were revoked. Our own pages go on working.

**Create the token** from the account menu, under **API tokens**: a name to recognise it by, and an expiry date if you want one. It is shown once, stored hashed, and can be revoked there at any time. Give each script its own. It is sent as `Authorization: Bearer` ([RFC 6750](https://www.rfc-editor.org/rfc/rfc6750)), and the secrets it creates appear in your list. Changing your password does not revoke your tokens; an administrator disabling the account deletes them.

The token says who you are; it does not encrypt anything. **The secret has to be encrypted before it is sent**, which the clients supplied do. Choose by what the machine has:

| On the machine | Use | Who encrypts |
|---|---|---|
| Linux or macOS, with Python | [`clients/stash.py`](../clients/stash.py) | your machine |
| Windows | [`clients/stash.ps1`](../clients/stash.ps1) | your machine |
| PHP | [`clients/stash.php`](../clients/stash.php) | your machine |
| Nothing but `curl` | [the API directly](#with-curl-alone) | the server, if you allow it |

The username and password of an account also work (`curl -u`, HTTP Basic; `STASHBIN_USER` and `STASHBIN_PASS` for the clients), but they open everything that account can do: prefer a token.

## With a client supplied

Each is a single file, to be copied wherever it is needed. It encrypts the secret, sends it and prints the link; the server never sees the text, the files, nor the key.

**Linux and macOS**, with Python ≥ 3.8. On Linux there is nothing to install: the script uses the OpenSSL library of the system. On macOS, or if the script asks for it, add the `cryptography` package (`python3 -m pip install cryptography`, `apt install python3-cryptography` or `dnf install python3-cryptography`):

```bash
export STASHBIN_URL=https://stash.example.com
read -rs STASHBIN_TOKEN; export STASHBIN_TOKEN   # paste the token, then Enter: it stays out of the history
python3 stash.py --expire=1d --burn          # asks for the secret, which does not show
printf %s "$password" | python3 stash.py --expire=1d --burn
# https://stash.example.com/view.php?id=…#…
```

**Windows**, with the PowerShell that comes with it (5.1) or PowerShell 7. The first line lets scripts run in this window, and nowhere else:

```powershell
Set-ExecutionPolicy -Scope Process Bypass
$env:STASHBIN_URL = 'https://stash.example.com'
$token = Read-Host 'Token' -AsSecureString          # stays out of the history
$env:STASHBIN_TOKEN = (New-Object PSCredential 'x', $token).GetNetworkCredential().Password
.\stash.ps1 -Expire 1d -Burn                 # asks for the secret, which does not show
$password | .\stash.ps1 -Expire 1d -Burn
```

**PHP** ≥ 8.3 with `openssl`: `php stash.php`, with the same options as `stash.py`. Without a pipe it asks for the secret too, but what you type shows.

| `stash.py`, `stash.php` | `stash.ps1` | |
|---|---|---|
| `--expire=1d` | `-Expire 1d` | `1h`, `1d`, `1w`, `1m`, or a date with its time and zone: `2027-01-31T18:00+01:00` |
| `--burn` | `-Burn` | Destroyed as soon as it is read |
| `--reads=3` | `-Reads 3` | Destroyed at the third reading, up to 100 |
| `--file=a.pdf --file=b.pem` | `-File a.pdf, b.pem` | Attaches files, up to 50. No text is then read |
| `--stdin` | `-Stdin` | With files, sends the text of the standard input as well. Without this option, whatever is found there is refused: in a loop, it would be the rest of the list |
| `--generate=20` | `-Generate 20` | Makes up a password of that many characters, from 12 to 64, and gives it with the link |
| `--json` | `-Json` | Prints the deletion link as well, and the password when it was made up |
| `--encrypt` | `-Encrypt` | [Encrypts without sending](#encrypting-it-yourself) |
| `--help` | `-Help` | Says all this |

Started from another program (`powershell -File stash.ps1 …`), `stash.ps1` takes one file only. PowerShell 5.1 needs .NET Framework 4.7.2, which comes with Windows since 2018; on Windows Server 2016, install it first.

The reader can be asked for a password, mixed into the encryption: one of your own, in the variable `STASHBIN_SECRET_PASS`, or one the client makes up, with `--generate`.

In a terminal, the link comes with its **QR code**, for a phone to scan. A script that reads the output (`link=$(python3 stash.py …)`) gets the link alone: a password made up goes to the error output, or next to the link with `--json`.

## With curl alone

Here the text is sent as it is, over HTTPS, and **the server sees it go by**. This is refused (`encryption_disabled`) until you allow it with `'server_encryption' => true` in `config.php`.

```bash
read -rs STASHBIN_TOKEN   # paste the token, then Enter

curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @- <<'JSON'
{"secret": "the text to share", "expire": "1d", "burn": true}
JSON
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1,"link":"https://stash.example.com/view.php?id=…#…"}
```

Written this way, in bash or zsh, neither the token nor the secret shows in the list of running commands, which any user of the machine can read. The text typed between the two `JSON` does stay in the history of the shell: from a script, or for a secret that matters, take it from a variable or a file.

| Field | Value |
|---|---|
| `secret` | The text to share, required |
| `expire` | `1h`, `1d`, `1w` or `1m`, unless `expirations` says otherwise; `default_expiration` when left out. Or `custom`, with `expires_at` |
| `expires_at` | The instant it expires, a Unix timestamp (`date -d '2027-01-31 18:00' +%s`), only with `"expire": "custom"` |
| `burn` | `true` to destroy it as soon as it is read, `false` when left out |
| `max_reads` | How many times it can be read before it is destroyed, from 1 to 100; no limit when left out, whatever the form of the site offers. `1` is the same as `burn` |
| `password` | One the reader must type, none when left out |

The answer is a `201`, and `link` is what to send. `expires` (a Unix timestamp) and `max_reads` say what was understood, `null` meaning no limit. An instance may impose [rules](ADMINISTRATION.md#rules-for-new-secrets), such as a highest number of reads: what does not follow them is refused (`against_rules`). A field that is not in this table is refused by name (`unknown_field`), so that a slip of the finger never leaves a secret less protected than you asked. Creating is always a `POST`: `curl` does it by itself as soon as there is a `-d`, other tools have to be told. A `GET` reads a secret, and answers `invalid_id` without one.

The server encrypts the secret at once and keeps no trace of it: neither the text nor the key is written to the database, a log or a file. But whoever controls the server could read it on its way, which is not true of any other secret. The request is limited to 8 KiB: a larger one is refused, but PHP may already have put it in a temporary file, erased straight away. Behind a proxy that changes the address, `link` is only right once `public_url` is set. Attached files cannot go that way: use a client. To send the text a file holds: `jq -Rs '{secret: .}' file | curl … -d @-`.

## Encrypting it yourself

So that the server sees nothing, encrypt first and let `curl` send the result. This needs no setting:

```bash
# 1. Encrypt, on your machine: the request goes to secret.json, the key to key.txt.
#    Together they are the secret: nobody else may read them
umask 077
printf %s "$secret" | python3 stash.py --encrypt --expire=1d --burn > secret.json 2> key.txt

# 2. Send
curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @secret.json
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1}

# 3. The link: the "id" received, then the key, which was never sent
echo "https://stash.example.com/view.php?id=ID#$(cat key.txt)"
rm secret.json key.txt
```

This is the simplest request a client in any language can produce. The clients write the format that can carry files, described further down (`"v": 3`), whether there are any or not, so that the server cannot tell:

```json
{
  "payload": { "v": 1, "iv": "…", "salt": "…", "iter": 600000, "pwd": 0, "ct": "…" },
  "expire": "1d",
  "burn": true
}
```

- `K` is 32 random bytes, `salt` 16, `iv` 12. All of them, and `ct`, are written in base64url without padding.
- The AES key is PBKDF2-SHA256 of `K` followed by the password if there is one, over `salt`, `iter` times, for 32 bytes. `pwd` is `1` when there is a password.
- `ct` is the UTF-8 text encrypted with AES-256-GCM, its 16-byte tag at the end.
- The payload holds these six fields and no other, `iv` in exactly 16 characters and `salt` in 22.
- `expire` is one of the values above, or `custom` with `expires_at`, a Unix timestamp. `expire`, `burn` and `max_reads` may be left out. `password` does not go with a payload: it is refused.
- `idempotency_key`, optional, makes the request safe to send again when its answer was lost: 22 to 64 characters of base64url, drawn at random for each secret (16 bytes are enough). The same key with the same payload gives the first answer again instead of creating a second secret, with the lifetime of the first, even if you ask for another: `expires` says which. Another number of reads is refused (`key_reused`). Keep it to yourself, like the deletion token, which is worked out from it. Our pages and the clients send one and try twice by themselves; as `--encrypt` writes one too, `curl --retry 3 --retry-all-errors` is safe with `secret.json`. It does not go with `secret`.
- `link_proof`, optional, protects the secret from a damaged link, and from whoever finds its identifier without the key: SHA-256 of `stashbin:link` followed by the 32 bytes of `K`, in base64url. The server keeps a hash of it, can work nothing out from it, and from then on gives the secret only to a request that carries the same value in an `X-Link-Proof` header. Our pages and the clients send it. It does not go with `secret`, for which the server works it out by itself.
- With `"v": 3`, which our own pages and the clients write, files can come along. What is encrypted is then four bytes for the length of a header, big-endian, the header, `{"text": "…", "files": [{"name": "report.pdf", "size": 1234}]}` in UTF-8 JSON, and the bytes of the files one after the other; without any, `files` is empty. `stashbin:3` is given to AES-GCM as additional data. Secrets created before that may have `"v": 2`: one file at most, a header `{"text": "…", "name": "report.pdf"}` without `name` when there is none, and `stashbin:2`.
- A program that reads asks for `api.php?id=ID&v=3`, with the `X-Link-Proof` header above, worked out from the key of the link. Without them, a secret of that format, or with a proof, answers `409` and is left untouched, so that a program unable to read it does not use it up. With another key it answers `403`, and is left untouched too.
- **That request uses up a read.** The answer is `{"payload": {…}, "burn": true}`: `burn` says that this was the last one, and `left` how many remain when they are counted. To look first without reading, add `&meta=1`: the answer says whether it takes a password (`pwd`), whether reading it destroys it (`burn`), and how many reads are left (`left`).
- A program that reads can ask again when the answer was lost. It draws 32 random bytes, and sends them in base64url in an `X-Reading` header. For ten minutes, the same request with the same header gets the same secret again, at no further cost, and nobody else does; once it has it, `POST api.php?id=ID&done=1` with that header erases it at once. Without the header, a single-use secret is erased as it is sent.
- The answer is a `201` with `id` and `delete_token`. The link is `view.php?id=ID#K`: **`K` never goes to the server**.

[`tests/vector.json`](../tests/vector.json) is a worked example to check a client against, and [`tests/vector-files.json`](../tests/vector-files.json) another with files. An error is a JSON object whose `error` is meant for people, and whose `code` never changes:

| Status | `code` | Meaning |
|---|---|---|
| 400 | `bad_request`, `bad_payload`, `incomplete_payload` | A field is missing or not of the right type |
| 400 | `invalid_id` | Reading only: this cannot be the identifier of a secret |
| 400 | `unknown_field` | A field the API does not know, named in `error` |
| 400 | `bad_reads` | `max_reads` is not a whole number from 1 to 100, or contradicts `burn` |
| 400 | `unknown_expiration`, `bad_expiry` | `expire` is not on offer, or `expires_at` is past, or sent without `"expire": "custom"` |
| 401 | `bad_token` | Unknown, expired or revoked token, or one whose owner the company no longer vouches for: it works again once they sign in |
| 401 | `bad_credentials`, `unauthorized` | Wrong username or password; nothing sent at all |
| 403 | `api_closed` | The API is not open on this instance |
| 403 | `encryption_disabled` | `secret` was sent, and `server_encryption` is off |
| 403 | `against_rules` | Outside the [rules](ADMINISTRATION.md#rules-for-new-secrets) of this instance: it lasts too long, or can be read too many times or without limit. `error` says what is allowed |
| 403 | `wrong_link` | Reading only: the key of this link is not that of the secret, which has not been touched |
| 403 | `bad_csrf` | On an open instance: no credentials were sent. Any will do |
| 403 | `https_required` | The call was made over plain HTTP |
| 404 | `not_found` | Reading only: this secret never existed, or is no longer there |
| 405 | `method_not_allowed` | Neither a `GET` nor a `POST` |
| 409 | `key_reused` | This `idempotency_key` has already served with another content or number of reads, or for a secret no longer there |
| 409 | `outdated_page` | Reading only: this secret has to be asked for with the `v` of its format, or a higher one, and with `X-Link-Proof` |
| 413 | `too_large` | Over `max_size`, or over 8 KiB with `secret` |
| 415 | `json_expected` | `Content-Type: application/json` is missing |
| 429 | `throttled` | Too many failed sign-ins, or several calls at once with a username and password. `Retry-After` says how many seconds to wait. Tokens have no such limit |
| 500 | `internal_error` | Something broke on the server, whose log says what. Whether the secret was created is not known: send it again with the same `idempotency_key` |
| 503 | `directory_down` | The company directory, or the single sign-on provider, does not answer, and its last word about this account is too old. Keep the token, and try again later |
| 507 | `storage_full` | The server has no room left: nothing was created, and a secret being read was not touched |

Under Apache with PHP-FPM, add `CGIPassAuth On` to the `<Directory>` block, or PHP never sees the token and answers `unauthorized`. On an open instance, any credentials will do, but they must be sent.
