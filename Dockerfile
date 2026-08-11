FROM php:8.3-cli-alpine

RUN apk add --no-cache ca-certificates oniguruma-dev \
    && docker-php-ext-install mbstring \
    && echo "date.timezone = Asia/Shanghai" > /usr/local/etc/php/conf.d/timezone.ini \
    && apk del oniguruma-dev

WORKDIR /var/www

COPY app/ /var/www/app/

RUN curl -sSL -o /var/www/cacert.pem https://curl.se/ca/cacert.pem \
    && mkdir -p /var/www/app/data /var/www/app/data/jobs \
    && chown -R www-data:www-data /var/www

EXPOSE 17891

USER www-data

CMD ["php", "-S", "0.0.0.0:17891", "-t", "/var/www/app", "/var/www/app/router.php"]
