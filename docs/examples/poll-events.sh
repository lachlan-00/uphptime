#!/bin/sh
# Polls a uPHPtime node's event feed and runs your own action for each down or recovered event.
# Run it every minute or so from cron or a systemd timer, on a different host or network than the node.
#
# It alerts (once per incident, not once per poll) when:
#   - the node is unreachable or keeps timing out (after FAILURE_THRESHOLD failed polls in a row);
#   - the node answers but has stopped checking (status.last_check_at is older than status.stale_after_seconds);
#   - the key was rejected (revoked, expired or wrong), which retrying cannot fix.
# It also tells you when the node is reachable or checking again, and then handles each down/recovered event.
#
# CREATING ACCESS
#   1. On the node, create a puller (a named key for one script) and note the token it prints. It is shown once:
#        php bin/uphptime pullers:add --id=cron --label="Monitoring box" --groups=prod --events=down,recovered
#      --groups and --events limit what this puller can read; --rate-limit and --expires bound its use.
#   2. Give the script the node address and the token as environment variables:
#        export UPHPTIME_URL=https://node.example.com
#        export UPHPTIME_PULLER_TOKEN='uph_<key id>.<secret>'
#      Keep the token out of the crontab itself: put the exports in a file only its user can read and source it.
#   3. Rotate it later with pullers:keys:rotate (the old key keeps working for 24 hours by default), revoke one with
#      pullers:keys:retire, and see when each puller last polled with pullers:list.
#   The feed needs pinger_enabled on the node, like the rest of the HTTP API.
#
# PRIMARY NODE FAILURE
#   A failed or timed-out poll means the node cannot be reached from where this script runs. To also watch a second
#   node, run the script again with that node's UPHPTIME_URL, token and a different STATE_FILE; each node has its
#   own event ids.
#
# JIRA (optional)
#   Set JIRA_WEBHOOK_URL to the URL of a Jira Automation "Incoming webhook" rule and each down/recovered event is
#   POSTed to it as JSON (the event fields plus "node", the node address). If the rule has a secret, also set
#   JIRA_WEBHOOK_SECRET; it is sent as X-Automation-Webhook-Token. If Jira does not accept an event the cursor stays
#   before it and the next run retries, so the rule must tolerate a repeat (docs/notifications.md shows how).
#
# Needs curl and jq. Optional settings: STATE_FILE, TIMEOUT (seconds per request), RETRIES, FAILURE_THRESHOLD,
# JIRA_WEBHOOK_URL, JIRA_WEBHOOK_SECRET.
# Exit codes: 0 healthy, 1 node unreachable, 2 key rejected, 3 node is up but not checking, 4 Jira refused an event,
# 64 bad setup.

set -u

BASE_URL=${UPHPTIME_URL:-}
TOKEN=${UPHPTIME_PULLER_TOKEN:-}
STATE_FILE=${STATE_FILE:-${HOME:-.}/.uphptime-state}
TIMEOUT=${TIMEOUT:-15}
RETRIES=${RETRIES:-3}
FAILURE_THRESHOLD=${FAILURE_THRESHOLD:-2}
JIRA_WEBHOOK_URL=${JIRA_WEBHOOK_URL:-}
JIRA_WEBHOOK_SECRET=${JIRA_WEBHOOK_SECRET:-}

if [ -z "$BASE_URL" ] || [ -z "$TOKEN" ]; then
    echo 'Set UPHPTIME_URL and UPHPTIME_PULLER_TOKEN.' >&2
    exit 64
fi
for tool in curl jq; do
    command -v "$tool" >/dev/null 2>&1 || { echo "$tool is required." >&2; exit 64; }
done

# Replace this with your own action: send mail, call a webhook, page someone and so on.
send_alert() {
    echo "ALERT: $1 - $2"
}

after=0
failures=0
unreachable_alerted=0
stale_alerted=0
auth_alerted=0

