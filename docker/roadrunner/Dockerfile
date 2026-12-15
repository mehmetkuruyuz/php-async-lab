# RoadRunner: HTTP'yi Go karşılar, isteği ayakta duran PHP process'lerine verir.
FROM ghcr.io/roadrunner-server/roadrunner:2025.1 AS rr

FROM php:8.4-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pcntl posix sockets zip opcache

COPY --from=rr /usr/bin/rr /usr/local/bin/rr
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /app
