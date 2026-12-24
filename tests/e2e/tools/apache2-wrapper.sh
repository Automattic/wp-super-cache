#!/usr/bin/env bash

##
##  The WordPress base image installs WordPress, then launches apache directly.
##  See: https://github.com/docker-library/wordpress/blob/b9af6087524edc719249f590940b34ef107c95ca/latest/php7.4/apache/docker-entrypoint.sh
##
##  This wrapper hijacks that part of the process, and sets up WordPress too.
##

sed -i "s/^Listen 80$/Listen $SUPER_CACHE_E2E_PORT/g" /etc/apache2/ports.conf

wp core install \
	--allow-root \
	--url="http://localhost:$SUPER_CACHE_E2E_PORT" \
	--path=/var/www/html \
	--title='Super Cache e2e' \
	--admin_user="$SUPER_CACHE_E2E_ADMIN_USER" \
	--admin_password="$SUPER_CACHE_E2E_ADMIN_PASSWORD" \
	--admin_email=fake@example.com

wp rewrite structure '/%year%/%monthnum%/%postname%/'\
	--allow-root \
	--path=/var/www/html

# The site lives on localhost:$SUPER_CACHE_E2E_PORT, and a Host with a port only
# uses supercache files when it is the port the site names.
wp config set WPSC_SUPERCACHE_PORT "$SUPER_CACHE_E2E_PORT" \
	--raw \
	--type=constant \
	--allow-root \
	--path=/var/www/html

# Start Apache. exec makes it PID 1, so it gets the stop signal from Docker.
# Without it, Docker waits 10 seconds and then kills the container.
exec apache2-foreground
