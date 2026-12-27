#!/usr/bin/env bash
set -euo pipefail
bash /usr/local/bin/certificate.sh
# Everything but the rights on the shared folders, which take privileges a
# container does not have, and which no directory query ever looks at.
python3 - >/tmp/provision.log 2>&1 <<'PROVISION' || { grep -v '^ #' /tmp/provision.log | tail -30 >&2; exit 1; }
import sys
import samba.provision
from samba.netcmd.main import samba_tool

samba.provision.setsysvolacl = lambda *args, **kwargs: None
sys.exit(samba_tool(
    'domain', 'provision', '--realm=EXAMPLE.ORG', '--domain=EXAMPLE', '--server-role=dc', '--dns-backend=NONE',
    '--adminpass=Admin-pass-1', '--host-name=directory',
    '--option=server services = ldap', '--option=tls enabled = yes', '--option=tls keyfile = /tls/server.key',
    '--option=tls certfile = /tls/server.pem', '--option=tls cafile = /tls/ca.pem',
) or 0)
PROVISION
for who in reader alice bob carol; do
    samba-tool user create "$who" "${who^}-pass-1" >/dev/null
done
samba-tool group add stashbin >/dev/null
samba-tool group add stashbin-admins >/dev/null
# Bob is only in the first group through the second: Active Directory nests them.
samba-tool group addmembers stashbin alice,stashbin-admins >/dev/null
samba-tool group addmembers stashbin-admins bob >/dev/null
exec samba --foreground --no-process-group
