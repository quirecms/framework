#!/bin/sh
set -e

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then

	if [ -z "$(ls -A 'vendor/' 2>/dev/null)" ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	if [ "$APP_ENV" != 'prod' ]; then
		# In development, commands run either as root or as the host user (`docker compose exec -u`),
		# so var/ and the local storage disks must stay writable for both
		mkdir -p var/cache var/log var/share storage/public storage/private
		chmod -R a+rwX var storage
	fi

	# Display information about the current project
	# Or about an error in project initialization
	php bin/console -V

	# Quire always stores its data in PostgreSQL, so the database must be reachable before serving requests
	echo 'Waiting for database to be ready...'
	ATTEMPTS_LEFT_TO_REACH_DATABASE=60
	until [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ] || DATABASE_ERROR=$(php bin/console dbal:run-sql -q "SELECT 1" 2>&1); do
		if [ $? -eq 255 ]; then
			# If the Doctrine command exits with 255, an unrecoverable error occurred
			ATTEMPTS_LEFT_TO_REACH_DATABASE=0
			break
		fi
		sleep 1
		ATTEMPTS_LEFT_TO_REACH_DATABASE=$((ATTEMPTS_LEFT_TO_REACH_DATABASE - 1))
		echo "Still waiting for database to be ready... Or maybe the database is not reachable. $ATTEMPTS_LEFT_TO_REACH_DATABASE attempts left."
	done

	if [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ]; then
		echo 'The database is not up or not reachable:'
		echo "$DATABASE_ERROR"
		exit 1
	else
		echo 'The database is now ready and reachable'
	fi

	# Run whatever is pending: the app's own migrations, then those of Quire core and its extensions.
	# Containers started alongside the one that does (e.g. the worker) set QUIRE_SKIP_MIGRATIONS=1.
	# The image is built without a database, so its cached app and compiled assets don't include the
	# enabled extensions and theme yet: Quire's migrate then rebuilds both, and runs the migrations of
	# the enabled extensions in the rebuilt app. (Development rebuilds by itself.)
	if [ "${QUIRE_SKIP_MIGRATIONS:-0}" != '1' ]; then
		php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing --allow-no-migration
		php bin/console quire:migrations:migrate --no-interaction --allow-no-migration
	elif [ "$APP_ENV" = 'prod' ]; then
		php bin/console quire:app:refresh
	fi

	# Indexes of sortable and filterable content fields follow the enabled extensions' declarations
	if [ "${QUIRE_SKIP_MIGRATIONS:-0}" != '1' ]; then
		php bin/console quire:content:sync-indexes
	fi

	echo 'PHP app ready!'
fi

exec docker-php-entrypoint "$@"
