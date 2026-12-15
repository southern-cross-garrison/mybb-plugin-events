#!/bin/sh
# Certificates for the Garrison Connect suite, minted into the image at build time.
#
# Garrison Connect boards only talk to each other over HTTPS that curl verifies against the
# operating system's trust store, so the test boards need certificates the containers
# trust - and one they do not, to prove the check is really made. Two CAs:
#
#   trusted    installed into the system store; signs the boards' certificate, whose names
#              are the network aliases in docker-compose.yml (garrison-a.test and so on).
#   untrusted  installed nowhere; signs the certificate untrusted-*.test is served with.
#
# Every certificate is backdated to 2020. libfaketime moves OpenSSL's clock along with
# PHP's, and the suite parks it at TEST_NOW - a certificate issued "now" by a build run
# after that date is not yet valid under the test clock, and every connection fails as
# though the CA were wrong. `openssl ca` is used rather than `req -x509`/`x509 -req`
# because it is the one way to set a start date on every OpenSSL the images carry.
set -eu

OUT="${1:-/etc/connect-certs}"
WORK="$(mktemp -d)"
mkdir -p "$OUT"

START=20200101000000Z
END=20991231235959Z

# The config names the extension block's subjectAltName from the environment, and OpenSSL
# resolves that whenever it loads the file - for `req` as much as for `ca` - so it needs a
# value even where nothing reads it.
export SAN="DNS:unused"

cnf() {
    # $1 = CA directory
    cat <<EOF
[ ca ]
default_ca = test_ca

[ test_ca ]
dir             = $1
database        = $1/index.txt
serial          = $1/serial
new_certs_dir   = $1
default_md      = sha256
policy          = anything
unique_subject  = no
copy_extensions = none

[ anything ]
commonName = supplied

[ req ]
distinguished_name = dn
prompt             = no

[ dn ]
CN = placeholder

[ v3_ca ]
basicConstraints       = critical, CA:true
keyUsage               = critical, keyCertSign, cRLSign
subjectKeyIdentifier   = hash

[ server ]
basicConstraints       = critical, CA:false
keyUsage               = critical, digitalSignature, keyEncipherment
extendedKeyUsage       = serverAuth
subjectKeyIdentifier   = hash
authorityKeyIdentifier = keyid
subjectAltName         = \$ENV::SAN
EOF
}

# make_ca NAME COMMON_NAME
make_ca() {
    dir="$WORK/$1"
    mkdir -p "$dir"
    : > "$dir/index.txt"
    echo 1000 > "$dir/serial"
    cnf "$dir" > "$dir/ca.cnf"
    openssl genrsa -out "$dir/ca.key" 2048 2>/dev/null
    openssl req -new -key "$dir/ca.key" -subj "/CN=$2" -out "$dir/ca.csr" -config "$dir/ca.cnf"
    openssl ca -batch -selfsign -config "$dir/ca.cnf" -keyfile "$dir/ca.key" \
        -in "$dir/ca.csr" -out "$dir/ca.pem" -extensions v3_ca \
        -startdate "$START" -enddate "$END" -notext 2>/dev/null
}

# make_cert CA NAME COMMON_NAME SAN
make_cert() {
    dir="$WORK/$1"
    openssl genrsa -out "$OUT/$2.key" 2048 2>/dev/null
    openssl req -new -key "$OUT/$2.key" -subj "/CN=$3" -out "$dir/$2.csr" -config "$dir/ca.cnf"
    SAN="$4" openssl ca -batch -config "$dir/ca.cnf" -cert "$dir/ca.pem" -keyfile "$dir/ca.key" \
        -in "$dir/$2.csr" -out "$OUT/$2.pem" -extensions server \
        -startdate "$START" -enddate "$END" -notext 2>/dev/null
}

make_ca trusted "Garrison Connect Test CA"
make_ca untrusted "Garrison Connect Untrusted Test CA"

make_cert trusted server "garrison-a.test" \
    "DNS:garrison-a.test,DNS:garrison-b.test,DNS:garrison-c.test"
make_cert untrusted untrusted "untrusted-b.test" "DNS:untrusted-b.test"

cp "$WORK/trusted/ca.pem" "$OUT/ca.pem"
chmod 0644 "$OUT"/*.pem
chmod 0640 "$OUT"/*.key
chgrp www-data "$OUT"/*.key 2>/dev/null || true

rm -rf "$WORK"
