# uPHPtime

## 0.0.0

* Versioned user agents for HTTP checks and peer requests.
* HTTP, HTTP keyword, TCP and ICMP monitoring with scheduled checks and uptime reports.
* Peer delegation with signed requests, failure confirmation, canary checks and peer reputation.
* Unknown state for stale or inconclusive checks. Error outcomes (including `delegated_check_failed`) leave the site state unchanged but count against uptime and are reported as `checks_error` / `error_percent`.
* Unresponsive or erroring peers are skipped for another peer, then this node checks itself; new `local_failure_counts_as_down` option.
* Configurable peer redirect handling, egress restrictions and delegated-check caching.
* Site groups, maintenance windows and optional HTTP challenge-token attestation.
* JSON, MySQL and PostgreSQL storage, with import and export.
* Report API, OpenAPI specification and Docker deployments, including a dashboard setup.
* `check:run` output reports `total_sites` and `skipped_due_to_overlap` (sites left unchecked when the exclusive lock was already held by another run).
* `storage:migrate-timezone --force` deduplicates history records and never writes more records than it read.
* Report API, `bin/uphptime report` and the dashboard support `period=range` (`start`/`end`, whole calendar days inclusive) for custom multi-day reports such as a week.
* `check_due_grace_seconds` (default 30) treats a site as due slightly ahead of its `next_due_at`, so ordinary cron/process-startup jitter never strands it a whole extra interval unchecked.
* `confirmed_uptime_percent` and `checks_confirmed_down` count only runs of two or more consecutive missed checks as downtime, alongside the raw `uptime_percent`.
* `check:recheck` CLI command (scheduled every minute) rechecks sites whose last check did not pass and restores recovered ones to up, sharing the `check:run` lock without blocking it.
* SQL databases record a schema version, `storage:upgrade` applies pending upgrades and installs any missing tables, columns and indexes, and every other command and the API refuse to run against a database that is not at the required version. `storage:install` also applies them; the Docker image runs `storage:upgrade` on start.
* `storage:check` CLI command reports the SQL schema version and any missing tables, columns or indexes without changing anything.
* `config:check` CLI command reports any `config/node.json` key missing its value, and `--fix` fills in just those keys with their defaults without touching anything already set.
* Report items expose `checks_expected` for every period (not just `day`), and the dashboard derives node uptime from executed vs expected checks and can show or hide sites in the `uphptime-nodes` group.
* `node_url` config key: when set, `check:run` keeps a managed `uphptime-nodes` site for this node and for every enabled peer with a base URL (ids `node-self` and `node-<peer id>`), so node health is tracked without manual `sites:add`; `report`/`group=uphptime-nodes` then shows their status.
* A verified signed request from a peer counts as that peer's check: its managed `uphptime-nodes` site is recorded as a pass (`source: inbound`) and not actively checked again until the next interval. Managed node sites are always checked after real sites, so a large peer pool cannot use up the run budget.
* Confirmed down and recovered events are recorded as the node's event feed: a down is reported once the failure is confirmed (never during maintenance, never for inconclusive results), and every reported down is followed by its recovery with the downtime duration. `events:list` prints the feed and expired events are pruned with `retention_days`.
* `pullers:add`, `pullers:list`, `pullers:set`, `pullers:remove`, `pullers:keys:rotate` and `pullers:keys:retire` manage pullers: poller scripts or runbooks with their own server-generated access keys, shown once and stored only as hashes, optional `--groups`, `--events`, `--rate-limit` and `--expires` limits, and key rotation with an overlap period.
* `GET /events/v1/feed` serves the event feed to a puller by bearer key, paged with an `after` cursor. Responses carry `status.last_check_at` so a poller can tell an unreachable node, or one that is up but no longer checking, from a quiet one; `pullers:list` shows when each puller last polled.
* The SQL schema version is now 2 (new `events`, `pullers` and `puller_keys` tables); run `storage:upgrade`. `storage:export` and `storage:import` carry pullers but not events.
* Push notification delivery foundation: `notify:run` queues each new event per configured channel (`notify_channels` in `node.json`, filtered by group and event kind like a puller) and sends what is due with retries after 1, 5, 15 and 60 minutes before a delivery is marked dead; events of one site go out in order, so a recovery waits for the down before it. `check:run` runs it after releasing its lock and a failure in it can never affect checks. `notify:list` shows channels and deliveries, `notify:test NAME` sends a test message, and deliveries are pruned with `retention_days`. No channel types ship yet.
* Local command notification channel (`"type": "command"`): runs a fixed executable with the event as JSON on stdin and `UPHPTIME_*` environment variables, with no shell, a clean environment, optional secrets from the secrets file via `secret_env`, and a timeout that kills the command. Exit code 0 means delivered.
* Webhook notification channel (`"type": "webhook"`): POSTs the event JSON with `X-Uphptime-Event-Id` and `X-Uphptime-Timestamp` headers and, with a `signing_secret`, an HMAC-SHA256 `X-Uphptime-Signature` over the timestamp and raw body. The URL can live in the secrets file (`url_secret`). It uses the same egress rules as a check (private ranges refused unless in `egress_allowed_ranges`, address pinned, no redirects, TLS verified), retries 408, 429, 5xx and transport failures (honouring `Retry-After`), and treats other statuses as final.
* Webhook `format` setting: `slack` posts a Slack incoming-webhook message and `teams` posts an Adaptive Card message for a Teams Workflows webhook, so no Power Automate or Logic Apps flow is needed to reach either. The retired Office 365 connector format is not produced.
* The SQL schema version is now 3 (new `deliveries` and `delivery_cursors` tables); run `storage:upgrade`. `storage:export` and `storage:import` do not carry deliveries.
* `report:key:rotate` sets the report API key and prints it once; the node stores only its hash in a new secrets file (`secrets.json` beside `node.json`, or `secrets_file` / `UPHPTIME_SECRETS_PATH`), which is refused if other users can read it. The old key keeps working for `--overlap-hours` (default 24), and a plaintext `report_api_key` in `node.json` still works until the first rotation. Secrets missing from the file fall back to `UPHPTIME_SECRET_<NAME>` environment variables.
