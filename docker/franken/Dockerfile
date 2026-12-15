# FrankenPHP: ZTS PHP + Caddy. parallel eklentisi sadece ZTS'de derlendiği için thread örnekleri burada çalışır.
# Composer ve CLI işleri de bu imajla yapılıyor.
FROM dunglas/frankenphp:1-php8.4

RUN install-php-extensions parallel pcntl posix sockets zip opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /app
