#!/bin/sh
# Test WebDAV server (FSD §8f tests): login from the environment, the
# never-answering port, the slow proxy (slow.php), then Apache in the foreground.
set -eu
htpasswd -bcB /etc/apache2/webdav.htpasswd "${WEBDAV_USER:?}" "${WEBDAV_PASSWORD:?}"
chown root:www-data /etc/apache2/webdav.htpasswd
chmod 640 /etc/apache2/webdav.htpasswd
/opt/webdav/tls-setup.sh
php /opt/webdav/silent.php &
PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:8098 /opt/webdav/slow.php >/dev/null 2>&1 &
exec apache2-foreground
