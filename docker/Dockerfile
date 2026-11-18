# Laravel API — PHP 8.5 (FPM). OPcache 는 PHP 8.5 부터 기본으로 들어 있어 따로 설치하지 않는다.
FROM php:8.5.12-fpm

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev default-mysql-client \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip bcmath pcntl \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY fpm-pool.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

WORKDIR /var/www/html
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
