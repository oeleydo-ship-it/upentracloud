# Phase 7: cost analytics

Gap report §11. Only stored or provider-reported numbers; every figure says where it comes from.

## Sources
- **Managed servers (billed by Upentra):** actual = `usage_records` (managed_hour) for the month, the same
  numbers the invoice uses. Estimate for the month = monthly cap of each server that runs.
- **Your own provider accounts (DigitalOcean / Hetzner):** Upentra doesn't bill these. Estimate to date =
  started hours in the month × the server's hourly list price, capped at its monthly price (how both
  providers bill). Labelled "estimated from list price".
- **DigitalOcean actual:** `GET /v2/customers/my/balance` per connected DO account (month-to-date usage of the
  whole DO account, which can include resources outside Upentra), cached 1 hour, shown as its own card.
- **BYO servers:** no price known; listed as "not tracked".
- **Plan:** the team's plan price for the month.

## Page (`/costs`)
- Month picker (current + 5 previous), totals: actual to date (Upentra-billed), estimated provider cost to date,
  projected end of month, plan price.
- Per-server table: mode, provider/size, hourly and monthly price, hours in the month, cost to date, projected,
  bandwidth, source.
- 6-month chart: Upentra-billed vs estimated provider cost.
- Visible to owners (billing) and admins (manage servers) only.

## Not in this phase
Hetzner actual billing (no billing API), cost alerts/budgets, per-app cost split.
