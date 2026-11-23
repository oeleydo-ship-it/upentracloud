# Phase 5a — Billing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Teams pay for Upentra:
- Stripe subscriptions on four plans whose limits are enforced.
- Managed servers sold at provider cost plus a markup the super admin sets, billed hourly up to a monthly cap on the same invoice.
- Unpaid bills lead, step by step, to suspended and then deleted managed servers.

**Architecture:**
- **Module:** a new `Billing` domain module. The team is the Stripe customer (Cashier `Billable` on `Team`).
- **Stripe behind a contract:** every Stripe call goes through a `BillingGateway` contract (spec §2). `StripeGateway` wraps Cashier and the Stripe client; `FakeBillingGateway` records calls for tests.
- **One subscription per paying team:** each team that has added a card has one `default` subscription with two items:
  - the plan's price (Free is a $0 price);
  - one metered price for managed servers, billed per cent of usage through a Stripe Billing Meter.
  - So plan fees and server usage land on the same invoice (spec §9.2).
- **Plan limits:** enforced in Actions through `PlanLimitGuard`.
- **Customer prices:** snapshotted onto the server when it's created.

**Tech Stack:** Laravel 13, `laravel/cashier` ^16.11 (Stripe; Billing Meters for usage), phase 0–4 modules (Teams, Servers, Providers, Notifications, Audit, Platform settings), React + Inertia.

**Spec:** `docs/superpowers/specs/2026-11-22-upentra-cloud-platform-design.md`: §9 Billing, §4.3 RBAC (billing = owner), §12 phase 5, §13 tables, §19 open items 2–3.

**Phase 5 is split into five plans.** The spec's phase 5 bundles independent subsystems, so each gets its own plan, executed in order:
- **5a (this plan):** billing.
- **5b:** admin panel — users, servers, deployments, revenue, subscriptions, logs, system health.
- **5c:** API v1 and OpenAPI docs.
- **5d:** security hardening — WAF, IP restrictions, rate limits, security events.
- **5e:** production image, deploy scripts and a load test.

5a includes only the admin pages billing can't run without: plans, markup rules, billing settings and a basic revenue view. 5b builds the rest of the admin panel around them.

## Global Constraints

- **Phase 0–4 rules still apply:** Docker-only PHP, ULIDs in URLs, fail-closed `BelongsToTeam`, `@sh()` in scripts, secrets never logged or sent to the browser, Larastan level 8, sentence-case copy, status colours only for status.
- **Permissions:** only `Permission::ManageBilling` (owners) can change the plan, payment method or invoices. Every member can see the plan and usage.
- **Plans (spec §9.1).** Seed the limits exactly; `null` means unlimited:

  | Plan | Servers | Apps | Deploys / month | Members |
  | --- | --- | --- | --- | --- |
  | Free | 1 | 2 | 50 | 1 |
  | Starter | 3 | 15 | 500 | 3 |
  | Pro | 15 | null | 5000 | 10 |
  | Business | null | null | null | null |

  - Marketplace is included on every plan. Business adds `priority_support = true`.
- **Prices aren't invented.** Plans are seeded without prices or Stripe price IDs.
  - A paid plan can be chosen only once the super admin has set its `stripe_price_id` and display price.
  - Free needs a `stripe_price_id` for a $0 price before a team can add a card.
- **Markup isn't invented.** Managed servers can't be created until a global markup rule exists ("Managed servers aren't priced yet."), and the admin sees a warning.
- **Markup rules:** `type` is `percent` or `fixed`, with a `scope`:
  - `global`;
  - `provider` (a provider type);
  - `provider_size` (provider type plus size slug).
  - The most specific rule wins. `fixed` adds an amount per month; the hourly price is the monthly price divided by 730.
  - **Rounding:** customer prices round up to the cent.
