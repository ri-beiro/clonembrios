FROM php:8.4.27-apache

RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite \
    && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && printf 'display_errors=Off\ndisplay_startup_errors=Off\nlog_errors=On\n' > /usr/local/etc/php/conf.d/zz-mbescala-producao.ini

COPY *.php favicon.ico /var/www/html/
COPY api/ /var/www/html/api/
COPY auth/ /var/www/html/auth/
COPY assets/ /var/www/html/assets/
COPY css/ /var/www/html/css/
COPY js/ /var/www/html/js/
COPY webfonts/ /var/www/html/webfonts/
COPY uploads/ /var/www/html/uploads/

RUN chown -R www-data:www-data /var/www/html/uploads
