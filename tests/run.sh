#!/usr/bin/env bash
# StashBin's full test set.
#
#   ./tests/run.sh                    everything, on the reference version
#   ./tests/run.sh --version 8.6      on another PHP version
#   ./tests/run.sh --server nginx     behind nginx rather than Apache
#   ./tests/run.sh --db mariadb       against MariaDB rather than SQLite
#   ./tests/run.sh --db mysql         against MySQL
#   ./tests/run.sh --db postgresql    against PostgreSQL
#   ./tests/run.sh --no-browser       without the browser tests (faster)
#   ./tests/run.sh --browser firefox  the browser tests alone, on Firefox (or webkit)
#   ./tests/run.sh --only api         one suite (repeat the option for several)
#   ./tests/run.sh --only api/reading one of its files, tests/api/reading.php
#   ./tests/run.sh --matrix           PHP suites on all eight combinations
#   ./tests/run.sh --keep             leaves the instance alive for inspection
#
# Exit code: 0 if and only if everything passes.
set -uo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CTX="$REPO/containers"

VERSIONS=(8.3 8.4 8.5 8.6)
# Supported, but left out of --matrix.
OLDER_VERSIONS=(8.1 8.2)
SERVERS=(apache nginx)
DATABASES=(sqlite mariadb mysql postgresql)
# WebKit is the engine of Safari, and of every browser on an iPhone.
ENGINES=(chromium firefox webkit)
REF_VERSION=8.4
REF_SERVER=apache
REF_DB=sqlite

NET=stashbin-tests-net
APP=stashbin-tests-app
VOL=stashbin-tests-data
BROWSER_IMAGE=stashbin-tests-browser

# The company directories the last PHP suite signs people in from: OpenLDAP, and
# Samba as an Active Directory. The volume carries the certificate authority of
# the directory over to the instance.
DIRECTORIES=(ldap ad)
PROVIDER=stashbin-tests-provider
PROVIDER_IMAGE=quay.io/keycloak/keycloak:26.8
DIRECTORY=stashbin-tests-directory
TLS=stashbin-tests-tls

# The database server, when the suites are not run against SQLite. Its
# credentials are those of a container that lives for the length of one run.
DB=stashbin-tests-db
declare -A DB_IMAGES=([mariadb]=docker.io/library/mariadb:11 [mysql]=docker.io/library/mysql:8.4 [postgresql]=docker.io/library/postgres:18-alpine)
DB_SCHEMA=stashbin
DB_USER=stashbin
DB_PASS=stashbin
DB_ROOT=rootpassword

USER_NAME=tester
USER_PASS=testpassword

RED=$'\e[31m'; GREEN=$'\e[32m'; BOLD=$'\e[1m'; OFF=$'\e[0m'
info() { printf '%s\n' "$*"; }

keep=0
teardown() {
    (( keep )) && { info "Instance left alive: podman exec -it $APP bash"; return; }
    podman rm -f "$APP" >/dev/null 2>&1
    podman rm -f "$DB" "$DIRECTORY" "$PROVIDER" >/dev/null 2>&1
    podman volume rm -f "$VOL" "$TLS" >/dev/null 2>&1
    podman network rm -f "$NET" >/dev/null 2>&1
}

die() { printf '%s%s%s\n' "$RED" "$*" "$OFF" >&2; exit 2; }

# The help text is the comment banner at the top of this file: a single source.
usage() { awk '/^#!/ {next} /^#/ {sub(/^# ?/, ""); print; next} {exit}' "$0"; }

version=$REF_VERSION
engine=chromium
php=1
server=$REF_SERVER
database=$REF_DB
browser=1
matrix=0
only=()

while (( $# )); do
    case $1 in
        --version) version=${2:?missing version}; shift 2 ;;
        --server)  server=${2:?missing server}; shift 2 ;;
        --db)      database=${2:?missing database}; shift 2 ;;
        --no-browser) browser=0; shift ;;
        --browser) engine=${2:?missing browser}; php=0; shift 2 ;;
        --only)    only+=("${2:?missing suite}"); shift 2 ;;
        --matrix)  matrix=1; shift ;;
        --keep)    keep=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) die "Unknown option: \"$1\" (see $0 --help)" ;;
    esac
