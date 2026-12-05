# --- base: shared by all stages (PHP + Apache) ---
FROM php:8.4-apache AS base

# Global ServerName silences the "Could not reliably determine..." warning.
# The access log format is redefined to log the path without the query string,
# so the ?t=... access token never ends up in the logs.
RUN echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && echo 'LogFormat "%h %l %u %t \"%m %U %H\" %>s %O \"%{User-Agent}i\"" combined' \
        > /etc/apache2/conf-available/log-without-query.conf \
    && a2enconf servername log-without-query

# --- dev: index.php mounted from the host, see compose.yaml (target: dev) ---
FROM base AS dev

RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# --- prod (default target, must stay last): code baked in, non-root ---
FROM base AS prod

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && echo 'expose_php = Off' > "$PHP_INI_DIR/conf.d/prod.ini"

# Port 8080 (a non-root user cannot bind 80)
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:8080>/' /etc/apache2/sites-available/000-default.conf

# Code is owned by root, so the app user can read it but not modify it
COPY index.php /var/www/html/index.php

USER www-data

EXPOSE 8080
