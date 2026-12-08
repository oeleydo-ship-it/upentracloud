# Build boost: temporary build machines

Date: 2026-12-08
Status: draft, awaiting approval

## Why

Builds run on the customer's own server, over SSH (`InstallStage`, `BuildStage` → `DeploymentContext::run` → `SshService::runScript`). On a 1–2 GB server, Next.js and other Node builds get killed for memory (exit 137); Formbricks was the case that started this. Today the only advice is "build one package at a time or buy a bigger server". Customers want the small server to *run* the app, not to *build* it.

Build boost rents a larger machine on the platform's own cloud account for the length of one build, ships the built release to the customer's server, and destroys the machine. The customer pays per minute on the usage meter they already have.

## Goals

- A Node app whose build dies for memory on its own server deploys with one setting change, or one click on the failed deploy.
- The customer sees the price before turning it on, and the minutes and cost on each deploy and on the billing page.
- No machine outlives its build by more than a few minutes, even when the queue worker dies mid-deploy.
- No secret (env values, deploy key) ends up in deploy output, in the archive, or on a machine after it is destroyed.

## Non-goals (v1)

- Laravel's Composer install and Laravel front-end builds. Composer rarely runs out of memory; a Laravel Vite build could be added later by shipping only `public/build`.
- Docker / marketplace-template apps (they build images, not releases).
- ARM servers. v1 boost machines are x86-64; an ARM server gets "Build boost isn't available for ARM servers yet".
- Build caches in object storage (phase 2, below).
- A warm pool of build machines (see Approaches).
- Next.js `output: 'standalone'` slimming (phase 2; see Shipping).

## Anti-goals

- Surprise charges. Nothing is billed unless the team turned boost on for the app, or clicked the retry button that shows the price.
- Charging for our failures. If the machine never got ready (provider error, quota, boot timeout), the deploy fails with no charge.
- A boosted release that runs differently from a server-built one. Same OS release, same CPU architecture, same Node major, same package manager and same scripts as on the server.
- Silently falling back to building on the server when boost fails. The user turned boost on *because* the server can't build; a fallback would just OOM again, slowly.

## Approaches considered

1. **One fresh machine per deploy (chosen).** Create a VM, build, ship, destroy. Simple, isolated (no customer's code or secrets ever share a machine with another's), and it reuses the existing provider drivers unchanged except one new list method. Costs ~1–2 minutes of boot per deploy, which the customer pays for.
2. **A shared pool of warm build machines.** Builds start in seconds and Hetzner's hour rounding stops mattering. But it needs multi-tenant isolation on one machine (containers with memory limits, wiping between jobs), a scheduler, autoscaling and idle cost paid by the platform whether or not anyone builds. Worth it once boosted builds are frequent; v1's `build_machines` table and billing are designed so a pool can replace the "create" step later.
3. **Build in a Docker container and push an image to a registry.** Clean artifacts, but the panel deploys Node apps with pm2 from a release folder, not containers. It would mean a second runtime path for every Node app, a registry to run and pay for, and Docker on every customer server. Rejected for v1.

## Decisions

### Who turns it on

- **Plan:** a new boolean `plans.build_boost` says whether a team on that plan may use boost at all, and `plans.build_boost_free_minutes` (int, default 0) gives free minutes per calendar month. Editable in admin Plans like the other features.
- **App:** a new `applications.build_boost` setting: `off` (default), `8gb`, `16gb`. Settings → Build shows it with the price per minute. When on, every deploy of that app builds on a boost machine.
- **Retry button:** when a deploy fails because the build or install was killed for memory (`DeploymentContext::killedForMemory`), and the app type is supported, the failure panel shows "Retry with Build boost (8 GB, about $0.05)". If the failed deploy was already boosted at 8 GB, it offers 16 GB. The click redeploys the same commit once with that size; it does not change the app's setting. The panel also offers "Always use Build boost for this app".
- A team without a valid subscription that carries the metered usage price can't use boost (the button explains how to subscribe). A plan without `build_boost` shows the button disabled with "Not included in your plan".

