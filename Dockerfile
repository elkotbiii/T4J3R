FROM php:8.3-cli

ENV PHP_CLI_SERVER_WORKERS=8 \
    PORT=8080

RUN apt-get update \
 && apt-get install -y --no-install-recommends libonig-dev libcurl4-openssl-dev zbar-tools zxing-cpp-tools \
 && docker-php-ext-install mysqli mbstring curl \
 && rm -rf /var/lib/apt/lists/* \
 && printf '%s\n' \
      'upload_max_filesize=64M' \
      'post_max_size=64M' \
      'memory_limit=256M' \
      'max_execution_time=120' \
      'log_errors=1' \
      'error_log=/proc/self/fd/2' \
      > /usr/local/etc/php/conf.d/zz-bot.ini

WORKDIR /var/www/html
COPY . .

RUN mkdir -p backups kilwa/backups edid \
 && chmod 0777 backups kilwa/backups edid

EXPOSE 8080

CMD ["sh", "-c", "php set_webhook.php && exec php -S 0.0.0.0:${PORT:-8080} -t . router.php"]