- **Snapshot:** each managed server stores `hourly_price` and `monthly_cap` (the customer price) next to the existing `hourly_cost` and `monthly_cost` (the provider cost). Later markup or provider changes never reprice a running server.
- **Usage:**
  - Hourly accrual for each managed server that existed during the hour (created to deleted, any status except `deleted`).
  - Capped per server per calendar month (UTC) at `monthly_cap`.
  - Recorded in cents in `usage_records`, idempotent per server and hour.
  - Reported to the Stripe meter `upentra_managed_usage` with `identifier` set to the record's ULID.
- **Card required** before the first managed server. Free-plan teams add a card through Checkout, which subscribes them to Free ($0) plus the metered item.
- **Billing threshold:** set on the subscription (`billing_thresholds.amount_gte`) from the `billing.threshold_cents` setting (default 10000).
- **Dunning** (defaults; super admin can change them):
  - `invoice.payment_failed` sets `past_due_since` and sends a payment-failed email.
  - After `billing.grace_days` (7), managed servers are powered off and set to `suspended`, with a `server.suspended` email.
  - After a further `billing.delete_after_days` (14), their apps and servers are deleted, with an email.
  - `invoice.paid` clears it and powers suspended servers back on, with an email.
  - Own-provider and BYO servers are never suspended.
- **Cancelled subscription:** a team whose subscription ends falls back to Free limits. Nothing is deleted, but new servers, apps, deploys and members beyond the limits are refused.
- **Webhooks:** Cashier's controller at `/stripe/webhook`, signature-verified (`STRIPE_WEBHOOK_SECRET`), excluded from CSRF.

## Review Focus

1. **Double billing and missed billing.**
   - Re-running the accrual or reporting job never charges an hour twice.
   - A server deleted mid-hour is charged for that hour.
   - The cap holds across many hours.
   - → Task 5.
2. **Limits at the edges.**
   - A team exactly at a limit is refused, with a message naming the plan and the upgrade.
   - Concurrent creates can't both pass a limit of one remaining.
   - Downgrading below current usage blocks new items but deletes nothing.
   - → Task 2.
3. **Dunning on the wrong servers.**
   - Only the team's managed servers are suspended or deleted.
   - A payment that arrives during grace or suspension stops the process and resumes servers.
   - Each step emails once.
   - → Task 6.
4. **Webhook trust.**
   - Unsigned or forged webhooks are rejected.
   - An event for an unknown customer is ignored.
   - Replays are harmless.
   - → Tasks 4 and 6.
5. **Who can pay and see money.**
   - Only owners reach checkout, the billing portal or plan changes.
   - Viewers see usage but no payment details.
   - Another team's billing → 404.
   - → Tasks 4 and 7.

---

## File structure

```
app/Domains/Billing/  Models/{Plan,MarkupRule,UsageRecord}.php
                      Contracts/BillingGateway.php  Gateways/{StripeGateway,FakeBillingGateway}.php
                      Services/{PlanLimitGuard,ServerPricing,UsageMeter,TeamPlan}.php
                      Actions/{StartCheckout,ChangePlan,HandlePaymentFailed,HandleInvoicePaid}.php
                      Jobs/{AccrueManagedUsage,ReportUsage,EnforceDunning,RecordBandwidth}.php
                      Listeners/StripeEventListener.php  BillingServiceProvider.php
app/Http/Controllers/Teams/BillingController.php
app/Http/Controllers/Admin/{PlanController,MarkupRuleController,RevenueController}.php
resources/js/pages/teams/billing.tsx  pages/admin/{plans,markup,revenue}.tsx
```

---

### Task 1: Cashier, schema and the gateway contract

**Files:**
- `composer require laravel/cashier:^16.11`, then publish and run the Cashier migrations with the billable model set to `Team`.
- Migration `create_billing_tables`:
  - `plans`;
  - `markup_rules`;
  - `usage_records`;
  - on `servers`: `hourly_price decimal(10,5)` and `monthly_cap decimal(10,2)`, both nullable;
  - on `teams`: `past_due_since`, `suspended_at` and `dunning_step`.
