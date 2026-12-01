# Phase 4: Deployment Center

Gap report §3. Existing: pipeline, per-app lock, queued-cancel by newer deploys, rollback, redeploy, live output.

## Cancel
- Queued: cancelled at once (compare-and-set, as today).
- Cloning / installing / building: a cancel *request* is stored (`cancel_requested_at`, `cancelled_by`). The job
  checks it before each stage and stops before activation, so the live release is never touched; the unfinished
  release folder is cleaned up. The stage that is running finishes first (remote commands are not killed).
- Deploying / testing / finished: refused ("too late: traffic is switching" / already finished).
- `DeploymentStatus::canTransitionTo(Cancelled)` now also allows cloning/installing/building.

## Deployment Center page (`/deployments`)
- Stats for the last 30 days: total, succeeded, failed, cancelled, success rate, average and slowest duration,
  in progress now; a 14-day chart by outcome.
- History across all of the team's apps: app, status, branch/commit/message, trigger, triggered by, started,
  duration; filters (outcome, app, search in commit/branch/message), 25 per page.
- Row actions: view log, cancel, redeploy, rollback (existing rules), all server-side authorized (`deploy`).

## Log viewer
- Existing `DeploymentLog` gains search (filters lines, highlights matches, counts), copy and download.
- Download: `GET apps/{app}/deployments/{deployment}/log` → text/plain attachment with every stage's output.
- The center's log dialog polls every 3 s until the deployment finishes.

## Not in this phase
Killing a remote command mid-stage, deploy approvals, deployment notifications per app.
