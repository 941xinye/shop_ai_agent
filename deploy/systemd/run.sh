#!/bin/sh
set -eu
case "$1" in
    default) exec bin/php artisan queue:work database --queue=default --timeout=180 ;;
    team-1|team-2) exec bin/php artisan queue:work database --queue=team --timeout=180 --sleep=1 ;;
    environment) exec bin/php artisan queue:work environment --queue=environment-setup --timeout=7200 --tries=1 ;;
    clone) exec bin/php artisan queue:work site_clone --queue=site-clone --timeout=3600 --tries=1 ;;
    scheduler) exec bin/php artisan schedule:work ;;
    *) exit 64 ;;
esac
