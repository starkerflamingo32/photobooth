#!/bin/sh
# Test WebDAV server (FSD §8f tests): login from the environment, the
# never-answering port, then Apache in the foreground.
set -eu
htpasswd -bcB /etc/apache2/webdav.htpasswd "${WEBDAV_USER:?}" "${WEBDAV_PASSWORD:?}"
chown root:www-data /etc/apache2/webdav.htpasswd
chmod 640 /etc/apache2/webdav.htpasswd
php /opt/webdav/silent.php &
exec apache2-foreground
