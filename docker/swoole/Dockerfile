# Swoole: sunucuyu PHP'nin kendisi açar, içinde event loop ve coroutine var.
FROM php:8.4-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
# io_uring açık derlenirse Docker'ın seccomp profili yüzünden worker düşüyor.
RUN IPE_SWOOLE_WITHOUT_IOURING=1 install-php-extensions swoole pcntl posix sockets zip opcache

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /app
