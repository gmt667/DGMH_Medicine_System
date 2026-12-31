# Web server for hosts that use Docker, such as Railway. XAMPP does not need it.
FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql \
 && sed -ri 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && printf 'display_errors=Off\nlog_errors=On\nerror_log=/dev/stderr\nexpose_php=Off\n' > /usr/local/etc/php/conf.d/dgmh.ini
COPY . /var/www/html/
# The host chooses the port and gives it in PORT.
CMD ["sh", "-c", "sed -ri \"s/^Listen .*/Listen ${PORT:-80}/\" /etc/apache2/ports.conf && sed -ri \"s/<VirtualHost .*>/<VirtualHost *:${PORT:-80}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
