#!/bin/sh
# Certificates of the test WebDAV server (FSD NFR-15.14, NFR-15.15 tests), new on every start:
# a test CA (copied to /run/webdav-ca/ca.pem, which the photobooth container trusts), a valid
# certificate for "webdav", a self-signed one, an expired one and one for another host.
set -eu
D=/etc/booth-tls
rm -rf "$D"
mkdir -p "$D/newcerts"
cd "$D"
: >index.txt
echo 1000 >serial
cat >ca.cnf <<CNF
[ ca ]
default_ca = test_ca
[ test_ca ]
dir = $D
database = \$dir/index.txt
new_certs_dir = \$dir/newcerts
serial = \$dir/serial
default_md = sha256
policy = any
copy_extensions = copy
unique_subject = no
[ any ]
commonName = supplied
CNF
q() { "$@" >/dev/null 2>&1; }
q openssl req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.pem -days 3650 \
    -subj "/CN=booth-test WebDAV CA" -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign"
csr() { # name host
    q openssl req -newkey rsa:2048 -nodes -keyout "$1.key" -out "$1.csr" -subj "/CN=$2" -addext "subjectAltName=DNS:$2"
}
sign() { # name startdate enddate
    q openssl ca -batch -config ca.cnf -cert ca.pem -keyfile ca.key -in "$1.csr" -out "$1.pem" -notext \
        -startdate "$2" -enddate "$3"
}
now=$(date -u +%Y%m%d%H%M%SZ)
later=$(date -u -d '+2 years' +%Y%m%d%H%M%SZ)
csr valid webdav
sign valid "$now" "$later"
csr otherhost other.example
sign otherhost "$now" "$later"
csr expired webdav
sign expired 20200101000000Z 20200201000000Z
q openssl req -x509 -newkey rsa:2048 -nodes -keyout selfsigned.key -out selfsigned.pem -days 730 \
    -subj "/CN=webdav" -addext "subjectAltName=DNS:webdav"
chmod 644 ./*.pem
chmod 640 ./*.key
chgrp www-data ./*.key
mkdir -p /run/webdav-ca
cp ca.pem /run/webdav-ca/ca.pem.new
mv /run/webdav-ca/ca.pem.new /run/webdav-ca/ca.pem
mkdir -p /var/log/booth
: >/var/log/booth/http.log
for p in 443 8443 8444 8445 8446; do : >"/var/log/booth/tls-$p.log"; done
