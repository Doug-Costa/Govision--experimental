# GO Vision: mesma base do Admin Laravel (FrankenPHP + PHP 8.3), com gd para imagens.
FROM dunglas/frankenphp:1-php8.3 AS base
RUN install-php-extensions gd pdo_sqlite intl zip opcache pcntl \
 && apt-get update && apt-get install -y --no-install-recommends tini && rm -rf /var/lib/apt/lists/*
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-govision.ini
WORKDIR /app

# Estágio de dependências (sem dev).
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-req=ext-gd --ignore-platform-req=ext-intl

FROM base AS release
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=vendor /app/vendor /app/vendor
COPY . /app
RUN rm -rf /app/tests /app/docker /app/.env /app/storage/app/private/* /app/database/*.sqlite \
 && composer dump-autoload --no-dev --optimize --classmap-authoritative \
 && APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= php artisan package:discover \
 && rm /usr/bin/composer \
 && chown -R 10001:10001 /app/storage /app/bootstrap/cache
COPY docker/Caddyfile /etc/govision/Caddyfile
USER 10001
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 CMD ["php", "-r", "exit(@file_get_contents('http://127.0.0.1:8080/up') === false ? 1 : 0);"]
ENTRYPOINT ["/usr/bin/tini", "--"]
CMD ["frankenphp", "run", "--config", "/etc/govision/Caddyfile", "--adapter", "caddyfile"]