### Sizes and price

| Size | Machine (DigitalOcean slug / Hetzner type) | Default price | Typical 5-minute build |
|---|---|---|---|
| Boost 8 GB | 4 vCPU / 8 GB (`s-4vcpu-8gb` / `cpx31`) | $0.01 per minute | $0.05 |
| Boost 16 GB | 8 vCPU / 16 GB (`s-8vcpu-16gb` / `cpx41`) | $0.02 per minute | $0.10 |

- Prices are platform settings, editable by the super admin.
- Billed per minute, rounded up, minimum 1 minute, from the moment the machine is created until it is deleted (boot included).
- A boosted build is capped at 45 minutes of machine time; past that the build is stopped and the deploy fails ("The build took more than 45 minutes on the boost machine").

### Provider and region

- Platform settings: `build_boost.enabled` (master switch), `build_boost.provider` (default DigitalOcean), price per size. The machine is created on the platform account for that provider (`ProviderAccountRepository::platformFor`). Contabo isn't offered (monthly billing).
- DigitalOcean is the default because it bills Droplets per second since 2026-01-01 (60 s minimum), so our cost tracks the per-minute price. Hetzner can be chosen; it rounds each server up to a full hour, which the platform absorbs (an hour of `cpx41` is ~€0.05).
- Region: if the customer's server is on the boost provider, use the server's region; otherwise the boost provider's region on the same continent as the server, falling back to the platform's default managed region. (Builder: a small continent map of provider regions is enough.)

### Image and toolchain

- Same Ubuntu release as the customer's server (24.04 normally; 22.04 if that's what the server runs), x86-64.
- cloud-init (`userData`) installs git, curl, build-essential, python3, zstd, and Node 22 from NodeSource, enables corepack, creates the `upentra` user and authorises a one-off SSH key the panel generated for this machine. The panel waits for a ready marker (`/var/lib/upentra-build-ready`) over SSH, up to 4 minutes.
- Node and package manager versions *(my call)*: `CloneStage`'s detect step also records the server's `node -v` major and the versions of pnpm/yarn/bun on the server. When `nodeMajor` is null, the build machine installs the server's major (not just 22). Package managers come from `package.json`'s `packageManager` field through corepack when set, else the server's major version of that manager. The detect step also records the server's `/etc/os-release` version and `uname -m` (servers don't store them today).
- Then the build uses the **same** scripts as on the server: `deploy.use-node` (so `context->nodeMajor` from `.nvmrc`/`engines` installs the same way), `deploy.install-node`, `deploy.build-node` with the app's `build_command`.

### The flow inside a deploy

`CloneStage` still runs on the customer's server first: it clones, detects the type, package manager and Node version, provisions the database and writes `.env` there. Only Install and Build move.

When the app (or the retry) asks for boost and the type `usesNode()`, the pipeline swaps `InstallStage` + `BuildStage` for one `BoostedBuildStage` that reports progress as Installing then Building, so the deploy timeline looks the same:

1. Create a `build_machines` row (status `creating`), then `CloudProvider::createServer` with labels `upentra=build-boost` and `upentra-build=<ulid>`. Output: "Starting an 8 GB build machine (DigitalOcean, fra1) at $0.01 per minute."
2. Wait for SSH and the ready marker (status `ready`; billing clock already running since create).
3. Upload over SFTP, mode 0600: the deploy key and the app's rendered `.env.node`. Clone the repository at the exact `commit_sha` the server cloned.
4. Run `install-node` then `build-node`, streaming output into the deploy log through the same output buffer and secret redaction (below). Exit 137 on 16 GB says "Even 16 GB wasn't enough…"; on 8 GB it suggests 16 GB.
5. Remove the `.env.node` symlink, `.git`, and the deploy key; `tar --zstd` the release folder; compute sha256; upload to the platform bucket with a presigned PUT URL.
6. On the customer's server: download with a presigned GET URL (15 minutes), check sha256, extract into `$releasePath` (replacing the clone), re-link `.env` to `shared/.env.node`. Then `ActivateStage` runs unchanged (pm2 starts `npm run start` from the release folder, which now has `node_modules` and the build).
7. `finally`: delete the VM, mark the row `destroyed` with `destroyed_at`, delete the bucket object, record usage.

### Builds that need the server's database (decided: no access)

The build machine never reaches the customer's server or its database. The `.env.node` it receives still points at the server's `localhost`, so a build that queries the database (Next.js static generation reading data, or a build command running `prisma migrate deploy` or a seed) fails there.

When a boosted install or build fails and its output shows a refused or failed connection to a localhost/127.0.0.1 database or Redis port (ECONNREFUSED on a known port, Prisma P1001, "connect ECONNREFUSED 127.0.0.1"), the failure says: "This build connects to your server's database, which the build machine can't reach. Move migrations and seeds to Post-deploy commands, or turn Build boost off for this app." It's `build_failed` (charged; the machine did the customer's work). `prisma generate` needs no database and works. A tunnel is a possible later addition, not v1.