if [ -f "$STATE_FILE" ]; then
    while IFS='=' read -r key value; do
        case "$value" in
            '' | *[!0-9]*) continue ;;
        esac
        case "$key" in
            after) after=$value ;;
            failures) failures=$value ;;
            unreachable_alerted) unreachable_alerted=$value ;;
            stale_alerted) stale_alerted=$value ;;
            auth_alerted) auth_alerted=$value ;;
        esac
    done <"$STATE_FILE"
fi

save_state() {
    printf 'after=%s\nfailures=%s\nunreachable_alerted=%s\nstale_alerted=%s\nauth_alerted=%s\n' \
        "$after" "$failures" "$unreachable_alerted" "$stale_alerted" "$auth_alerted" >"$STATE_FILE.tmp" &&
        mv "$STATE_FILE.tmp" "$STATE_FILE"
}

body=$(mktemp) || exit 64
headers=$(mktemp) || exit 64
trap 'rm -f "$body" "$headers" "$body.events" "$body.row" "$body.jira"' EXIT INT TERM

# Posts one event (a compact JSON line) to the Jira Automation webhook; succeeds without doing anything when it is unset.
send_jira() {
    [ -n "$JIRA_WEBHOOK_URL" ] || return 0
    printf '%s' "$1" | jq -c --arg node "$BASE_URL" '. + {node: $node}' >"$body.jira" || return 1
    # The URL and secret go in a config file on stdin so they never show in the process list.
    jira_status=$({
        printf 'url = "%s"\n' "$JIRA_WEBHOOK_URL"
        [ -z "$JIRA_WEBHOOK_SECRET" ] || printf 'header = "X-Automation-Webhook-Token: %s"\n' "$JIRA_WEBHOOK_SECRET"
    } | curl -sS --config - --connect-timeout "$TIMEOUT" --max-time "$TIMEOUT" -o /dev/null -w '%{http_code}' \
        -H 'Content-Type: application/json' --data-binary "@$body.jira" 2>&1) || { echo "Jira webhook failed: $jira_status" >&2; return 1; }
    case "$jira_status" in
        2??) return 0 ;;
    esac
    echo "Jira webhook refused the event (HTTP $jira_status)." >&2
    return 1
}

# Fetches one page into $body. Sets $status (HTTP status, 0 when nothing answered) and $reason.
fetch() {
    attempt=1
    status=0
    reason=
    while [ "$attempt" -le "$RETRIES" ]; do
        # The token goes in a header file so it never shows in the process list.
        status=$(printf 'header = "Authorization: Bearer %s"\n' "$TOKEN" |
            curl -sS --config - --connect-timeout "$TIMEOUT" --max-time "$TIMEOUT" \
                -D "$headers" -o "$body" -w '%{http_code}' \
                "${BASE_URL%/}/events/v1/feed?after=$after&limit=100" 2>"$body.err")
        curl_exit=$?
        reason=$(cat "$body.err" 2>/dev/null)
        rm -f "$body.err"

        if [ "$curl_exit" -eq 0 ] && [ "$status" = 200 ]; then
            return 0
        fi
        [ "$curl_exit" -eq 0 ] || status=0
        [ -n "$reason" ] || reason="HTTP $status"
        # A rejected key will not get better by retrying.
        if [ "$status" = 401 ] || [ "$status" = 403 ]; then
            return 1
        fi
        if [ "$attempt" -lt "$RETRIES" ]; then
            wait=$((2 ** attempt))
            if [ "$status" = 429 ]; then
                retry_after=$(sed -n 's/^[Rr]etry-[Aa]fter:[[:space:]]*\([0-9]*\).*/\1/p' "$headers" | head -n 1)
                [ -n "$retry_after" ] && wait=$((retry_after > 30 ? 30 : retry_after))
            fi
            sleep "$wait"
        fi
        attempt=$((attempt + 1))
    done
    return 1
}

