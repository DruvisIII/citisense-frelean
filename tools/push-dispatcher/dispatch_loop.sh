#!/bin/sh
# ============================================================
# PUSH DISPATCHER WORKER (CitiSense frelean copy)
# ------------------------------------------------------------
# The admin website saves report updates and announcements in the
# database; the API's push_dispatch.php sends the push notifications
# for them. This worker calls it every few seconds, so residents get
# a push shortly after the barangay changes their report.
#
# Variables (set on this Railway service):
#   API_URL                   e.g. https://${{api.RAILWAY_PUBLIC_DOMAIN}}
#   PUSH_DISPATCH_SECRET      the same value as on the api service,
#                             e.g. ${{api.PUSH_DISPATCH_SECRET}}
#   DISPATCH_INTERVAL_SECONDS optional, default 15
# ============================================================
set -u

API_URL="${API_URL:-}"
SECRET="${PUSH_DISPATCH_SECRET:-}"
INTERVAL="${DISPATCH_INTERVAL_SECONDS:-15}"

if [ -z "$API_URL" ] || [ -z "$SECRET" ]; then
    echo "Set API_URL and PUSH_DISPATCH_SECRET on this service." >&2
    exit 1
fi
case "$API_URL" in
    http://*|https://*) ;;
    *) API_URL="https://$API_URL" ;;
esac
URL="${API_URL%/}/push_dispatch.php"

echo "Push dispatcher: calling $URL every ${INTERVAL}s"

while true; do
    # The key is sent in the request body, so it never appears in logs.
    body=$(curl -sS --max-time 110 -w '\n%{http_code}' \
        --data-urlencode "key=$SECRET" "$URL" 2>&1)
    code=$(printf '%s\n' "$body" | tail -n 1)
    reply=$(printf '%s\n' "$body" | sed '$d')

    # Log only errors and runs that sent something (not every quiet run).
    if [ "$code" != "200" ]; then
        echo "$(date -u '+%Y-%m-%dT%H:%M:%SZ') HTTP $code: $reply"
    elif ! printf '%s' "$reply" | grep -q '"reports":0,"announcements":0,"pushesSent":0,"announcementsUpdated":0'; then
        echo "$(date -u '+%Y-%m-%dT%H:%M:%SZ') $reply"
    fi

    sleep "$INTERVAL"
done