done

contains() { local n=$1; shift; for x in "$@"; do [[ $x == "$n" ]] && return 0; done; return 1; }
contains "$version" "${OLDER_VERSIONS[@]}" "${VERSIONS[@]}" || die "Unknown version: \"$version\". Expected: ${OLDER_VERSIONS[*]} ${VERSIONS[*]}"
contains "$server" "${SERVERS[@]}"   || die "Unknown server: \"$server\". Expected: ${SERVERS[*]}"
contains "$engine" "${ENGINES[@]}"   || die "Unknown browser: \"$engine\". Expected: ${ENGINES[*]}"

# What --only asks for: a suite, or "suite/part" for one of its files.
SUITES=(unit api security noauth directory sso browser)
if (( ${#only[@]} )); then
    (( matrix || ! browser )) && die "--only does not go with --matrix or --no-browser."
    browser_alone=$(( ! php )) php=0 browser=0
    for one in "${only[@]}"; do
        contains "${one%%/*}" "${SUITES[@]}" || die "Unknown suite: \"$one\". Expected: ${SUITES[*]}"
        [[ $one == */* ]] && { contains "${one%%/*}" unit api security directory browser || die "\"${one%%/*}\" is a single file: it has no parts."; }
        [[ $one == directory/* ]] && { contains "${one#*/}" "${DIRECTORIES[@]}" || die "Unknown directory: \"$one\". Expected: ${DIRECTORIES[*]/#/directory/}"; }
        if [[ ${one%%/*} == browser ]]; then browser=1; else php=1; fi
    done
    (( browser_alone && php )) && die "--browser only goes with --only browser."
fi
wanted() {
    (( ${#only[@]} )) || return 0
    local one; for one in "${only[@]}"; do [[ ${one%%/*} == "$1" ]] && return 0; done; return 1
}
# The parts asked for, separated by commas; nothing when the whole suite is.
parts_of() {
    local one list=
    for one in ${only[@]+"${only[@]}"}; do
        [[ $one == "$1" ]] && return 0
        [[ $one == "$1"/* ]] && list+="${one#*/},"
    done
    printf '%s' "$list"
}
(( php || browser )) || die "--browser and --no-browser leave nothing to run."
(( php || ! matrix )) || die "--browser and --matrix do not go together."
contains "$database" "${DATABASES[@]}" || die "Unknown database: \"$database\". Expected: ${DATABASES[*]}"

# Told to the application through the environment, config.php being mounted
# read-only. Empty for SQLite, which needs nothing said.
db_env=()
if [[ $database != sqlite ]]; then
    db_env=(
        -e "STASHBIN_DB_DRIVER=$database"
        -e "STASHBIN_DB_HOST=$DB"
        -e "STASHBIN_DB_NAME=$DB_SCHEMA"
        -e "STASHBIN_DB_USER=$DB_USER"
        -e "STASHBIN_DB_PASS=$DB_PASS"
    )
fi

php_tag() {
    [[ $2 == apache ]] && echo "$1-apache" || echo "$1-fpm"
}

# Runs SQL as the server's administrator. Over TCP, even from inside: while they
# set themselves up, both servers answer on their socket and then restart.
db_admin() {
    if [[ $database == postgresql ]]; then
        podman exec -e "PGPASSWORD=$DB_ROOT" "$DB" psql -h 127.0.0.1 -U postgres -v ON_ERROR_STOP=1 -q "${@/#/-c}"
    else
        podman exec "$DB" "$database" -h 127.0.0.1 -u root -p"$DB_ROOT" -e "$*"
    fi
}

# Starts the database server, once per run, and waits until it answers. The
# tables are never created here: making them on an empty database is exactly
# what the application is expected to do on its own.
start_db() {
    # Asked of the container itself: "podman ps | grep -q" closes the pipe at the
    # first match, and pipefail then reports a running database as missing.
    [[ $(podman container inspect -f '{{.State.Running}}' "$DB" 2>/dev/null) == true ]] && return 0
    podman rm -f "$DB" >/dev/null 2>&1
    podman run -d --name "$DB" --network "$NET" \
        -e "MARIADB_ROOT_PASSWORD=$DB_ROOT" \
        -e "MARIADB_DATABASE=$DB_SCHEMA" \
        -e "MARIADB_USER=$DB_USER" \
        -e "MARIADB_PASSWORD=$DB_PASS" \
        -e "MYSQL_ROOT_PASSWORD=$DB_ROOT" \
        -e "MYSQL_DATABASE=$DB_SCHEMA" \
        -e "MYSQL_USER=$DB_USER" \
        -e "MYSQL_PASSWORD=$DB_PASS" \
        -e "POSTGRES_PASSWORD=$DB_ROOT" \
        "${DB_IMAGES[$database]}" >/dev/null || die "Could not start ${DB_IMAGES[$database]}."

    local i
    for i in $(seq 90); do
        db_admin 'SELECT 1' >/dev/null 2>&1 && return 0
        sleep 1
    done
    podman logs --tail 20 "$DB" >&2
    die "The database is not answering."
}

# Hands the next suite an empty database, as wiping the volume does for SQLite.
# Dropping the database takes the tables with it: what the application creates
# on the way back up is what the tests then read.
reset_db() {
    if [[ $database == postgresql ]]; then
        db_admin "DROP DATABASE IF EXISTS $DB_SCHEMA WITH (FORCE)" \
            "DROP ROLE IF EXISTS $DB_USER" \
            "CREATE ROLE $DB_USER LOGIN PASSWORD '$DB_PASS'" \
            "CREATE DATABASE $DB_SCHEMA OWNER $DB_USER"
    else
        db_admin "DROP DATABASE IF EXISTS \`$DB_SCHEMA\`;" \
            "CREATE DATABASE \`$DB_SCHEMA\` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;" \
            "GRANT ALL PRIVILEGES ON \`$DB_SCHEMA\`.* TO '$DB_USER'@'%';"
    fi >/dev/null 2>&1 || die "Could not empty the database."
}

# The image of an instance, built once: podman finds the rest in its cache.
build_app() {
    podman build --quiet -f "$CTX/Containerfile.$2" \
        --build-arg "PHP_TAG=$(php_tag "$1" "$2")" -t "stashbin-tests:$1-$2" "$CTX" >/dev/null 2>&1 \
        || die "Could not build image stashbin-tests:$1-$2."
}

# Starts a fresh instance and waits until it really answers.
# The arguments after the version and the server are passed through to
# "podman run" as-is (the "noauth" suite uses that to set STASHBIN_AUTH=0).
start_app() {
    local v=$1 s=$2 image="stashbin-tests:${1}-${2}"
    shift 2

    build_app "$v" "$s"

    podman rm -f "$APP" >/dev/null 2>&1
    podman volume rm -f "$VOL" >/dev/null 2>&1
    podman network exists "$NET" >/dev/null 2>&1 || podman network create "$NET" >/dev/null

    if [[ $database != sqlite ]]; then
        start_db
        reset_db
    fi

    podman run -d --name "$APP" --network "$NET" ${db_env[@]+"${db_env[@]}"} -e STASHBIN_API=1 "$@" \
        -e STASHBIN_MAIL_FROM=stashbin@example.org \
        -v "$REPO:/var/www/stashbin:ro,z" \
        -v "$VOL:/var/lib/stashbin:z" \
        "$image" >/dev/null || die "Could not start the container."

    local i
    for i in $(seq 60); do
        podman exec "$APP" curl -fsS -o /dev/null http://127.0.0.1/login.php 2>/dev/null && break
        sleep 0.25
        (( i == 60 )) && { podman logs --tail 20 "$APP" >&2; die "The application is not answering."; }
    done

    # The image has no mail program: this one keeps the last message, and
    # refuses a recipient the tests use for that.
    podman exec -i "$APP" sh -c 'cat > /usr/sbin/sendmail && chmod 755 /usr/sbin/sendmail' \
        < "$REPO/tests/fake-sendmail.sh" || die "Could not install the stand-in mail program."

    printf '%s\n' "$USER_PASS" | podman exec -i -u www-data "$APP" \
        php /var/www/stashbin/bin/user.php add "$USER_NAME" >/dev/null 2>&1 \
        || die "Could not create the test account."
}

# Runs a PHP test file inside the container, under the server's identity.
# The arguments after the suite name are appended to "podman exec".
run_php_suite() {
    local suite=$1
    shift
    podman exec -u www-data \
        -e "STASHBIN_URL=http://127.0.0.1" \
        -e "STASHBIN_USER=$USER_NAME" \
        -e "STASHBIN_PASS=$USER_PASS" \
        "$@" \
        "$APP" php "/var/www/stashbin/tests/$suite"
}

# One suite, and what came of it.
play() {
    local name=$1 suite=$2
    shift 2
    if run_php_suite "$suite.test.php" -e "STASHBIN_ONLY=$(parts_of "$suite")" "$@"; then
        record "$name" OK
    else
        record "$name" FAILED
    fi
}

# The three ordinary suites, then "noauth" on a fresh instance started without
# authentication: the setting is read when the server starts, so a second
# container is needed rather than a hot switch.
run_php_suites() {
    local v=$1 s=$2 prefix=${3:-} suite kind
    if wanted unit || wanted api || wanted security; then
        start_app "$v" "$s"
        for suite in unit api security; do
            wanted "$suite" && play "$prefix$suite" "$suite"
        done
    fi
    if wanted noauth; then
        start_app "$v" "$s" -e STASHBIN_AUTH=0
        play "${prefix}noauth" noauth -e STASHBIN_AUTH=0
    fi
    if wanted directory; then
        for kind in "${DIRECTORIES[@]}"; do
            [[ -z $(parts_of directory) ]] || contains "$kind" $(parts_of directory | tr , ' ') || continue
            start_directory "$kind"
            start_app "$v" "$s" "${directory_env[@]}"
            play "${prefix}directory-$kind" directory
        done
        podman rm -f "$DIRECTORY" >/dev/null 2>&1
    fi
    if wanted sso; then
        start_provider "$v" "$s"
        start_app "$v" "$s" "${provider_env[@]}"
        play "${prefix}sso" sso
        podman rm -f "$PROVIDER" >/dev/null 2>&1
    fi
}

# Starts Keycloak over HTTPS, with a certificate authority of its own, and waits
# until it answers. Fills provider_env with what an instance needs to use it.
start_provider() {
    local image="stashbin-tests:${1}-${2}" i
    build_app "$1" "$2"
    podman rm -f "$DIRECTORY" "$PROVIDER" "$APP" >/dev/null 2>&1
    podman volume rm -f "$TLS" >/dev/null 2>&1
    podman network exists "$NET" >/dev/null 2>&1 || podman network create "$NET" >/dev/null
    # The server runs under an account of its own, which has to read the key.
    podman run --rm -v "$TLS:/tls:z" -v "$REPO/tests/directory/certificate.sh:/certificate.sh:ro,z" "$image" \
        sh -c 'bash /certificate.sh sso && chmod 644 /tls/server.key' || die "Could not make a certificate."
    podman run -d --name "$PROVIDER" --network "$NET" --network-alias sso \
        -v "$TLS:/tls:ro,z" -v "$REPO/tests/sso/realm.json:/opt/keycloak/data/import/realm.json:ro,z" \
        -e KC_BOOTSTRAP_ADMIN_USERNAME=admin -e KC_BOOTSTRAP_ADMIN_PASSWORD=admin "$PROVIDER_IMAGE" \
        start-dev --import-realm --hostname=https://sso:8443 \
        --https-certificate-file=/tls/server.pem --https-certificate-key-file=/tls/server.key >/dev/null \
        || die "Could not start $PROVIDER_IMAGE."
    for i in $(seq 120); do
        podman logs "$PROVIDER" 2>&1 | grep 'Listening on' >/dev/null && break
        sleep 1
        (( i == 120 )) && { podman logs --tail 20 "$PROVIDER" >&2; die "The provider is not answering."; }
    done
    provider_env=(
        -v "$TLS:/tls:ro,z"
        # Ours, in tests/sso/answers.php, answers in its name.
        --add-host accounts.google.com:127.0.0.1
        -e STASHBIN_SSO_ISSUER=https://sso:8443/realms/example
        -e STASHBIN_SSO_CLIENT_ID=stashbin
        -e 'STASHBIN_SSO_CLIENT_SECRET=client-secret: 1/2+3%'
        -e STASHBIN_SSO_LABEL=Keycloak
        -e STASHBIN_SSO_CA=/tls/ca.pem
        -e STASHBIN_SSO_GROUP=stashbin
        -e STASHBIN_SSO_ADMIN_GROUP=stashbin-admins
    )
}

# Starts a directory and waits until it answers over TLS. Fills directory_env
# with what an instance needs to use it.
start_directory() {
    local kind=$1 image="stashbin-tests-$1" groups='ou=groups' reader='cn=reader,dc=example,dc=org' i
    [[ $kind == ad ]] && groups='CN=Users' reader='reader@example.org'
    podman build --quiet -f "$REPO/tests/directory/Containerfile.$kind" -t "$image" "$REPO/tests/directory" >/dev/null 2>&1 \
        || die "Could not build image $image."
    podman rm -f "$DIRECTORY" >/dev/null 2>&1
    podman network exists "$NET" >/dev/null 2>&1 || podman network create "$NET" >/dev/null
    podman run -d --name "$DIRECTORY" --network "$NET" --network-alias directory -h directory \
        -v "$TLS:/tls:z" "$image" >/dev/null || die "Could not start $image."
    for i in $(seq 90); do
        podman exec -e LDAPTLS_CACERT=/tls/ca.pem "$DIRECTORY" ldapsearch -H ldaps://directory -x \
            -D "$reader" -w Reader-pass-1 -s base -b dc=example,dc=org dn >/dev/null 2>&1 && break
        sleep 0.5
        (( i == 90 )) && { podman logs --tail 20 "$DIRECTORY" >&2; die "The directory is not answering."; }
    done
    # The volume first: run_browser_suite() takes it apart from the settings.
    directory_env=(
        -v "$TLS:/tls:ro,z"
        -e "STASHBIN_LDAP_TYPE=$kind"
        -e STASHBIN_LDAP_URI=ldaps://directory
        -e STASHBIN_LDAP_CA=/tls/ca.pem
        -e STASHBIN_LDAP_BASE=dc=example,dc=org
        -e "STASHBIN_LDAP_BIND_DN=$reader"
        -e STASHBIN_LDAP_BIND_PASS=Reader-pass-1
        -e "STASHBIN_LDAP_GROUP=cn=stashbin,$groups,dc=example,dc=org"
        -e "STASHBIN_LDAP_ADMIN_GROUP=cn=stashbin-admins,$groups,dc=example,dc=org"
    )
}

run_browser_suite() {
    podman build --quiet -f "$REPO/tests/Containerfile.browser" \
        -t "$BROWSER_IMAGE" "$REPO/tests" >/dev/null 2>&1 \
        || die "Could not build the browser test image."

    # A second instance on the same database, where the administrator imposes
    # rules (tests/browser/rules.mjs) and trusts a proxy (proxy.mjs). Settings are
    # read at startup.
    podman exec -d -u www-data -e STASHBIN_MAX_LIFETIME=86400 -e STASHBIN_MAX_READS=7 \
        -e STASHBIN_TRUST_PROXY=1 \
        "$APP" php -S 127.0.0.1:8098 -t /var/www/stashbin/public >/dev/null \
        || die "Could not start the instance with rules."

    # Another open to all (open.mjs), and one connected to a directory (signing-in.mjs).
    podman exec -d -u www-data -e STASHBIN_AUTH=0 \
        "$APP" php -S 127.0.0.1:8097 -t /var/www/stashbin/public >/dev/null \
        || die "Could not start the open instance."
    podman exec -d -u www-data "${directory_env[@]:2}" \
        "$APP" php -S 127.0.0.1:8096 -t /var/www/stashbin/public >/dev/null \
        || die "Could not start the instance with a directory."

    # "--network container:" makes the browser share the application's network
    # namespace: the app is therefore reachable on 127.0.0.1, an origin
    # browsers consider secure. Without this, crypto.subtle is unavailable and
    # nothing can be encrypted.
    #
    # The scripts are copied next to the dependencies: ES modules resolve by
    # walking up the tree, and /app is mounted read-only.
    podman run --rm --network "container:$APP" \
        -v "$REPO:/app:ro,z" \
        -e "STASHBIN_URL=http://127.0.0.1" \
        -e "STASHBIN_USER=$USER_NAME" \
        -e "STASHBIN_PASS=$USER_PASS" \
        -e "STASHBIN_BROWSER=$engine" \
        -e "STASHBIN_ONLY=$(parts_of browser)" \
        -e "STASHBIN_RULED_URL=http://127.0.0.1:8098" \
        -e "STASHBIN_OPEN_URL=http://127.0.0.1:8097" \
        -e "STASHBIN_COMPANY_URL=http://127.0.0.1:8096" \
        "$BROWSER_IMAGE" \
        sh -c 'cp -r /app/tests/browser.test.mjs /app/tests/browser /opt/harness/ && node /opt/harness/browser.test.mjs'
}

# ---------------------------------------------------------------------------
declare -a RESULTS
failed=0

record() {
    RESULTS+=("$1|$2")
    [[ $2 == OK ]] || failed=1
}

# Set once the options have been read: an unknown one, or --help, would otherwise
# take down the instance another run is using.
trap teardown EXIT

info "${BOLD}StashBin test set${OFF}"

if (( matrix )); then
    info "PHP suites on all eight combinations ($database), browser tests on $REF_VERSION/$REF_SERVER."
    for v in "${VERSIONS[@]}"; do
        for s in "${SERVERS[@]}"; do
            info ""
            info "${BOLD}══ PHP $v / $s ══${OFF}"
            run_php_suites "$v" "$s" "$v/$s "
        done
    done
    # The browser tests do not depend on the PHP version: one pass is enough.
    if (( browser )); then
        info ""
        info "${BOLD}══ Browser ($REF_VERSION/$REF_SERVER) ══${OFF}"
        start_directory ldap
        start_app "$REF_VERSION" "$REF_SERVER" "${directory_env[@]:0:2}"
        if run_browser_suite; then record "browser" OK; else record "browser" FAILED; fi
    fi
else
    info "PHP $version / $server / $database$( (( php )) || echo " — the browser tests alone, on $engine")$( (( browser )) || echo ' — without the browser tests')"
    (( php )) && run_php_suites "$version" "$server"
    if (( browser )); then
        # The "noauth" suite left an open instance behind: the browser, for its
        # part, plays the authenticated journey and needs an ordinary one.
        start_directory ldap
        start_app "$version" "$server" "${directory_env[@]:0:2}"
        if run_browser_suite; then record "$engine" OK; else record "$engine" FAILED; fi
    elif (( keep )); then
        start_app "$version" "$server"
    fi
fi

# ---------------------------------------------------------------------------
info ""
info "${BOLD}Summary${OFF}"
printf '%s\n' "${RESULTS[@]}" | column -t -s'|' | sed 's/^/  /'
info ""
if (( failed )); then
    printf '%sAt least one suite failed.%s\n' "$RED" "$OFF"
    exit 1
fi
printf '%sEvery suite passes.%s\n' "$GREEN" "$OFF"
exit 0