### Shipping the build

Ship the whole built release (minus `.git` and `.env`) as one archive. It works for every Node type without asking the customer to change their config, and `activate-node` needs no change. Native modules (sharp, Prisma engines, bcrypt) were compiled on the same OS release and CPU architecture, so they run on the server.

Archives can be large (300 MB–1 GB for a Next.js monorepo). Going through object storage means the build machine never needs SSH access to the customer's server, the server only makes an outbound HTTPS request (works behind any firewall), and the panel doesn't relay the bytes.

Platform bucket: a new set of platform settings (S3-compatible endpoint, region, bucket, key, secret), reusing the signing in `Backups\Services\S3Client` (it needs a `presign` method). Cloudflare R2 is the recommendation (no egress fees). Bucket lifecycle: delete objects after 1 day as a backstop. Boost is unavailable until the bucket is configured, and admin Settings says so.

Phase 2: when `next.config` already has `output: 'standalone'`, ship only `.next/standalone` + `.next/static` + `public` and start with `node server.js`. Much smaller, but a second activation path.

### Cleanup and reaping

- The `finally` delete is the main path. A `ProviderServerNotFound` on delete counts as deleted.
- `ReapBuildMachines` job, every 5 minutes: any `build_machines` row not `destroyed` and older than 50 minutes (45-minute cap + slack), or whose deployment is finished, gets deleted at the provider and marked `destroyed` (`reaped = true`).
- A provider-side sweep in the same job lists servers labelled `upentra=build-boost` on the platform account and deletes any older than 60 minutes that have no live row. This needs one new method on `CloudProvider`: `listByLabel(string $key, string $value): Collection<ProviderServer>` (DigitalOcean tags and Hetzner label selectors both support it; Fake implements it in memory).
- Reaped machines are billed to their deployment's team only up to the 45-minute cap; anything beyond that is ours.
- Admin sees a "Build machines" list (live, last 24 h, reaped count) so leaks are visible.

### Billing

