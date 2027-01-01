#!/usr/bin/env bash
set -euo pipefail
bash /usr/local/bin/certificate.sh
BASE=dc=example,dc=org
mkdir -p /run/slapd /srv/ldap
cat > /srv/slapd.conf <<CONF
include /etc/ldap/schema/core.schema
include /etc/ldap/schema/cosine.schema
include /etc/ldap/schema/inetorgperson.schema
modulepath /usr/lib/ldap
moduleload back_mdb
TLSCACertificateFile /tls/ca.pem
TLSCertificateFile /tls/server.pem
TLSCertificateKeyFile /tls/server.key
# What is outside of this tree is another server's business, as in a forest of domains.
referral ldap://elsewhere.example.org
database mdb
suffix "$BASE"
rootdn "cn=root,$BASE"
rootpw rootpassword
directory /srv/ldap
index objectClass,uid,entryUUID eq
access to attrs=userPassword by anonymous auth by * none
access to attrs=member by dn.exact="cn=reader,$BASE" read by * none
access to dn.exact="$BASE" by dn.exact="cn=reader,$BASE" read by dn.exact="cn=blind,$BASE" read by dn.exact="cn=short-sighted,$BASE" read by * none
access to * by dn.exact="cn=reader,$BASE" read by dn.exact="cn=short-sighted,$BASE" read by * none
CONF
person() {
    printf 'dn: uid=%s,ou=people,%s\nobjectClass: inetOrgPerson\nuid: %s\ncn: %s\nsn: %s\nuserPassword: %s\n\n' \
        "$1" "$BASE" "$1" "$1" "$1" "$2"
}
{
    printf 'dn: %s\nobjectClass: dcObject\nobjectClass: organization\ndc: example\no: Example\n\n' "$BASE"
    printf 'dn: cn=reader,%s\nobjectClass: organizationalRole\nobjectClass: simpleSecurityObject\ncn: reader\nuserPassword: Reader-pass-1\n\n' "$BASE"
    # Signs in, sees the root of the tree, and nobody in it.
    printf 'dn: cn=blind,%s\nobjectClass: organizationalRole\nobjectClass: simpleSecurityObject\ncn: blind\nuserPassword: Blind-pass-1\n\n' "$BASE"
    # Sees everything but who is in the groups.
    printf 'dn: cn=short-sighted,%s\nobjectClass: organizationalRole\nobjectClass: simpleSecurityObject\ncn: short-sighted\nuserPassword: Short-pass-1\n\n' "$BASE"
    for ou in people groups; do printf 'dn: ou=%s,%s\nobjectClass: organizationalUnit\nou: %s\n\n' $ou "$BASE" $ou; done
    for who in alice bob carol; do person $who "${who^}-pass-1"; done
    printf 'dn: cn=stashbin,ou=groups,%s\nobjectClass: groupOfNames\ncn: stashbin\nmember: uid=alice,ou=people,%s\nmember: uid=bob,ou=people,%s\n\n' "$BASE" "$BASE" "$BASE"
    printf 'dn: cn=stashbin-admins,ou=groups,%s\nobjectClass: groupOfNames\ncn: stashbin-admins\nmember: uid=bob,ou=people,%s\n\n' "$BASE" "$BASE"
} > /srv/people.ldif
slapadd -f /srv/slapd.conf -l /srv/people.ldif
exec slapd -f /srv/slapd.conf -h 'ldap:/// ldaps:///' -d 0
