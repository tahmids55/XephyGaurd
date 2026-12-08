#!/bin/sh
set -e
cd /var/www/html
mkdir -p storage/app/private/evidence storage/app/public/downloads storage/framework/cache storage/framework/sessions storage/framework/views storage/logs /var/lib/xephyguard/net
chown www-data:www-data storage storage/app storage/app/public
chown -R www-data:www-data storage/app/private storage/framework /var/lib/xephyguard/net
# The local stack mounts storage/logs/proxy read-only (docker-compose.local.yml): skip it there, or web never starts.
if [ -d storage/logs/proxy ] && [ ! -w storage/logs/proxy ]; then
  find storage/logs -path storage/logs/proxy -prune -o -exec chown www-data:www-data {} +
else
  chown -R www-data:www-data storage/logs
fi
if [ -w storage/app/public/downloads ]; then
  chown -R www-data:www-data storage/app/public/downloads 2>/dev/null || true
fi
case "$1" in
  web)
    php artisan config:cache && php artisan route:cache && php artisan view:cache
    # Migrations run once, in the one-shot "migrate" service every app role waits for (I-CCC-24).
    exec supervisord -n -c /etc/supervisor/supervisord.conf ;;
  reverb)    exec su -s /bin/sh www-data -c "php artisan reverb:start --host=127.0.0.1 --port=8081" ;;
  worker)    exec su -s /bin/sh www-data -c "php artisan queue:work --sleep=1 --tries=3 --max-time=3600" ;;
  scheduler) exec su -s /bin/sh www-data -c "php artisan schedule:work" ;;
  artisan)   shift; exec php artisan "$@" ;;
  *)         exec "$@" ;;
esac
