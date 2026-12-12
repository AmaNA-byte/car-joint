# Car Joint on Render (or any Docker host): PHP 8.2 + Apache serving the whole site.
# Secrets are NOT in the image: Render mounts the private .env as a secret file at /etc/secrets/.env,
# and docker/start.sh copies it to /var/car_hub_private/ (readable by the web server only) at start-up.
FROM php:8.2-apache

# PHP extensions the site needs: the database driver and the code cache. (mbstring, curl, openssl and
# getimagesize() are built into the base image; intl/gd/zip are not used, so they are skipped to keep builds fast.)
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql opcache

RUN a2enmod rewrite headers expires deflate remoteip

COPY docker/apache-site.conf /etc/apache2/sites-available/000-default.conf
COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/carjoint.ini

COPY . /var/www/html
RUN chown -R www-data:www-data /var/www/html/uploads \
 && mkdir -p /var/car_hub_private/backups && chown www-data:www-data /var/car_hub_private/backups

# Where includes/env.php finds the private settings; Render sets PORT itself (10000 by default)
ENV CARJOINT_ENV=/var/car_hub_private/.env \
    PORT=10000
EXPOSE 10000
COPY docker/start.sh /usr/local/bin/carjoint-start
RUN chmod 755 /usr/local/bin/carjoint-start
CMD ["carjoint-start"]
