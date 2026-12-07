<#
.SYNOPSIS
Polls a uPHPtime node's event feed and runs your own action for each down or recovered event.

.DESCRIPTION
Run it every minute or so from a scheduled task or an automation runbook, on a different host or network than the node.
It alerts (once per incident, not once per poll) when:
  - the node is unreachable or keeps timing out (after -FailureThreshold failed polls in a row);
  - the node answers but has stopped checking (status.last_check_at is older than status.stale_after_seconds);
  - the key was rejected (revoked, expired or wrong), which retrying cannot fix.
It also tells you when the node is reachable or checking again, and then handles each down/recovered event.

CREATING ACCESS
  1. On the node, create a puller (a named key for one script) and note the token it prints. It is shown once:
       php bin/uphptime pullers:add --id=runbook --label="Azure runbook" --groups=prod --events=down,recovered
     --groups and --events limit what this puller can read; --rate-limit and --expires bound its use.
  2. Give the script the node address and the token, for example as environment variables:
       $env:UPHPTIME_URL = 'https://node.example.com'
       $env:UPHPTIME_PULLER_TOKEN = 'uph_<key id>.<secret>'
     Keep the token in a secret store (an Azure Automation encrypted variable, a credential manager), not in the script.
  3. Rotate it later with pullers:keys:rotate (the old key keeps working for 24 hours by default), revoke one with
     pullers:keys:retire, and see when each puller last polled with pullers:list.
  The feed needs pinger_enabled on the node, like the rest of the HTTP API.

PRIMARY NODE FAILURE
  A failed or timed-out poll means the node cannot be reached from where this script runs. To also watch a second node,
  run the script again with that node's -BaseUrl, -Token and a different -StateFile; each node has its own event ids.

JIRA (optional)
  Set JIRA_WEBHOOK_URL to the URL of a Jira Automation "Incoming webhook" rule and each down/recovered event is
  POSTed to it as JSON (the event fields plus "node", the node address). If the rule has a secret, also set
  JIRA_WEBHOOK_SECRET; it is sent as X-Automation-Webhook-Token. If Jira does not accept an event the cursor stays
  before it and the next run retries, so the rule must tolerate a repeat (docs/notifications.md shows how).

EXIT CODES
  0 healthy, 1 node unreachable, 2 key rejected, 3 node is up but not checking, 4 Jira refused an event.

.PARAMETER BaseUrl
Node address, without a trailing path. Defaults to $env:UPHPTIME_URL.

.PARAMETER Token
Puller token. Defaults to $env:UPHPTIME_PULLER_TOKEN.

.PARAMETER StateFile
Where the cursor and alert state are kept between runs. Use a different file per node.

.PARAMETER TimeoutSec
Per-request timeout.

.PARAMETER Retries
Attempts per poll before it counts as failed.

.PARAMETER FailureThreshold
Consecutive failed polls before the node is reported unreachable.

.PARAMETER JiraWebhookUrl
Jira Automation incoming webhook URL. Leave empty to skip Jira. Defaults to $env:JIRA_WEBHOOK_URL.

.PARAMETER JiraWebhookSecret
The webhook rule's secret, if it has one. Defaults to $env:JIRA_WEBHOOK_SECRET.
#>
param(
    [string]$BaseUrl = $env:UPHPTIME_URL,
    [string]$Token = $env:UPHPTIME_PULLER_TOKEN,
    [string]$StateFile = (Join-Path $PSScriptRoot 'uphptime-state.json'),
    [int]$TimeoutSec = 15,
    [int]$Retries = 3,
    [int]$FailureThreshold = 2,
    [string]$JiraWebhookUrl = $env:JIRA_WEBHOOK_URL,
    [string]$JiraWebhookSecret = $env:JIRA_WEBHOOK_SECRET
)

$ErrorActionPreference = 'Stop'

if (-not $BaseUrl -or -not $Token) {
    Write-Error 'Set UPHPTIME_URL and UPHPTIME_PULLER_TOKEN (or pass -BaseUrl and -Token).'
    exit 64
}

# Replace this with your own action: send an email, post to Teams, open a ticket and so on.
function Send-Alert([string]$Title, [string]$Body) {
    Write-Output "ALERT: $Title - $Body"
}