- `TeamsServiceProvider`: `Cashier::useCustomerModel(Team::class)`.
- `Team`: `use Billable`, with `stripeEmail()` returning the owner's email.
- `config/billing.php`.
- `PlanSeeder`.
- Tests: `tests/Feature/Billing/BillingSchemaTest.php`.

**Interfaces — Produces:**
- **Tables:**
  - `plans(id, ulid, slug unique, name, max_servers, max_apps, max_deploys_per_month, max_members, priority_support bool, price_monthly decimal nullable, stripe_price_id nullable, is_active, sort)`.
  - `markup_rules(id, scope global|provider|provider_size, provider_type nullable, size_slug nullable, type percent|fixed, value decimal(10,2))`, unique on `[scope, provider_type, size_slug]`.
  - `usage_records(id, ulid, team_id, server_id nullable, kind managed_hour|bandwidth, period char(7) YYYY-MM, hour_at datetime nullable, quantity bigint, amount_cents int, reported_at nullable)`, unique on `[server_id, kind, hour_at]`.
- **`BillingGateway` interface:**
  - `checkoutUrl(Team $team, Plan $plan, string $successUrl, string $cancelUrl): string`
  - `portalUrl(Team $team, string $returnUrl): string`
  - `swapPlan(Team $team, Plan $plan): void`
  - `hasPaymentMethod(Team $team): bool`
  - `reportUsage(Team $team, int $cents, string $identifier): void`
  - `setThreshold(Team $team, int $cents): void`
  - `currentPlanSlug(Team $team): ?string`
- **`FakeBillingGateway::install()`:** public arrays `checkouts`, `swaps`, `reported`, `thresholds`; settable `$paymentMethod` and `$plans`.
- **`config('billing')`:** `meter_event`, `metered_price_id`, `threshold_cents`, `grace_days`, `delete_after_days`. The last three can be overridden in platform settings under `billing.*`.

- [ ] Steps:
  - Failing tests:
    - seeded plans match the limits table exactly;
    - Team is the Cashier customer, and its email is the owner's;
    - the `usage_records` unique key holds;
    - the fake gateway is bound in tests.
  - → FAIL → implement → PASS → commit `feat(billing): Cashier, schema and gateway`.

---

### Task 2: Plans and limits

**Files:**
- `Services/TeamPlan.php`.
- `Services/PlanLimitGuard.php`.
- Calls added in:
  - `CreateServer` (servers);
  - `CreateApplication` and `InstallTemplate` (apps);
  - `QueueDeployment` (deploys this month; rollbacks count too);
  - `InviteMember` (members plus pending invitations);
  - `AcceptInvitation` (re-check).
- Tests: `tests/Feature/Billing/PlanLimitsTest.php`.

**Interfaces:**
- `TeamPlan::for(Team): Plan`: the subscribed plan when the `default` subscription is active, otherwise Free.
- **`PlanLimitGuard::ensure(Team $team, string $resource): void`:**
  - `$resource` is `servers`, `apps`, `deploys` or `members`.
  - Throws a `ValidationException` on key `plan` with "Your {Plan} plan includes {n} {resource}. Upgrade to add more." (deploys: "… {n} deploys a month …").
  - Counts:
    - servers: not deleted;
    - apps: not trashed;
    - deploys: created this calendar month UTC, any status except `cancelled`;
    - members: members plus unexpired invitations.
  - It runs under the same row lock each action already takes (for servers and apps, the team row with `lockForUpdate`), so two concurrent creates can't both pass a limit with one slot left.
  - Webhook-triggered deploys over the limit fail with the same message as the failure reason.

