# Test WebDAV server of the virtual test setup (FSD §8f tests). Not deployed
# anywhere. Apache mod_dav, as on a NAS or a hosting package:
#   /dav/   WebDAV with Basic login (WEBDAV_USER / WEBDAV_PASSWORD), files
#           stored as they are (no PHP)
#   /       the same files read-only for everyone, PHP on: the public
#           website the QR codes and the gallery webpage point to
#   :8099   accepts connections and never answers (FR-8f.5 stall test)
#   :8098   slow proxy to /dav/: /slow/<ms>/dav/... holds each PUT <ms> ms
#           (FR-8g.9/8g.10 tests, slow.php)
FROM php:8.4-apache
RUN a2enmod dav dav_fs auth_basic \
    && sed -i 's#/var/www/html#/var/www/dav#' /etc/apache2/sites-available/000-default.conf \
    && mkdir -p /var/www/dav /var/lib/apache2/davlock \
    && chown www-data:www-data /var/www/dav /var/lib/apache2/davlock
COPY webdav.conf /etc/apache2/conf-enabled/booth-webdav.conf
COPY silent.php slow.php entrypoint.sh /opt/webdav/
RUN chmod 755 /opt/webdav/entrypoint.sh
EXPOSE 80 8098 8099
ENTRYPOINT ["/opt/webdav/entrypoint.sh"]