# Posts one event to the Jira Automation webhook; returns $true without doing anything when it is unset.
function Send-Jira($evt) {
    if (-not $JiraWebhookUrl) { return $true }
    $json = $evt | Add-Member -NotePropertyName node -NotePropertyValue $BaseUrl -Force -PassThru | ConvertTo-Json -Depth 5 -Compress
    $headers = @{}
    if ($JiraWebhookSecret) { $headers['X-Automation-Webhook-Token'] = $JiraWebhookSecret }
    try {
        Invoke-RestMethod -Method Post -Uri $JiraWebhookUrl -Headers $headers -ContentType 'application/json' `
            -Body ([Text.Encoding]::UTF8.GetBytes($json)) -TimeoutSec $TimeoutSec | Out-Null
        return $true
    } catch {
        Write-Warning "Jira webhook failed: $($_.Exception.Message)"
        return $false
    }
}

function Get-State {
    $state = @{ after = 0; failures = 0; unreachable_alerted = $false; stale_alerted = $false; auth_alerted = $false }
    if (Test-Path $StateFile) {
        try {
            $saved = Get-Content $StateFile -Raw | ConvertFrom-Json
            foreach ($name in @($state.Keys)) {
                if ($null -ne $saved.$name) { $state[$name] = $saved.$name }
            }
        } catch {
            Write-Warning "Ignoring unreadable state file $StateFile"
        }
    }
    return $state
}

function Save-State($state) {
    $state | ConvertTo-Json | Set-Content -Path $StateFile
}

# Returns the feed, or a failure object: @{ failed = $true; status = <http status or 0>; message = <text> }.
function Get-Feed([long]$after) {
    $uri = "$($BaseUrl.TrimEnd('/'))/events/v1/feed?after=$after&limit=100"
    $message = ''
    for ($attempt = 1; $attempt -le $Retries; $attempt++) {
        try {
            return Invoke-RestMethod -Uri $uri -Headers @{ Authorization = "Bearer $Token" } -TimeoutSec $TimeoutSec
        } catch {
            $response = $_.Exception.Response
            $status = if ($response) { [int]$response.StatusCode } else { 0 }
            $message = $_.Exception.Message
            if ($status -eq 401 -or $status -eq 403) {
                return @{ failed = $true; status = $status; message = $message }
            }
            if ($attempt -lt $Retries) {
                $wait = [math]::Pow(2, $attempt)
                if ($status -eq 429 -and $response.Headers.RetryAfter.Delta) {
                    $wait = [math]::Min(30, $response.Headers.RetryAfter.Delta.TotalSeconds)
                }
                Start-Sleep -Seconds $wait
            }
        }
    }
    return @{ failed = $true; status = $status; message = $message }
}

$state = Get-State
$exitCode = 0

for ($page = 0; $page -lt 20; $page++) {
    $feed = Get-Feed ([long]$state.after)

    if ($feed -is [hashtable] -and $feed.failed) {
        if ($feed.status -eq 401 -or $feed.status -eq 403) {
            if (-not $state.auth_alerted) {
                Send-Alert 'uPHPtime key rejected' "The node refused the puller token (HTTP $($feed.status)). It may be revoked or expired: create or rotate one with pullers:add / pullers:keys:rotate."
                $state.auth_alerted = $true
            }
            Save-State $state
            exit 2
        }
        $state.failures = [int]$state.failures + 1
        if ($state.failures -ge $FailureThreshold -and -not $state.unreachable_alerted) {
            Send-Alert 'uPHPtime node unreachable' "$($state.failures) polls in a row failed: $($feed.message)"
            $state.unreachable_alerted = $true
        }
        Save-State $state
        exit 1
    }

    if ($state.unreachable_alerted) {
        Send-Alert 'uPHPtime node reachable again' "Polling works again after $($state.failures) failed polls."
    }
    $state.failures = 0
    $state.unreachable_alerted = $false
    $state.auth_alerted = $false

    # Judge staleness against the node's own clock so a skewed local clock cannot cause a false alarm.
    $lastCheck = $feed.status.last_check_at
    $stale = $true
    if ($lastCheck) {
        $age = ([datetimeoffset]$feed.node_time - [datetimeoffset]$lastCheck).TotalSeconds
        $stale = $age -gt [double]$feed.status.stale_after_seconds
    }
    if ($stale -and -not $state.stale_alerted) {
        Send-Alert 'uPHPtime is not checking' "The node is up but its last check was at $(if ($lastCheck) { $lastCheck } else { 'never' })."
        $state.stale_alerted = $true
    } elseif (-not $stale -and $state.stale_alerted) {
        Send-Alert 'uPHPtime is checking again' "Last check at $lastCheck."
        $state.stale_alerted = $false
    }
    if ($stale) { $exitCode = 3 }

    $jiraFailed = $false
    foreach ($evt in $feed.events) {
        # Jira goes first so a refused event is not announced twice when the next run retries it.
        if (-not (Send-Jira $evt)) {
            $jiraFailed = $true
            break
        }
        if ($evt.kind -eq 'down') {
            Send-Alert "$($evt.site_name) is down" "$($evt.error)"
        } else {
            Send-Alert "$($evt.site_name) recovered" "Down for $([math]::Round($evt.duration_seconds / 60)) minutes"
        }
        $state.after = $evt.id
    }
    if ($jiraFailed) {
        Save-State $state
        exit 4
    }

    # Save the cursor only after every event above was handled, so a failure re-delivers instead of skipping.
    $state.after = $feed.next_after
    Save-State $state

    if (-not $feed.has_more) { break }
}

exit $exitCode