# Seconds since the epoch for an ISO 8601 time with an offset, read by jq so no GNU date is needed.
JQ_EPOCH='def epoch: (.[0:19] + "Z" | fromdateiso8601) - (if (.[19:] | test("^[+-][0-9]{2}:[0-9]{2}$")) then ((.[20:22] | tonumber) * 3600 + (.[23:25] | tonumber) * 60) * (if .[19:20] == "-" then -1 else 1 end) else 0 end);'

exit_code=0
page=0
while [ "$page" -lt 20 ]; do
    page=$((page + 1))

    if ! fetch; then
        if [ "$status" = 401 ] || [ "$status" = 403 ]; then
            if [ "$auth_alerted" -eq 0 ]; then
                send_alert 'uPHPtime key rejected' "The node refused the puller token (HTTP $status). It may be revoked or expired: create or rotate one with pullers:add / pullers:keys:rotate."
                auth_alerted=1
            fi
            save_state
            exit 2
        fi
        failures=$((failures + 1))
        if [ "$failures" -ge "$FAILURE_THRESHOLD" ] && [ "$unreachable_alerted" -eq 0 ]; then
            send_alert 'uPHPtime node unreachable' "$failures polls in a row failed: $reason"
            unreachable_alerted=1
        fi
        save_state
        exit 1
    fi

    if ! jq -e '.events and .next_after != null' "$body" >/dev/null 2>&1; then
        # A 200 that is not a feed (a captive portal, a proxy error page) counts as a failed poll.
        failures=$((failures + 1))
        if [ "$failures" -ge "$FAILURE_THRESHOLD" ] && [ "$unreachable_alerted" -eq 0 ]; then
            send_alert 'uPHPtime node unreachable' 'The reply was not a uPHPtime event feed.'
            unreachable_alerted=1
        fi
        save_state
        exit 1
    fi

    if [ "$unreachable_alerted" -eq 1 ]; then
        send_alert 'uPHPtime node reachable again' "Polling works again after $failures failed polls."
    fi
    failures=0
    unreachable_alerted=0
    auth_alerted=0

    # Judge staleness against the node's own clock so a skewed local clock cannot cause a false alarm.
    stale=$(jq -r "$JQ_EPOCH"'
        if .status.last_check_at == null then 1
        elif ((.node_time | epoch) - (.status.last_check_at | epoch)) > .status.stale_after_seconds then 1
        else 0 end' "$body")
    last_check=$(jq -r '.status.last_check_at // "never"' "$body")
    if [ "$stale" = 1 ] && [ "$stale_alerted" -eq 0 ]; then
        send_alert 'uPHPtime is not checking' "The node is up but its last check was at $last_check."
        stale_alerted=1
    elif [ "$stale" = 0 ] && [ "$stale_alerted" -eq 1 ]; then
        send_alert 'uPHPtime is checking again' "Last check at $last_check."
        stale_alerted=0
    fi
    [ "$stale" = 1 ] && exit_code=3

    jq -c '.events[]' "$body" >"$body.events"
    jira_failed=0
    while IFS= read -r event; do
        # The error text goes last because tab is whitespace to read, which would swallow an empty field before it.
        printf '%s' "$event" |
            jq -r '[.id, .kind, ((.duration_seconds // 0) / 60 | floor), .site_name, (.error // "")] | @tsv' >"$body.row"
        IFS="$(printf '\t')" read -r id kind minutes site error <"$body.row"
        # Jira goes first so a refused event is not announced twice when the next run retries it.
        if ! send_jira "$event"; then
            jira_failed=1
            break
        fi
        if [ "$kind" = down ]; then
            send_alert "$site is down" "$error"
        else
            send_alert "$site recovered" "Down for $minutes minutes"
        fi
        after=$id
    done <"$body.events"
    if [ "$jira_failed" -eq 1 ]; then
        save_state
        exit 4
    fi

    # Save the cursor only after every event above was handled, so a failure re-delivers instead of skipping.
    after=$(jq -r '.next_after' "$body")
    save_state

    [ "$(jq -r '.has_more' "$body")" = true ] || break
done

exit "$exit_code"