- New `UsageRecord::BUILD_BOOST` kind; one record per boosted deploy, `quantity` = minutes, `amount` = minutes × price per minute in units of $0.00001, `hour_at` = the hour the machine was deleted, `ulid` used as the Stripe idempotency identifier as today.
- Free minutes: the team's plan's `build_boost_free_minutes` minus boost minutes already used this calendar month (UTC) are subtracted before pricing.
- `ReportUsage` sends `BUILD_BOOST` records as well as `MANAGED_HOUR` (same meter, same units), so no new Stripe price is needed. Prerequisite: production's `STRIPE_USAGE_PRICE` must be fixed, as the team already knows.
- When it's charged *(my call)*. `build_machines.outcome` records one of these, and billing follows it:
  - **Charged** (the machine did the customer's work): `succeeded`, `build_failed` (the install or build exited non-zero, including out-of-memory at 16 GB), `cancelled` (the user cancelled after the machine was ready), `timed_out` (45-minute cap).
  - **Free** (our side): `boot_failed` (never ready), `machine_lost` (SSH dropped or the machine died mid-build), `transfer_failed` (archive, upload, download, checksum or extraction failed, including a full disk on the server), `reaped` (the queue worker died and the reaper cleaned up).
- Limits *(my call)*:
  - At most 2 boost machines per team at once and 10 across the platform, both admin settings.
  - A deploy over a limit waits up to 10 minutes. Waiting is unbilled and shows "Waiting for a free build machine…". After that it fails, free, with "All build machines are busy".
  - A provider quota error is `boot_failed`.
- Free minutes without a subscription *(my call)*: a team with free minutes left may boost without the metered subscription. Once those minutes are used, boost is refused before a machine starts until the team subscribes. Records over the allowance always belong to a subscribed team, so `ReportUsage`'s existing "hold until subscribed" path is not relied on.
- Billing page: a "Build boost" line (minutes, cost, free minutes left). Each deploy shows "Built on Boost 8 GB · 6 min · $0.06".

### Secrets

- Env values and the deploy key reach the machine only as files over SFTP (0600), never in a rendered script, command line or log line.
- Deploy output from the machine passes through a redactor that masks every env value of 8+ characters from the app's environment. Builder: check whether the server-side output already does this; if not, apply the same redactor there too.
- The archive excludes `.env*` symlinks, `.git` and the key, and is verified before upload (fail if `.env.node` content appears).
- Bucket objects are private, URLs expire in 15 minutes, objects are deleted right after extraction.
- The machine is destroyed, not powered off. Its one-off SSH key is held only in the `build_machines` row (encrypted cast) and nulled on destroy.
- Build-time env (e.g. `NEXT_PUBLIC_*`) is present at build time, as it is on the server today.

### Free step 1: smarter swap (ships first, independent)

Today a deploy adds swap only when free memory is under 768 MB and there's no swap at all; a 2 GB server with ~1 GB free gets none. Change `RunDeployment::checkMemory` / `MemoryProbe::addSwap`:

- On a Node build (not rollback) on a server with under 4 GB RAM and less swap than RAM, grow swap to `min(RAM, 4 GB, 25 % of free disk)`, at most once per server per day.
- `vm.swappiness=10` so swap is only used when RAM runs out.
- The out-of-memory message mentions both Build boost and the build command advice.

This costs nothing, fixes many borderline builds, and is a separate commit that can ship before boost.

### Phase 2: build caches (not v1)

Store the package manager cache (pnpm store / npm cache) and `.next/cache` in the platform bucket, keyed by app + lockfile hash, downloaded before install and uploaded after build. Saves 1–3 minutes (= money) per boosted build. Needs per-team cache size limits and eviction.

## UI summary

- App Settings → Build: "Build boost: Off / 8 GB ($0.01/min) / 16 GB ($0.02/min)", with "Builds on a temporary machine and ships the result to this server. Typical Next.js build: 4–8 minutes." Disabled with a reason when the plan, subscription, server architecture, app type or platform setup doesn't allow it.
- Failed-for-memory deploy: "Retry with Build boost" button and "Always use Build boost" link.
- Deploy log/timeline: boost lines prefixed "Build machine:"; deploy row shows size, minutes and cost.
- Billing page: Build boost line.
- Admin Settings: Build boost (enable, provider, prices, bucket). Admin Plans: two new fields. Admin: Build machines list.

## Left to the builder

- How `SshService` targets a build machine (it takes a `Server` today): an interface or adapter for a host/port/user/key target is the expected shape.
- The continent map for regions.
- Exact cloud-init script, and the ready-marker polling.
- Migration names, enum/class names, where `BoostedBuildStage` lives within the pipeline (the factory picks it per deployment).
- Tests: Pest with `FakeProvider` and `FakeBillingGateway`; the boosted stage, reaper, billing record, free minutes, redaction and the retry button all need coverage.
