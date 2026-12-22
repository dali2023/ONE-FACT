#!/bin/sh
# Planificateur léger : file de tâches chaque minute, relances/notifications chaque heure, facturation automatique chaque jour.
cd /app
last_hour=""
last_day=""
while true; do
    php bin/console app:jobs:work --limit=50 >/dev/null 2>&1
    h=$(date +%Y%m%d%H)
    d=$(date +%Y%m%d)
    if [ "$h" != "$last_hour" ]; then
        last_hour=$h
        php bin/console app:notifications:scan 2>&1 | tail -n 3
        php bin/console app:reminders:send 2>&1 | tail -n 3
    fi
    if [ "$d" != "$last_day" ] && [ "$(date +%H)" -ge 5 ]; then
        last_day=$d
        php bin/console app:invoicing:auto 2>&1 | tail -n 3
        php bin/console app:contracts:invoice 2>&1 | tail -n 3
        php bin/console app:audit:verify 2>&1 | tail -n 3
    fi
    sleep 60
done
