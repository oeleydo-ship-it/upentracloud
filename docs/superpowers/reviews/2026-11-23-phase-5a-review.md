# Phase 5a review — outcome

A fresh whole-phase review of Billing (e2b81b6..12adf59) found three critical issues and seven important ones. Nine were fixed below, each with a test that failed first; the tenth (existing teams) needs no change before launch. One minor was promoted because it puts usage on the wrong invoice.

## Fixed

- **C1 — Stripe webhooks were accepted unsigned.**
  - With `STRIPE_WEBHOOK_SECRET` empty, Cashier skips signature checks, so anyone could post "invoice paid" or "payment failed".
  - `/webhooks/stripe` now answers 403 until the secret is set. The Stripe variables are listed in `.env.example`.
- **C2 — A late or replayed "payment failed" restarted dunning.**
  - Stripe can deliver events out of order and retry them. A failure that arrived after the invoice was paid suspended a paying team.
  - A failure only counts if Stripe still has an open invoice with a failed attempt. "Paid" only clears dunning when nothing else is owed. The daily run re-checks Stripe before suspending or deleting anything.
- **C3 — Deleting a team or account left Stripe billing.**
  - The subscription kept charging with no way left to cancel it, and managed VMs kept running at Upentra's cost.
  - A team with a valid subscription or live managed servers can't be deleted, and neither can an account that solely owns one. The message says to cancel in Billing and delete the managed servers first.
- **I4 — Managed servers could run unbilled.**
  - After a subscription ended, usage was still accrued but no longer billed. A card saved through the portal counted as payable without a subscription.
  - A team with managed servers and no valid subscription now enters dunning (reason "no subscription", with its own email). A card only counts with a valid subscription that carries the usage price. Usage of unsubscribed teams is kept, not sent, until they subscribe again.
- **I5 — Servers created during dunning were never suspended.**
  - Creating managed servers is refused while a team owes money. The daily run suspends every live managed server of a suspended team, not only those it found the first time.
- **I6 — Re-pricing a plan dropped its subscribers to Free.**
  - Plans are matched by Stripe price; existing subscribers stay on the old price.
  - When an admin changes a plan's Stripe price, the old one is kept in `plan_prices` and still maps to the plan.
- **I7 — Two checkouts made two subscriptions.**
  - Two tabs or the back button could subscribe a team twice, billing plan and usage twice.
  - A second subscription is cancelled as soon as its "created" webhook arrives, and the audit log records it.
- **I8 — Missed hours were never charged.**
  - If the scheduler was down at :05, that hour was lost for every managed server.
  - Each run now fills any of the last 48 hours not yet done, oldest first, starting after the last hour it finished.
- **I9 — A wrong Stripe usage price would bill 1000 times too much or too little.**
  - Usage is sent in units of $0.00001, so the price must be USD, metered, 0.001 cents per unit, on the meter Upentra reports to.
  - Gateway checks this against Stripe (a good answer is cached for ten minutes). Checkout is refused while it's wrong, and the admin Plans page says what's wrong.
- **Promoted (minor 13) — Late usage reports went on the next invoice.**
  - Meter events carried no timestamp, so Stripe used the time of sending. A report sent after midnight on the 1st billed the previous month's last hours into the next month.
  - Each event now carries the last second of the hour it belongs to.
- **Minor 16 — The early-charge threshold was set on the wrong subscription.** It's now set on the subscription the webhook is about.
- **Minor 12 — Large tables were loaded at once in dunning.** It walks teams and servers by id.

## Ruled out

- **I10 — Existing production teams would drop to Free when limits go live.** There are no production teams yet; Upentra hasn't launched. Before launch with existing customers, they'd need subscriptions or a grandfathered plan.

## Deferred minors

- **Deploy-limit race (11).** Two deploys at the same instant can both pass the monthly count. The team-row lock serializes most limit checks, and one extra deploy costs nothing.
- **Invite and accept at the same time (14).** Both take team locks in a different order and could deadlock; one request fails and can be retried.
- **15 and 17.** Wording and log detail; no customer effect.

## Still unverified

- **Stripe test mode, end to end.** Checkout, the portal, webhooks, meter events and the price check have only run against recorded Stripe responses. This needs Stripe test keys, a metered price on the `upentra_managed_usage` meter, and a webhook endpoint at `/webhooks/stripe`.
