#!/bin/sh
set -eu

cd /var/www/html

php artisan storage:link --force || true
php artisan config:clear
php artisan migrate --force

# These seeders are idempotent and do not create development/demo users.
php artisan db:seed --class='Database\Seeders\RoleSeeder' --force
php artisan db:seed --class='Database\Seeders\PermissionSeeder' --force

exec apache2-foreground
