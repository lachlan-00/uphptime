# Push notifications plan (phase 4)

Status: planned, not started. Phases 1 to 3 are built: the event model and outbox, pullers with hashed keys, and the `/events/v1/feed` pull endpoint. This phase adds push channels that read the same events.

## Principles

- The node owns notifications. There is no separate notifier app, and channels are plain code inside the node.
- A confirmed `down` is always followed by a `recovered`. There is no escalation, paging schedule or repeat reminder.
- Every channel consumes the same `NotificationEvent` rows the feed serves, so pull and push can never disagree.
- Secrets (tokens, passwords, signing keys) live in config or a secrets file, never in storage exports, logs or event rows.
- Exchange Online is retiring basic SMTP AUTH, so email prefers Microsoft Graph or a webhook, with SMTP as the generic fallback.

## Delivery model

- A `deliveries` table (JSON file for the JSON backend) holds one row per event and channel: `event_id`, `channel`, `status` (`pending`, `sent`, `failed`, `dead`), `attempts`, `next_attempt_at`, `last_error`.
- When `EventRecorder` records an event, the dispatcher enqueues one `pending` delivery per enabled channel whose filters match. Nothing is sent inline, so a slow channel never delays a check.
- `notify:run` (new CLI command, run from the same cron or timer as `check:run`) sends due deliveries. It retries with backoff (1, 5, 15, 60 minutes), then marks the delivery `dead` and keeps the reason. The `recovered` is only sent after its `down` was delivered, or after that `down` went `dead`.
- Delivery rows are pruned with events by `RetentionPruner`.
- `notify:test <channel>` sends a harmless test message; `notify:list` shows pending, failed and dead deliveries.

## Flap window

- Optional `notify.flap_window_seconds` (default 0, off). A `down` is held that long before sending; if its `recovered` arrives inside the window, neither is sent and both are marked `suppressed`.
- The feed is unaffected: pullers still see every event.

## Channels

Each is configured under `notify.channels.<name>` with `type`, `enabled`, optional `groups` and `events` filters (same semantics as pullers), and type-specific settings.

1. **ntfy** (Android push, replaces FCM): POST to `<server>/<topic>` with `Title`, `Priority` and `Tags` headers, optional bearer token or basic auth. Works with self-hosted ntfy; the `uphptime-android` app subscribes to the topic. `down` is high priority, `recovered` default.
2. **Webhook**: JSON POST of `NotificationEvent::toArray()` with an `X-Uphptime-Signature` HMAC-SHA256 over the body using a per-channel secret, plus the event id for receiver-side dedupe. Covers Teams, Slack, Power Automate and Logic Apps.
3. **Local command**: runs a configured executable with the event as JSON on stdin and `UPHPTIME_*` environment variables. No shell is used, arguments are fixed in config, and a timeout kills it.
4. **Microsoft Graph email**: OAuth2 client credentials (tenant, client id, secret or certificate) calling `sendMail`, limited by an application access policy to one mailbox. Needs no SMTP AUTH.
5. **SMTP**: `auth: none | login | plain`, with `tls: none | starttls | tls`. For relays and self-hosted mail servers; documented as unsuitable for Exchange Online.

All HTTP channels use the node's existing outbound HTTP client, with its timeouts, and refuse private-range targets unless `notify.allow_private_targets` is set, in line with the SSRF rules already applied to checks.

## Build order

1. Deliveries storage (JSON, MySQL, PostgreSQL), schema version 3, the dispatcher hook in `EventRecorder`, and `notify:run`, `notify:list`, `notify:test` with a fake channel.
2. Webhook and ntfy channels, with signing, retries, and the OpenAPI/README docs.
3. Local command channel.
4. Graph email, then SMTP.
5. Flap window.

Each step ends with `composer qa` green, a changelog bullet for the user-visible behaviour, and a README section.

## Decisions to confirm before building

- Whether `notify:run` should be its own timer or run as the last step of `check:run`. Recommendation: its own command, also called by `check:run`, so a missing timer cannot silence alerts.
- Where channel secrets live. Recommendation: environment variables referenced from config (`"token": "env:NTFY_TOKEN"`).
- Whether the Android app should subscribe to ntfy directly or the node should expose a topic-discovery endpoint.
