# Test WebDAV server of the virtual test setup (FSD §8f tests). Not deployed
# anywhere. Apache mod_dav, as on a NAS or a hosting package:
#   /dav/   WebDAV with Basic login (WEBDAV_USER / WEBDAV_PASSWORD), files
#           stored as they are (no PHP)
#   /       the same files read-only for everyone, PHP on: the public
#           website the QR codes and the gallery webpage point to;
#           /photo.php?f=<path> sends a file below it (a webspace's download script)
#   :8099   accepts connections and never answers (FR-8f.5 stall test)
#   :8098   slow proxy to /dav/: /slow/<ms>/dav/... holds each PUT <ms> ms
#           (FR-8g.9/8g.10 tests, slow.php)
#   :443, :8443–8446  the same over TLS, with a valid, self-signed, expired and
#           other-host certificate (NFR-15.14, NFR-15.15 tests; tls.conf, tls-setup.sh)
FROM php:8.4-apache
RUN apt-get update && apt-get install -y --no-install-recommends openssl && rm -rf /var/lib/apt/lists/* \
    && a2enmod dav dav_fs auth_basic ssl proxy proxy_http headers setenvif alias \
    && sed -i 's#/var/www/html#/var/www/dav#' /etc/apache2/sites-available/000-default.conf \
    && sed -i 's#^\(\s*\)CustomLog .*#\1CustomLog /var/log/booth/http.log booth env=!booth_nolog#' /etc/apache2/sites-available/000-default.conf \
    && mkdir -p /var/www/dav /var/lib/apache2/davlock \
    && chown www-data:www-data /var/www/dav /var/lib/apache2/davlock
COPY webdav.conf /etc/apache2/conf-enabled/booth-webdav.conf
COPY tls.conf /etc/apache2/conf-enabled/booth-tls.conf
COPY silent.php slow.php logs.php photo.php entrypoint.sh tls-setup.sh /opt/webdav/
RUN chmod 755 /opt/webdav/entrypoint.sh /opt/webdav/tls-setup.sh
EXPOSE 80 443 8098 8099 8443 8444 8445 8446
ENTRYPOINT ["/opt/webdav/entrypoint.sh"]
