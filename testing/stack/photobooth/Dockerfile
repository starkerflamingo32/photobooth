# Photobooth for the virtual test setup: built from the source under test
# (context = fork working tree, or a clone of another ref), with photobooth-setup's glue (fake gphoto2, CUPS client
# config, apply-config) taken from the `setup` context, as in the deployed
# photobooth-setup/photobooth/Dockerfile. Keep the package list and the
# RemoteStorageService patch in step with that file.
FROM webdevops/php-apache:8.4

RUN echo "LimitRequestLine 12000" > /opt/docker/etc/httpd/conf.d/limits.conf \
    && curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        build-essential \
        ca-certificates \
        cups-client \
        curl \
        git \
        gnupg \
        libimage-exiftool-perl \
        nodejs \
        python3 \
        python3-pil \
        rsync \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# The CUPS client (lp) at the print stack's fixed version (fork FSD NFR-13.5),
# held. Keep CUPS_VERSION and CUPS_SNAPSHOT equal to photobooth-setup's
# cups/install-print-stack.sh (a test compares them).
ARG CUPS_VERSION=2.4.2-3+deb12u9
ARG CUPS_SNAPSHOT=20261129T132423Z
RUN echo "deb [check-valid-until=no] http://snapshot.debian.org/archive/debian/${CUPS_SNAPSHOT} bookworm main" \
        > /etc/apt/sources.list.d/print-stack-snapshot.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends --allow-downgrades \
        cups-client=${CUPS_VERSION} cups-common=${CUPS_VERSION} libcups2=${CUPS_VERSION} \
    && apt-mark hold cups-client cups-common libcups2 \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=setup gphoto2 /usr/local/bin/gphoto2
COPY --from=setup client.conf /etc/cups/client.conf
COPY --from=setup apply-config.php /opt/photobooth/apply-config.php
COPY --from=setup apply-config.sh /opt/docker/provision/entrypoint.d/50-photobooth-config.sh
# The printer status query runs on the booth host in production
# (BACKEND=canonselphyneo gutenprint53+usb -s); here the same command line
# reaches the simulated SELPHY in the cups container.
COPY --from=sim selphy_sim.py /usr/lib/cups/backend/gutenprint53+usb
# The laptop's web server rules (FSD NFR-15.8): what Apache must not hand out.
# The laptop's Debian Apache ignores .htaccess; this image honours it, so the
# rules are added here to run every test behind exactly the deployed ones.
COPY --from=setup-native booth-apache.conf /tmp/booth-apache.conf
RUN sed 's#@DIR@#/app#g' /tmp/booth-apache.conf > /opt/docker/etc/httpd/conf.d/20-booth-photobooth.conf \
    && rm /tmp/booth-apache.conf
# Test stack only: trust the test mail server's and the test WebDAV server's own CAs
# system-wide at start, so upstream's photo mail (PHPMailer, api/sendPic.php) can
# STARTTLS to it as it does to a real provider (FSD §8d tests) and the WebDAV upload
# reaches https://webdav with the certificate checked (NFR-15.14, NFR-15.15);
# booth-printd gets the mail CA via BOOTH_PRINT_MAIL_CAFILE.
RUN printf '%s\n' '#!/bin/sh' \
        'for ca in mail-sink webdav; do' \
        '    d=/run/${ca%-sink}-ca' \
        '    if [ -s "$d/ca.pem" ]; then cp "$d/ca.pem" "/usr/local/share/ca-certificates/booth-test-$ca.crt"; fi' \
        'done' \
        'update-ca-certificates >/dev/null' > /opt/docker/provision/entrypoint.d/60-mail-sink-ca.sh \
    && chmod 755 /opt/docker/provision/entrypoint.d/60-mail-sink-ca.sh
RUN chmod 755 /usr/local/bin/gphoto2 /opt/docker/provision/entrypoint.d/50-photobooth-config.sh \
        /usr/lib/cups/backend/gutenprint53+usb \
    && echo 'SIM_QUERY_URL=http://cups:8631' >> /etc/environment

WORKDIR /app
# Dependencies first, from the manifests only: a source change then rebuilds
# from `COPY . .` on with node_modules and vendor/ already in place (npm install
# and composer install below find nothing to fetch). The caches live in BuildKit
# cache mounts, not in the image.
COPY --chown=application:application package.json package-lock.json composer.json composer.lock ./
COPY --chown=application:application bin/composer bin/composer
COPY --chown=application:application tools/php-cs-fixer/composer.json tools/php-cs-fixer/composer.lock tools/php-cs-fixer/
COPY --chown=application:application tools/phplint/composer.json tools/phplint/composer.lock tools/phplint/
COPY --chown=application:application tools/phpstan/composer.json tools/phpstan/composer.lock tools/phpstan/
COPY --chown=application:application tools/phpunit/composer.json tools/phpunit/composer.lock tools/phpunit/
USER application
ENV COMPOSER_CACHE_DIR=/home/application/.cache/composer
RUN --mount=type=cache,target=/home/application/.npm,uid=1000,gid=1000 \
    --mount=type=cache,target=/home/application/.cache/composer,uid=1000,gid=1000 \
    npm install \
    && php bin/composer install --no-interaction --no-progress --no-autoloader

COPY --chown=application:application . .
# Same patch as photobooth-setup/photobooth/Dockerfile: RemoteStorageService
# reads the removed colors.button_font key and the PHP warning corrupts JSON.
RUN --mount=type=cache,target=/home/application/.npm,uid=1000,gid=1000 \
    --mount=type=cache,target=/home/application/.cache/composer,uid=1000,gid=1000 \
    git config --global --add safe.directory /app \
    && sed -i "s/\$config\['colors'\]\['button_font'\]/\$config['fonts']['button_font_color'] ?? '#ffffff'/" src/Service/RemoteStorageService.php \
    && git submodule update --init --depth 1 \
    && npm install \
    && npm run build \
    && mkdir -p data config \
    && touch welcome/.skip_welcome

USER root
# booth-printd, the booth's print service (FSD §2.3), as a supervisor program.
# Upstream refs built for characterisation (§17.5) have none.
RUN if [ -f /app/resources/booth-print/supervisor.conf ]; then \
        cp /app/resources/booth-print/supervisor.conf /opt/docker/etc/supervisor.d/booth-printd.conf; \
    fi
# The laptop mode file (FSD §16b): written by photobooth-setup's booth-mode as
# root on the laptop; here the test hook api/booth/test.php?op=mode writes it.
RUN mkdir -p /var/lib/photobooth-mode && chown application:application /var/lib/photobooth-mode
# The power watch's state (FSD FR-16b.19): written by photobooth-setup's booth-power
# as root on the laptop; here the test hook api/booth/test.php?op=power writes it.
RUN mkdir -p /run/booth-power && chown application:application /run/booth-power
