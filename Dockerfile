FROM php:8.4-apache

RUN apt-get update && apt-get install -y \
		libzip-dev \
		libcurl4-openssl-dev \
	&& docker-php-ext-install -j$(nproc) curl zip \
	&& rm -rf /var/lib/apt/lists/*

RUN echo "upload_max_filesize=2000M" > /usr/local/etc/php/conf.d/uploads.ini \
	&& echo "post_max_size=2100M" >> /usr/local/etc/php/conf.d/uploads.ini \
	&& echo "max_execution_time=600" >> /usr/local/etc/php/conf.d/uploads.ini

RUN a2enmod rewrite

COPY src /var/www/html