- [ ] Steps:
  - Failing tests:
    - each resource is refused exactly at its limit and allowed below it;
    - unlimited (`null`) is never refused;
    - a cancelled subscription falls back to Free limits;
    - a downgrade below current usage blocks new items but keeps existing ones;
    - two concurrent server creates at limit − 1 let only one through;
    - the message names the plan.
  - → FAIL → implement → PASS → commit `feat(billing): plan limits`.

---

### Task 3: Markup and managed-server prices

**Files:**
- `Models/MarkupRule.php`.
- `Services/ServerPricing.php`.
- `CreateServer` (snapshot, price check, card check).
- The server create page's props show the customer price for managed sizes.
- Tests: `tests/Feature/Billing/ServerPricingTest.php`.

**Interfaces:**
- **`ServerPricing::quote(ProviderSize $size): array{hourly: string, monthly: string}`:**
  - Customer price as strings with 5 and 2 decimals.
  - Monthly price: cost plus the percent markup, or cost plus the fixed amount.
  - Hourly price: monthly ÷ 730, rounded up to 5 decimals.
  - Throws `ValidationException` on `size` with "Managed servers aren't priced yet." when no global rule exists.
- `ServerPricing::rule(ProviderSize): MarkupRule`: the most specific rule, `provider_size`, then `provider`, then `global`.
- **Managed `CreateServer`:**
  - Refuses without a payment method: "Add a card in Billing before creating a managed server." (`payment` key), with a link.
  - Then snapshots `hourly_price` and `monthly_cap` from `quote()`.
  - Own-provider and BYO servers get no price.

- [ ] Steps:
  - Failing tests:
    - percent and fixed markup;
    - the most specific rule wins;
    - rounding up;
    - no global rule means refused;
    - the snapshot is unchanged after a markup edit;
    - the card is required (fake `paymentMethod = false`);
    - create-page props contain customer prices, never `hourly_cost` or `monthly_cost`.
  - → FAIL → implement → PASS → commit `feat(billing): markup and managed prices`.

---

### Task 4: Checkout, plan changes, portal and webhooks

**Files:**
- `Actions/StartCheckout.php` and `Actions/ChangePlan.php`.
- `Http/Controllers/Teams/BillingController.php`:
  - `GET /teams/{team}/billing`
  - `POST …/billing/checkout {plan}`
  - `POST …/billing/plan {plan}`
  - `GET …/billing/portal`
