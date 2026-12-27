#!/usr/bin/env bash
# A certificate authority of our own and a certificate for this server, so that
# the tests go through the same verification as a real directory.
set -euo pipefail
name=${1:-directory}
mkdir -p /tls && cd /tls
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -keyout ca.key -out ca.pem -subj '/CN=StashBin test CA' 2>/dev/null
openssl req -newkey rsa:2048 -nodes -keyout server.key -out server.csr -subj "/CN=$name" 2>/dev/null
printf "subjectAltName=DNS:$name\n" > san
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 2 -extfile san -out server.pem 2>/dev/null
chmod 600 server.key ca.key
chmod 755 /tls && chmod 644 ca.pem
