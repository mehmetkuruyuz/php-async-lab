# Klasik PHP-FPM: her istek sıfırdan başlar.
FROM php:8.4-fpm

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pcntl posix sockets zip opcache

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/fpm/www.conf /usr/local/etc/php-fpm.d/zz-app.conf

WORKDIR /app
