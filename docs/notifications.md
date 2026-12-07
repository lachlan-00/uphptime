# Notifications

uPHPtime tells you about outages in two ways that use the same events:

|                  | Pull (available now)                | Push (planned)                                        |
|------------------|-------------------------------------|-------------------------------------------------------|
| How              | Your script polls `/events/v1/feed` | The node sends to a webhook, a command or email       |
| Speed            | As fast as you poll                 | Immediate                                             |
| Node itself down | **Detected**: the poll fails        | Not detected: a dead node sends nothing               |
| Best for         | Runbooks, cron, anything you script | Phones and chat                                       |

Use both: push for speed, and one poller on a different host or network as the safety net for the node being down or no longer checking.

## Events

- A `down` event is recorded when a failure is confirmed by the peers, once per outage.
- A `recovered` event follows when the site comes back, and carries how long it was down. A recovery is only ever recorded for a `down` that was recorded, so every `down` gets a `recovered`.
- Nothing is recorded during maintenance or for inconclusive checks. A site still down when maintenance ends is reported by its next check.
- There is no escalation or repeat reminder.

An event looks like this:

```json
{
  "id": 42,
  "kind": "down",
  "site_id": "shop",
  "site_name": "Shop",
  "groups": ["prod"],
  "occurred_at": "2026-12-04T09:15:02+00:00",
  "down_since": "2026-12-04T09:13:01+00:00",
  "duration_seconds": null,
  "error": "Connection timed out",
  "source": "local"
}
```

`duration_seconds` is set on `recovered` events. `id` only ever increases on one node, so it is the cursor and the key for removing duplicates.

## Pull: the event feed

### 1. Create access

Each script gets its own key (a "puller"), created on the node:

```sh
php bin/uphptime pullers:add --id=runbook --label="Azure runbook" --groups=prod --events=down,recovered
```

The command prints a token like `uph_<key id>.<secret>`. **It is shown once**, and only a hash is stored, so copy it into your secret store now. Options:

| Option         | Meaning                                                     |
|----------------|-------------------------------------------------------------|
| `--id`         | Short name for the puller (required)                        |
| `--label`      | Human description (required)                                |
| `--groups`     | Only events for these groups (comma separated; default all) |
| `--events`     | `down`, `recovered` or both (default both)                  |
| `--rate-limit` | Requests per minute (default 60)                            |
| `--expires`    | When the key stops working                                  |

The feed needs `pinger_enabled`, like the rest of the HTTP API.

### 2. Manage keys

```sh
php bin/uphptime pullers:list                 # puller settings, last poll time and cursor
php bin/uphptime pullers:set --id=runbook ... # change filters, rate limit or enabled state
php bin/uphptime pullers:keys:rotate --id=runbook   # new key; the old one works for 24 hours (--overlap-hours)
php bin/uphptime pullers:keys:retire --id=runbook --key-id=<key id>   # revoke one key now
php bin/uphptime pullers:remove --id=runbook
php bin/uphptime events:list --after=0        # read the feed locally
```

Rotate by running `pullers:keys:rotate`, putting the new token in your script, and letting the old key expire.

### 3. Poll

```sh
curl -H "Authorization: Bearer $UPHPTIME_PULLER_TOKEN" "https://node.example.com/events/v1/feed?after=0&limit=100"
```

| Field                                                         | Meaning                                                                                                        |
|---------------------------------------------------------------|----------------------------------------------------------------------------------------------------------------|
| `events`                                                      | Events after `after`, oldest first, limited to what this puller may read                                       |
| `next_after`                                                  | Send this as `after` on the next request                                                                       |
| `has_more`                                                    | More events are waiting: poll again straight away                                                              |
| `cursor_reset`                                                | Your `after` was ahead of the node (restored or migrated storage), so the feed restarted from the oldest event |
| `latest_id`                                                   | Newest event id on the node                                                                                    |
| `node_time`                                                   | The node's clock                                                                                               |
| `status.last_check_at`                                        | When the node last checked any site                                                                            |
| `status.check_interval_seconds`, `status.stale_after_seconds` | How often it should check, and when it counts as stalled                                                       |

