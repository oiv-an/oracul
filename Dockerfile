FROM node:24-bookworm-slim AS ui
WORKDIR /app/frontend
COPY frontend/package*.json ./
RUN npm ci
COPY frontend/ ./
RUN npm run build

FROM php:8.4-apache
RUN docker-php-ext-install pdo_mysql && a2enmod rewrite \
 && sed -i 's|/var/www/html|/var/www/html/public|g' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\nOptions -Indexes\nFallbackResource /index.php\nDirectoryIndex index.php\nCGIPassAuth On\n</Directory>\n' >/etc/apache2/conf-enabled/oracul.conf
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY backend/ ./
ENV APP_ENV=prod APP_DEBUG=0
RUN apt-get update && apt-get install -y --no-install-recommends unzip ffmpeg \
 && rm -rf /var/lib/apt/lists/* && touch .env \
 && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-interaction --prefer-dist \
 && mkdir -p var/data var/tts-cache && chown -R www-data:www-data var
COPY --from=ui /app/backend/public/frontend public/frontend
RUN chmod -R a+rX bin config src public vendor && chmod 644 .env composer.json composer.lock
COPY start.sh /usr/local/bin/start-oracul
CMD ["sh","/usr/local/bin/start-oracul"]