- Cashier webhook route and `Listeners/StripeEventListener.php` (on Cashier's `WebhookReceived`).
- `Gateways/StripeGateway.php`.
- Tests: `tests/Feature/Billing/CheckoutTest.php` and `StripeGatewayTest.php` (Stripe client calls through `Http::fake` with recorded responses).

**Interfaces:**
- **Checkout:**
  - Used when the team has no active subscription.
  - Creates a Checkout session in subscription mode with the plan's price and the metered price.
  - Redirects to Stripe.
  - Refused for plans without a `stripe_price_id`: "This plan isn't available yet."
- **Plan change:** with an active subscription, swaps the plan item and keeps the metered item. Downgrades take effect at once (Stripe prorates).
- **Portal:** the Stripe billing portal, for card and invoices.
- **The listener handles:**
  - `customer.subscription.created`, `updated` and `deleted`: Cashier syncs these, and the listener records audit `billing.plan_changed`;
  - `invoice.payment_failed`: `HandlePaymentFailed` (Task 6);
  - `invoice.paid`: `HandleInvoicePaid` (Task 6).
  - Events for unknown customers are ignored. Replaying the same event changes nothing.
- On subscription create or update, `setThreshold()` is called with the configured threshold.

- [ ] Steps:
  - Failing tests:
    - an owner gets a checkout redirect, while a developer or viewer gets 403;
    - another team's billing page → 404;
    - a plan with no price is refused;
    - a plan change calls `swapPlan`;
    - the portal redirect;
    - a forged webhook signature → 403 (Cashier verify);
    - an unknown customer is ignored;
    - a replayed `invoice.paid` doesn't double-resume;
    - the threshold is set.
  - → FAIL → implement → PASS → commit `feat(billing): checkout, plan changes and webhooks`.

---

### Task 5: Managed-server usage

**Files:**
- `Jobs/AccrueManagedUsage.php` (hourly, at :05, for the hour just completed).
- `Jobs/ReportUsage.php` (every 15 minutes).
- `Jobs/RecordBandwidth.php` (daily; totals from `server_metric_rollups`).
- `Models/UsageRecord.php`.
- `Services/UsageMeter.php`.
- Tests: `tests/Feature/Billing/UsageTest.php`.

**Interfaces:**
- **`AccrueManagedUsage::handle(?CarbonInterface $hour = null)`:**
  - Covers each managed server that existed at any point in the hour, soft-deleted ones included when `deleted_at` falls after the hour starts.
  - Inserts one `managed_hour` record: `amount_cents = min(ceil(hourly_price × 100), cap − already this period)`, never below 0.
  - Skips records that would be 0 after the cap.
  - `insertOrIgnore` on the unique key.
- **`ReportUsage`:**
  - Sends each unreported record with `amount_cents > 0` through `reportUsage(team, cents, record ulid)`.
  - Sets `reported_at` on success. Failures stay unreported for the next run.
  - Teams without a Stripe customer are left until they have one.
- `UsageMeter::currentMonth(Team): array{managedCents: int, servers: int, apps: int, deploys: int, bandwidthBytes: int}`, for the billing page.
- `RecordBandwidth`: per server per day, the sum of `(net_rx_bps + net_tx_bps) × 300` over the day's 5-minute rollups. Kind `bandwidth`; tracked but not billed.

- [ ] Steps:
  - Failing tests:
    - one record per server per hour, even when run twice;
    - a server created at :50 is charged for that hour;
    - one deleted at :10 is charged, one deleted the hour before isn't;
    - the cap: the sum for a month never exceeds `monthly_cap × 100`, and records after the cap are skipped;
    - a new month restarts the cap;
    - own-provider and BYO servers are never accrued;
    - reporting is idempotent (identifier = ulid, `reported_at` set once);
    - a failed report is retried;
    - bandwidth totals.
  - → FAIL → implement → PASS → commit `feat(billing): managed-server usage`.

---

### Task 6: Dunning

**Files:**
- `Actions/HandlePaymentFailed.php` and `Actions/HandleInvoicePaid.php`.
- `Jobs/EnforceDunning.php` (daily).
- `NotificationEvent::PaymentFailed` (`payment.failed`, on by default; sent to owners only).
- Notifications:
  - `PaymentFailed`;
  - `ServersDeletedForNonPayment`;
  - `ServersResumed`.
  - `ServerSuspended` already exists.
- Server suspend and resume use the provider's power off and on, plus `transitionTo(Suspended)` or `transitionTo(Ready)`.
- Tests: `tests/Feature/Billing/DunningTest.php`.

**Interfaces:**
- **`HandlePaymentFailed(Team)`:** sets `past_due_since` (keeping the earlier date if already set) and `dunning_step = 'grace'`. Emails `payment.failed` once per step.
- **`EnforceDunning`:**
  - `grace` past `grace_days`: power off and suspend the team's ready or offline managed servers, set `dunning_step = 'suspended'` and `suspended_at`, and send one `server.suspended` email per team listing the servers.
  - `suspended` past `delete_after_days`:
    - delete each suspended managed server's apps, with `DeleteApplication` acting as the team owner (DNS records and the server clean-up job included);
    - then delete the servers with `DeleteServer`;
    - set `dunning_step = 'deleted'` and send one email.
- **`HandleInvoicePaid(Team)`:** if `dunning_step` is `grace` or `suspended`, clears it, powers suspended managed servers back on (`Ready`), and sends one `ServersResumed` email when any were resumed. Replays are no-ops.
- Every step writes an audit entry, and nothing is ever applied to own-provider or BYO servers.

- [ ] Steps:
  - Failing tests:
    - the timeline at day 0, 7 and 21 with frozen time;
    - only managed servers are affected;
    - another team's servers are untouched;
    - a payment during grace stops the process;
    - a payment during suspension resumes the servers;
    - each email is sent once even when the job runs daily;
    - the durations come from settings;
    - deletion removes the apps' DNS records (FakeDns) and queues the server clean-up.
  - → FAIL → implement → PASS → commit `feat(billing): dunning`.

---

### Task 7: Billing pages and admin billing settings

**Files:**
- `pages/teams/billing.tsx`:
  - current plan and limits with usage bars (servers, apps, deploys this month, members);
  - managed-server charges so far this month;
  - the plan picker (checkout or change), the "Manage card and invoices" button (owners), and a past-due banner.
- Upgrade prompt: forms show `errors.plan` with a link to billing.
- Admin:
  - `pages/admin/plans.tsx` (edit limits, display price, Stripe price ID, active);
  - `pages/admin/markup.tsx` (rules plus a live preview table of provider cost → markup → customer price for every synced size);
  - `pages/admin/revenue.tsx`.
- Platform settings: threshold, grace days and delete-after days.
- Sidebar: "Billing" in team settings; admin nav items.
- Tests: PHP page tests (props, permissions, no payment details for viewers) and Vitest (usage bar, preview table).

**Interfaces:**
- **Revenue view (this month):**
  - Subscription MRR: the sum of active subscriptions' plan `price_monthly`.
  - Managed revenue: the sum of `managed_hour` cents.
  - Provider cost: the hours accrued × `hourly_cost`, capped at `monthly_cost`.
  - Gross margin: managed revenue − provider cost.
  - Each is labelled as estimated from Upentra's records; Stripe stays the source of truth for invoices.
- **The markup preview** uses `ServerPricing::quote()` for every available size, grouped by provider.

- [ ] Steps:
  - Failing page tests and Vitest → FAIL → implement → PASS.
  - Visual check: light, dark, 375 px.
  - Commit `feat(ui): billing pages and admin pricing`.

---

### Task 8: Verification

- [ ] Run the full suite, PHPStan, Pint, `vp check`, `tsc`, Vitest and a build.
- [ ] **Stripe test mode, end to end, with the product owner's test keys:**
  - create the products and prices, the `upentra_managed_usage` meter and the metered price;
  - check out on Free with test card `4242 4242 4242 4242`, then create a managed server on the Fake provider;
  - run the accrual and report jobs, and check the meter events in the Stripe dashboard;
  - force `invoice.payment_failed` with `stripe trigger` (or card `4000 0000 0000 0341`) and walk the dunning steps with shortened durations.
  - Record anything that couldn't be run.
- [ ] Get a fresh whole-plan review, then fix the critical and important findings test-first.

## Rulings made while planning

- **Phase 5 is split into 5a–5e.** They are independent subsystems, each testable on its own; billing comes first because launch depends on it.
- **One `default` subscription with a $0 Free price plus a metered item.** Plan fees and server usage share one invoice (spec §9.2), and Free-plan teams can still run managed servers once they add a card.
- **Usage goes to Stripe Billing Meters in cents.** One meter covers every server price and per-server cap, because Upentra computes the amount and Stripe sums it. Stripe's legacy usage-records API is not used.
- **The cap applies per calendar month (UTC),** not per Stripe billing period. It's simpler and predictable for customers, and the difference is at most a partial month.
- **No invented prices or markup.** Paid plans and managed servers stay unavailable until the super admin sets them (spec §19 item 2).
- **Billing has no new Permission enum value.** It uses the existing `ManageBilling` (owner only).

## Open items for the product owner

1. Stripe account and test keys (`STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`), needed for Task 8's end-to-end check.
2. Plan prices and the default markup. Both are entered in the admin pages; nothing is charged until they're set.