Save `next_after` only after you have handled the events, so a crash re-delivers them instead of skipping them. Delivery is at least once: remove duplicates by `id`.

Errors: `401` for any key problem (the same answer for unknown, wrong, disabled or expired keys), `422` for a bad `after` or `limit`, `429` with `Retry-After` when over the rate limit.

### 4. Ready-made pollers

- [`examples/poll-events.ps1`](examples/poll-events.ps1): PowerShell, for a scheduled task or an automation runbook.
- [`examples/poll-events.sh`](examples/poll-events.sh): POSIX shell with `curl` and `jq`, for cron or a systemd timer.

Set `UPHPTIME_URL` and `UPHPTIME_PULLER_TOKEN`, run them every minute or so, and replace `Send-Alert` / `send_alert` with your own action. Each header repeats the access steps above.

They time out and retry requests, and alert once, then once again on recovery, for each of:

| Situation        | Meaning                                                                  | Exit code |
|------------------|--------------------------------------------------------------------------|-----------|
| Node unreachable | Two polls in a row failed or timed out                                   | 1         |
| Key rejected     | Revoked, expired or wrong; not retried                                   | 2         |
| Not checking     | The node answers but `last_check_at` is older than `stale_after_seconds` | 3         |

With [Jira ticketing](#5-create-jira-tickets) switched on, a run also exits `4` when Jira refuses an event.

Healthy runs exit `0`. To watch a second node, run the script again with that node's URL, token and a different state file (`-StateFile` / `STATE_FILE`); event ids are per node.

Run the poller somewhere other than the node, otherwise an outage takes the alert down with it.

### 5. Create Jira tickets

Both pollers can post each `down` and `recovered` event to a Jira Cloud Automation rule that opens and closes tickets. Nothing changes on the node. The [webhook channel](#webhook) can post to the same rule without a poller; see Without a poller below.

**In Jira** (project settings, Automation, Create rule):

1. Trigger: **Incoming webhook**. Copy the webhook URL and, if you enable one, the secret.
2. Add a **Lookup issues** action with the JQL `project = OPS AND labels = "uphptime-{{webhookData.site_id}}" AND statusCategory != Done`. This finds the open ticket for the site, if any.
3. Add an **If** block on `{{webhookData.kind}}` equals `down`, and inside it a condition that the lookup found no issues, then **Create issue**:
   - Summary: `{{webhookData.site_name}} is down`
   - Description: the `error` and `down_since` fields, and `node` when a poller sent the event
   - Labels: `uphptime` and `uphptime-{{webhookData.site_id}}`
4. Add an **Else** block for `recovered` that comments on `{{lookupIssues}}` ("Recovered after `{{webhookData.duration_seconds}}` seconds") and transitions it to Done.

Only one ticket is ever open per site, so a repeated event cannot create a second one, and a `recovered` for a site with no open ticket does nothing. Events are redelivered when Jira refuses one or the poller stops before saving its cursor.

**In the poller**, set the webhook URL and secret next to the token:

```sh
export JIRA_WEBHOOK_URL='https://automation.atlassian.com/pro/hooks/<id>'
export JIRA_WEBHOOK_SECRET='<secret>'
```

```powershell
$env:JIRA_WEBHOOK_URL = 'https://automation.atlassian.com/pro/hooks/<id>'
$env:JIRA_WEBHOOK_SECRET = '<secret>'
```

The body is the event JSON plus `node`, the node's address, so one rule can serve several nodes (event ids are per node). The secret is sent as `X-Automation-Webhook-Token`. If Jira answers anything but `2xx`, the poller stops before that event, keeps its cursor, and exits `4`; the next run sends it again.

Give the ticketing poller its own puller (`--groups` and `--events` limit which events can open tickets). Only site events go to Jira; "node unreachable", "not checking" and "key rejected" still go through `send_alert`.

#### Without a poller

A webhook channel sends the event JSON, which is what the rule above reads, so the node can open tickets itself. Keep the rule's URL in the secrets file and name it in the channel:

```json
{
  "notify_channels": {
    "jira": { "type": "webhook", "url_secret": "jira_hook_url", "events": ["down", "recovered"] }
  }
}
```

The channel cannot add an `X-Automation-Webhook-Token` header, so do not enable a secret on the rule: the URL is the credential, which is why it belongs in the secrets file. Jira does not check `signing_secret`, and the body has no `node` field. Try it with `php bin/uphptime notify:test jira`.

A node that is down sends nothing, so keep a poller somewhere else as well, with or without Jira on it.

### Troubleshooting

- **401 on every poll:** check the whole token was copied, the puller is enabled (`pullers:list`), and the key has not expired or been retired.
- **429:** lower the polling rate or raise `--rate-limit`.
- **Empty `events` but you expect some:** check the puller's `--groups` and `--events` filters.
- **`cursor_reset: true`:** expected after a restore; handle the events again, deduplicating on your side.
- **"Not checking" alert:** the node is up but `check:run` is not running; check its timer or cron.

## Push channels

Each channel reads the same events as the feed, so push and pull never disagree. The delivery machinery below is built, and channel types arrive one at a time: the local command and webhook channels are available now, with Microsoft Graph email and SMTP to follow.

### Delivery

- Sending is queued, not inline, so a slow channel never delays a check. `notify:run` reads each channel's cursor into the event feed, queues one delivery per matching event, and sends what is due. `check:run` runs it at the end, after releasing its own lock, and a failure in it can never change `check:run`'s result or exit code; also schedule `notify:run` every minute so recoveries found by `check:recheck` go out promptly.
- A channel seen for the first time starts at the newest event, so enabling one never replays history. A channel that is switched off skips ahead the same way.
- A failed send is retried after 1, 5, 15 and 60 minutes. After the fifth failed attempt, or at once when the receiver rejects the message for good, the delivery is marked `dead` with its reason. A channel that is removed from config abandons its waiting deliveries.
- Delivery is at least once. Receivers must remove duplicates using the event `id`.
- Events of one site go out in order: a `recovered` is only sent after the `down` before it was sent or went `dead`. Other sites are not held up.
- **Flap window** (`notify_flap_window_seconds`, default `0`, meaning off; at most 3600): with a window of, say, `120`, a `down` waits until 120 seconds after it occurred before it is first sent. If the site recovers inside that window, neither the `down` nor its `recovered` is sent, so a site that blips for a minute does not page anyone. Both deliveries are marked `suppressed` (see them with `notify:list --status=suppressed`, which also shows why). A site that is still down when the window ends is notified as normal, so every real outage is announced up to the window late. It applies to every channel, and it only delays the notifications: the event feed, the pull API and `events:list` still show every down and recovery at once. A `down` that has already been tried is never held again, and a send that is retrying follows the normal backoff. `notify:run` runs every minute from cron, so a held `down` goes out up to a minute after its window ends.
- `notify:run` has its own lock and a time budget (`notify_run_budget_seconds`, default 20, or `--budget=`); each send gets at most `notify_request_timeout_seconds` (default 10) and never more than what is left of the budget. What does not fit waits for the next run.
- `notify:test NAME` sends a clearly marked test notification straight to a channel without queueing it. `notify:list` shows the channels (never their settings), any broken entries, and the newest deliveries that are not yet sent (`--status=sent,pending,failed,dead,suppressed`, `--limit=`).
- Deliveries are pruned with events after `retention_days`.
- Secrets are never stored in exports, logs or events: a channel names a secret from the secrets file (or the `UPHPTIME_SECRET_<NAME>` environment variable) instead of holding the value. See Adding a secret below.

### Adding a secret

Webhook URLs, signing keys and email passwords are kept in the secrets file, not in `node.json`. There is no command to add one: you edit the file yourself. Channel settings such as `url_secret`, `signing_secret`, `client_secret`, `password_secret` and `secret_env` hold only the **name** of a secret, and the node looks the value up each time it sends.

1. Create or open the secrets file. It sits beside `node.json` and is called `secrets.json` unless you set `UPHPTIME_SECRETS_PATH` or `secrets_file` in `node.json`: `config/secrets.json` in a normal install, and `docker/data/primary/config/secrets.json` in the default Docker setup (see In Docker below). The README's [Secrets file](../README.md#secrets-file) section has the full rules. It is a JSON object of names and string values:

   ```json
   {
     "teams_ops_url": "https://...",
     "smtp_password": "the password"
   }
   ```

2. Make it private. The node refuses a file that other users can read or that the group can write, and tells you the `chmod` to run:

   ```sh
   chmod 600 config/secrets.json
   ```

3. Refer to it by name in the channel, for example `"url_secret": "teams_ops_url"` or `"password_secret": "smtp_password"`.
4. Check it with `php bin/uphptime notify:test CHANNEL`. A secret that is missing shows up as `Secret "name" is not set.`

Secret names are lowercase letters, digits and underscores, starting with a letter. Changes take effect on the next send, with no restart.

#### In Docker

In the default Docker setup you do not put anything inside the container. The `docker-compose.yml` mounts the host folder `docker/data/primary/config` as `/var/www/html/config`, so the secrets file is just a file in that folder, next to the `node.json` the container created:

```sh
nano docker/data/primary/config/secrets.json
chmod 600 docker/data/primary/config/secrets.json
```

There is nothing to add to `docker-compose.yml` or `docker/.env`, and no restart is needed once the file is readable. Every file in that folder is already ignored by git.

- **Who owns the file matters:** `chmod 600` means only the file's owner can read it, and inside the container the node runs as `www-data`. Unless you tell Docker otherwise, `www-data` is user id 33, which is why everything under `docker/data` shows as `www-data` on the host and you cannot edit it without `sudo`. A `secrets.json` you create yourself (say as user 1000) with mode `600` is therefore unreadable by the node, and every start of the container re-owns the whole folder to `www-data` anyway. Pick one of these:
  - **Recommended: make `www-data` use your user id.** Put your ids in `docker/.env` (`id -u` and `id -g` print them; 1000 is common):

    ```sh
    PUID=1000
    PGID=1000
    ```

    then run `docker compose up -d`. On start the container re-owns everything under `docker/data`, including the files it already made, to that id. From then on you can edit them directly, and your own `chmod 600` is exactly what the node needs.

    This is a one-time change. Check it took effect with `ls -ln docker/data/primary/config`: the files should now show your id (1000 here) instead of 33. It also applies to the other files in `docker/data`, so edits you make to `node.json` there no longer need `sudo` either.
  - **Or keep the default and use `sudo`.** Create and edit the file as root, then hand it to the container's user:

    ```sh
    sudo nano docker/data/primary/config/secrets.json
    sudo chown 33:33 docker/data/primary/config/secrets.json   # the uid/gid of www-data in the image
    sudo chmod 600 docker/data/primary/config/secrets.json
    ```

    You will need `sudo` each time you change it.
  - If the node cannot read the file it says so in the error (for example from `notify:test`), and a mode that is too open is refused with the `chmod` to run.
- **Use the file, not environment variables:** the scheduled jobs in the image run from cron, which does not pass the container's environment on to them, so `UPHPTIME_SECRET_<NAME>` set in the compose file would reach commands you run with `docker exec` but, as far as I can tell, not the scheduled `notify:run`. This has not been tested, so rely on the file.
- **Backups:** secrets are never included in `storage:export`, so the container's backups do not contain `secrets.json`. Keep your own copy of it somewhere private, since the webhook URLs and passwords in it cannot be recovered from the node.
- **Other layouts** (with-dashboard, peer group): the same rule applies. Put `secrets.json` in whichever host folder is mounted as `/var/www/html/config` for that node.

If you would rather not keep a file outside Docker, set an environment variable instead: the secret `teams_ops_url` is read from `UPHPTIME_SECRET_TEAMS_OPS_URL`. If a name is in both, the file wins. This suits Docker or systemd secrets, or a deploy step that writes the file from a vault. `config/secrets.json` is already in `.gitignore`, so it is not committed by accident.

### Configuring channels

#### Turning notifications on

Notifications are on as soon as `notify_channels` in `node.json` holds a channel; there is no separate switch. In Docker the file is `docker/data/primary/config/node.json`.

1. Put the channel's secrets in the secrets file first (see Adding a secret above).
2. Find the `"notify_channels": {}` line already in `node.json` (the file the container creates from `config/node.json.dist` has it) and **replace it**; do not add a second one. A channel is an entry inside curly braces, keyed by its name. This example posts to Teams:

   ```json
   "notify_channels": {
       "ops_teams": {
           "type": "webhook",
           "format": "teams",
           "url_secret": "teams_ops_url",
           "events": ["down", "recovered"]
       }
   },
   ```

   `notify_channels` and each channel are **objects, so curly braces `{ }`**. Square brackets `[ ]` make a list and will not work; only `"events"` and `"groups"` inside a channel are lists. The trailing comma after the closing `}` is needed unless `notify_channels` is the last entry in the file.
3. Check the file with `php bin/uphptime config:check` (`sh docker/exec.sh config:check` in Docker). It works even when the file is broken: a mistake in the JSON itself (a wrong bracket, a missing or extra comma, a trailing comma) is reported with its line and column, for example `line 4, column 16: expected ',' or ']' but found ':' (a list [ ] cannot hold "name": value pairs; use { } for an object)`, and it exits 1. Any other command fails the same way, with one line and a pointer to `config:check`, instead of a PHP error. For a file with no JSON mistakes, `config:check` lists any keys that are missing (and `--fix` adds them with their defaults).
4. Check that the node loaded the channel with `php bin/uphptime notify:list` (`sh docker/exec.sh notify:list` in Docker). The channel should be under `channels`. If it is missing, or `channel_errors` names it, fix that entry. A **misspelt key is silently ignored**, for example `notify_chanels`, and `config:check` does not report it (it checks the JSON and lists keys that are missing, not keys it does not know), so `notify:list` is the check to trust.
5. Run `php bin/uphptime notify:test ops_teams`. It should print `"status": "sent"`.

No restart is needed after editing `node.json`: each command and each scheduled run reads it afresh. A channel seen for the first time starts at the newest event, so you are only notified about downs and recoveries that happen after you add it. Optionally add `"notify_flap_window_seconds": 120` at the top level of the file to hold each down for two minutes and send nothing for a site that recovers inside that time.

#### Channel settings

Channels live under `notify_channels` in `node.json`, keyed by a short name (lowercase letters, digits, `_` and `-`):

```json
{
  "notify_channels": {
    "oncall": {
      "type": "webhook",
      "enabled": true,
      "groups": ["prod"],
      "events": ["down", "recovered"]
    }
  }
}
```

`enabled` (default true), `groups` and `events` work like a puller's filters; every other key belongs to the channel's type. A broken entry is reported by `notify:list` and `notify:run` and never stops the other channels or the checks.

### Channels

| Channel               | For                                      | Notes                                                                                                                       |
|-----------------------|------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------|
| Local command         | Anything on the node's host              | Available now, see below                                                                                                    |
| Webhook               | Slack, Teams, your own API               | Available now: signed JSON POST, or a Slack or Teams message, below                                                         |
| Microsoft Graph email | Exchange Online                          | Available now: OAuth2 app credentials with `sendMail`, limited by an application access policy to one mailbox. No SMTP AUTH |
| SMTP                  | Relays and your own mail server          | Available now: `auth: none\|login\|plain`, `tls: none\|starttls\|tls`. Not suitable for Exchange Online, which is retiring basic SMTP AUTH |

HTTP channels use the node's outbound HTTP client with timeouts, and refuse private-range targets unless explicitly allowed.

### Local command

Runs a fixed executable on the node's host each time an event is delivered:

```json
{
  "notify_channels": {
    "oncall": {
      "type": "command",
      "command": ["/usr/local/bin/uphptime-alert", "--priority", "high"],
      "timeout_seconds": 5,
      "secret_env": { "ALERT_TOKEN": "alert_token" },
      "groups": ["prod"]
    }
  }
}
```

- `command` is a list: the executable's **absolute path**, then its arguments. There is no shell, so nothing is expanded or split, and no event data is ever put in the arguments. The command runs in the executable's directory.
- The event arrives as JSON on **stdin** (the same object the feed serves) and as environment variables: `UPHPTIME_CHANNEL`, `UPHPTIME_EVENT_ID`, `UPHPTIME_KIND`, `UPHPTIME_SITE_ID`, `UPHPTIME_SITE_NAME`, `UPHPTIME_GROUPS` (comma separated), `UPHPTIME_OCCURRED_AT`, `UPHPTIME_DOWN_SINCE`, `UPHPTIME_DURATION_SECONDS`, `UPHPTIME_ERROR` and `UPHPTIME_SOURCE`. A variable with nothing to say (no groups, no error, and so on) is left unset. Site names and errors are data from outside: quote them in your script.
- The command gets a clean environment: only `PATH` (and `SystemRoot`, `TEMP`, `TMP`, `LANG`, `TZ` where set) are passed on from the node, never its other variables. `secret_env` maps an environment variable name to a secret in the secrets file (or `UPHPTIME_SECRET_<NAME>`), read each time the command runs, so rotating a secret needs no restart. Names beginning `UPHPTIME_` are reserved.
- Exit `0` means delivered. Any other exit is retried like any failed delivery, and the last part of the command's stderr (200 characters) is stored on the delivery and shown by `notify:list`, so do not print secrets to stderr. Stdout is discarded.
- A command still running after `timeout_seconds` is killed (`SIGKILL`), and counts as failed. `timeout_seconds` (1 to 300) can only shorten `notify_request_timeout_seconds` (default 10); raise that setting if a command legitimately needs longer. A command that starts background processes should not leave them holding its output, since only the command itself is killed.
- Unknown settings are rejected, so a typo is reported by `notify:list` and `notify:test` instead of being ignored. The channel needs PHP's `proc_open`, which some hosts disable.

Try it with `php bin/uphptime notify:test oncall`.

### Webhook

POSTs the event to a URL, as JSON by default or as a Slack or Teams message:

```json
{
  "notify_channels": {
    "flow": {
      "type": "webhook",
      "url_secret": "flow_url",
      "signing_secret": "flow_signing",
      "events": ["down", "recovered"]
    }
  }
}
```

- Set exactly one of `url` (the URL itself) or `url_secret` (the name of a secret holding it). Use `url_secret` for receivers such as Power Automate and Logic Apps, whose URL carries a token and is itself a credential. The URL must be `https`, and may not contain a user name or password; `allow_http: true` permits plain `http` for a receiver on a trusted network.
- `signing_secret` names the secret that signs each request. It is optional, but set it unless the receiver is protected by its URL token alone. Secrets come from the secrets file (or `UPHPTIME_SECRET_<NAME>`) and are read each time a request is sent.
- `timeout_seconds` (1 to 300) can only shorten `notify_request_timeout_seconds`.
- `format` chooses the body: `json` (the default, the event JSON), `slack` or `teams`. See Slack and Teams below.
- The node applies the same egress rules as a check: the host is resolved once and the connection is pinned to that address, loopback and private ranges are refused unless `egress_allowed_ranges` allows them, redirects are never followed, and TLS is verified. A receiver on a private network therefore needs its range in `egress_allowed_ranges`. Errors and logs never repeat the URL.

Headers sent with every request:

- `X-Uphptime-Event-Id`: the event `id`, for removing duplicates.
- `X-Uphptime-Timestamp`: when it was sent, in Unix seconds.
- `X-Uphptime-Signature` (when signed): `sha256=` plus the hex HMAC-SHA256, keyed with the signing secret, of the timestamp, a `.`, and the raw body. The timestamp is part of what is signed, so a captured request cannot be replayed with a fresh timestamp.

To verify: recompute the HMAC over `<X-Uphptime-Timestamp>.<raw body bytes>`, compare it to the header in constant time, and reject a timestamp more than five minutes old. Use the raw bytes before any JSON parsing. In PHP:

```php
$timestamp = $_SERVER['HTTP_X_UPHPTIME_TIMESTAMP'] ?? '';
$body      = file_get_contents('php://input');
$expected  = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $signingSecret);

$valid = hash_equals($expected, $_SERVER['HTTP_X_UPHPTIME_SIGNATURE'] ?? '')
    && abs(time() - (int) $timestamp) <= 300;
```

Reply `2xx` to accept. `408`, `429`, any `5xx` and any transport failure (timeout, refused, bad TLS) are retried, and a `Retry-After` is honoured up to an hour; any other status, including a redirect, is final and the delivery goes `dead`. Delivery is at least once, so remove duplicates by `X-Uphptime-Event-Id`.

Try it with `php bin/uphptime notify:test flow`.

#### Slack and Teams

With `format` set to `slack` or `teams` the body is a short chat message instead of the event JSON: the site, its groups, the reason or outage length, and when it was reported. Reasons are flattened to one line, cut to 300 characters and escaped, so a check's error text cannot add mentions or links. The webhook URL is a credential, so keep it in the secrets file with `url_secret`.

```json
{
  "notify_channels": {
    "ops_slack": { "type": "webhook", "format": "slack", "url_secret": "slack_ops_url" },
    "ops_teams": { "type": "webhook", "format": "teams", "url_secret": "teams_ops_url" }
  }
}
```

- **Slack:** create an app with Incoming Webhooks enabled, add a webhook for the channel, and store its URL as the secret. Slack answers `200` with the text `ok`.
- **Teams:** see Teams setup below. The older Office 365 connector webhooks have been retired by Microsoft and are not supported; this uses a Workflows webhook.
- The `X-Uphptime-*` headers are still sent, and `signing_secret` still signs, but neither Slack nor Teams verifies them, so the URL secret is what protects the channel.

##### Teams setup

The URL a Teams channel needs comes from a **Workflows** flow that you create in Teams. The node does not create it for you. The menu names below are from Microsoft's current Teams and Power Automate and may be worded a little differently in your tenant.

1. In Teams, open the channel that should receive the alerts, click the `…` menu beside its name and choose **Workflows**. (The Workflows app in the left sidebar works too.)
2. Choose the template **Post to a channel when a webhook request is received**.
3. Name the flow, confirm the Teams connection, and pick the team and channel to post to.
4. On the last screen Teams shows the flow's **webhook URL**. Copy it now. This is the URL the node needs.
5. Put it in the secrets file (Adding a secret above; `docker/data/primary/config/secrets.json` in Docker) under a name of your choosing, for example `teams_ops_url` (keep that file private, mode `0600`):

   ```json
   { "teams_ops_url": "https://...powerplatform.com/.../invoke?...&sig=..." }
   ```

6. Add a channel that points at that secret name (the secret holds the URL, so the config never does):

   ```json
   "ops_teams": { "type": "webhook", "format": "teams", "url_secret": "teams_ops_url" }
   ```

7. Run `php bin/uphptime notify:test ops_teams`. It should print `"status": "sent"` and a message headed "uPHPtime test notification" should appear in the channel.

If you missed the URL at step 4, open the flow in Power Automate (make.powerautomate.com, signed in as the account that created it), choose **My flows**, open the flow, and copy the **HTTP POST URL** from its first step, **When a Teams webhook request is received**.

Things to know:

- The URL is a credential: anyone who has it can post to that channel. Keep it in the secrets file (or `UPHPTIME_SECRET_TEAMS_OPS_URL`), never in `node.json`, chat or tickets, and replace it if it leaks (regenerate it in the flow, then update the secret).
- The flow belongs to the account that created it. If that account is removed or loses its licence, the flow can stop working, so consider creating it under a shared or service account.
- Some organisations restrict the Workflows app or webhook flows. If you cannot find the app or the template, ask your Teams or Power Platform administrator.
- `sent` means the flow accepted the request. If messages stop appearing, check the flow's run history in Power Automate: a flow that was turned off or deleted makes `notify:list` show deliveries going `dead` with the HTTP status.

### Microsoft Graph email

Sends a plain-text email from one mailbox through Microsoft Graph. There is no SMTP and no mailbox password: the node signs in as an app registration (OAuth2 client credentials) and calls `sendMail`.

```json
{
  "notify_channels": {
    "ops_mail": {
      "type": "graph_mail",
      "tenant_id": "11111111-2222-3333-4444-555555555555",
      "client_id": "66666666-7777-8888-9999-000000000000",
      "client_secret": "graph_client_secret",
      "from": "alerts@example.com",
      "to": ["ops@example.com", "oncall@example.com"],
      "events": ["down", "recovered"]
    }
  }
}
```

- `tenant_id` is the directory ID (or its domain name), `client_id` the application (client) ID. `client_secret` is not the secret itself but the **name** of a secret in the secrets file (or `UPHPTIME_SECRET_GRAPH_CLIENT_SECRET`), read each time a token is needed.
- `from` is the sending mailbox and `to` one address or up to 20. `save_to_sent_items` (default `false`) keeps a copy in the sender's Sent Items. `timeout_seconds` (1 to 300) can only shorten `notify_request_timeout_seconds`.
- Set up in Entra: register an application, add the **Mail.Send** application permission and grant admin consent, and create a client secret. Mail.Send as an application permission can send as any mailbox, so **limit it to the one sending mailbox with an application access policy** (Exchange Online `New-ApplicationAccessPolicy`, or the newer RBAC for Applications) before using it. Check Microsoft's current documentation for the exact commands, as they have been changing.
- The access token is kept in memory for its lifetime only; nothing is written to disk. Calls go to `login.microsoftonline.com` and `graph.microsoft.com` under the same egress rules as a check. Sovereign clouds (US Government, China) are not supported yet.
- Failures are retried with the usual backoff, including `401` and `403` (a wrong or expired client secret, a missing permission or a blocking access policy are things an operator can fix), and `Retry-After` is honoured. A `400` or other client error is final. Delivery errors name only Microsoft's short error code, such as `invalid_client` or `ErrorAccessDenied`, never a token, secret or response text.
- Client secrets expire (at most 24 months): put the expiry date in your calendar, and replace the secret in the secrets file before then.

Try it with `php bin/uphptime notify:test ops_mail`.

### SMTP

Sends a plain-text email through an SMTP server, such as a relay on your network, your own mail server, or a provider that still offers SMTP with a password. It is not suitable for Exchange Online, which is retiring basic SMTP AUTH: use `graph_mail` there.

```json
{
  "notify_channels": {
    "ops_smtp": {
      "type": "smtp",
      "host": "smtp.example.com",
      "tls": "starttls",
      "auth": "plain",
      "username": "alerts@example.com",
      "password_secret": "smtp_password",
      "from": "alerts@example.com",
      "to": ["ops@example.com"],
      "events": ["down", "recovered"]
    }
  }
}
```

- `host`, `from` and `to` (one address or up to 20) are required.
- `tls`: `starttls` (the default, port 587), `tls` (TLS from the first byte, port 465) or `none` (port 25). `port` overrides the default.
- `auth`: `none` (the default), `login` or `plain`. With `login` or `plain`, set `username` and `password_secret`, the **name** of a secret in the secrets file (or `UPHPTIME_SECRET_<NAME>`). Authentication is refused with `tls: none` so a password is never sent in clear.
- `starttls` is never downgraded: if the server does not offer it, the delivery fails before anything is sent. Certificates are always verified against `host`, with TLS 1.2 or newer, and there is no option to turn that off. A server with a self-signed or private-CA certificate will not work.
- `ehlo_name` (defaults to this machine's host name) and `timeout_seconds` (1 to 300, can only shorten `notify_request_timeout_seconds`) are optional. The timeout covers the whole conversation.
- The relay is reached under the same egress rules as a check: the host is resolved once and the connection goes to that address, and loopback and private ranges are refused unless `egress_allowed_ranges` allows them. A relay on your own network therefore needs its range there.
- The message is UTF-8 plain text, base64-encoded, so a site name or check error cannot add a header or end the message early.
- A `4xx` answer and any connection failure are retried; a `5xx` answer (for example a rejected recipient) is final. A refused sign-in is retried, since an operator can fix the password. Errors give the server's reply code and a short, cleaned excerpt, never the password.

Try it with `php bin/uphptime notify:test ops_smtp`.
