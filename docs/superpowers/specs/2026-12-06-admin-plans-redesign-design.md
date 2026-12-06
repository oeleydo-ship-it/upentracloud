# Admin Plans redesign and quota visibility — design

## Why

The super admin Plans page (`/admin/plans`) is a stack of per-plan forms, each about 20
inputs, so plans can't be compared and the page reads as a wall of fields. The owner asked
to "redesign the plan in upentra cloud superadmin and proper quota and gated features" and
then handed the design over ("redesign it"). Everything below is the builder's call.

## What exists (2026-12-06)

- `PlanLimitGuard` enforces every quota (servers, apps, deploys a month, members, databases,
  custom domains, backup schedules, API tokens) at the one place each item is created, and the
  features (API access, IP allowlist, hourly backups) plus backup retention and the per-plan
  API rate. The 80% email job covers every quota. See plan `2026-11-30-plans-pricing-gating-quotas.md`.
- Gaps: `priority_support` is shown to customers but can't be edited by the admin; the
  database panel (server page) and the domains panel (app page) only explain a limit after a
  refused add, never show usage beforehand; the admin can't see how many teams are on a plan.

## Approaches

1. **Comparison table + side-panel editor (chosen).** One read-only table, a column per plan,
   rows grouped; "Edit" opens the plan in a side panel with the same groups. Compares at a
   glance and keeps editing one plan at a time, matching the one-plan `PUT` endpoint.
2. Editable spreadsheet (inputs in every cell, one save). Dense, but 4 plans × 25 fields of
   inputs is the same wall, and a single save across plans needs a new bulk endpoint.
3. Tabs per plan. Tidier than today but still no comparison.

## Design

- **Header:** title, one-line explanation. Stripe usage-price problem stays as an alert.
- **Platform plans table:** columns Free, Starter, Pro, Business (by `sort`), each header with
  name, monthly/yearly price, sale status badge, number of teams on it, and Edit. Row groups:
  *Pricing* (monthly, yearly, lifetime, trial days, offered), *Resources* (own & connected
  servers, apps, members, databases, custom domains, backup schedules, API tokens), *Per month*
  (deploys), *Backups* (retention days, hourly), *API* (access, requests a minute),
  *Features* (IP allowlist, priority support). Unlimited shows "Unlimited"; features ✓ / —.
- **Editor (Sheet):** same groups; each limit is a number with an "Unlimited" switch (switch on =
  null); features are switches; prices sit next to their Stripe price IDs. Errors shown inline;
  saves with the existing `PUT /admin/plans/{plan}` (plus `priority_support`).
- **Managed server plans:** existing component, placed after platform plans.
- **Unpaid invoices:** unchanged form, at the bottom.
- **Team counts:** `TeamPlan::teamCounts()` resolves every team's plan in one pass (eager-loaded
  subscriptions and items), so the page doesn't do per-team plan queries.
- **Customer side:** `DatabasesPanel` and `DomainsPanel` get the team's quota and show usage
  ("3 of 10 databases") with `PlanLimitAlert`, and the add button is disabled at the limit,
  as the apps and servers pages already do.

## Non-goals

- No change to which limits exist or how they're enforced (already server-side and tested).
- No bulk editing across plans; no new plans created from the page.
- Nothing existing is removed when a team is over a limit (unchanged rule).

## Tests

Pest: `priority_support` saves and is optional; index exposes `prioritySupport` and team
counts; server page exposes the database quota; app page exposes the domain quota.
