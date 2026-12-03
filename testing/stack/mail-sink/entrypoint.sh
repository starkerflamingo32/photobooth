#!/bin/sh
# A fresh CA and server certificate for "mail-sink" on every start; the CA goes
# to the shared volume booth-printd's sender verifies the server with
# (BOOTH_PRINT_MAIL_CAFILE in testing/compose.yaml).
set -eu
d=/etc/mail-sink
mkdir -p "$d" /run/mail-ca
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=mail-sink test CA" \
    -keyout "$d/ca.key" -out "$d/ca.pem" 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj "/CN=mail-sink" -keyout "$d/server.key" -out "$d/server.csr" 2>/dev/null
printf 'subjectAltName=DNS:mail-sink\nbasicConstraints=CA:FALSE\nextendedKeyUsage=serverAuth\n' > "$d/ext.cnf"
openssl x509 -req -in "$d/server.csr" -CA "$d/ca.pem" -CAkey "$d/ca.key" -CAcreateserial -days 2 \
    -extfile "$d/ext.cnf" -out "$d/server.pem" 2>/dev/null
cp "$d/ca.pem" /run/mail-ca/ca.pem
chmod 644 /run/mail-ca/ca.pem
exec python3 -u /opt/mail-sink/mail_sink.py
