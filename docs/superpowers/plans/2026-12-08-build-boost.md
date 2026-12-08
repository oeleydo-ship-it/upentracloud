# Build Boost Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a Node app's install and build run on a temporary 8 GB or 16 GB machine on the platform's cloud account, ship the built release to the customer's server, destroy the machine, and bill the minutes on the existing usage meter. Ship smarter swap first.

**Architecture:** A new `app/Domains/BuildBoost` domain owns the machine lifecycle (`BuildMachine` model, `BuildMachines` service, its own SSH shell, region choice, eligibility, billing, reaper). `InstallStage` and `BuildStage` delegate to `BoostedBuild` when the deployment is boosted, so the timeline keeps its five stages. `RunDeployment` always calls `BoostedBuild::finish()` in a `finally`, which destroys the machine, records the outcome and bills it. Artifacts travel through a platform S3-compatible bucket using presigned URLs.

**Tech Stack:** Laravel 13, PHP 8.5, Pest, phpseclib (existing), Inertia v3 + React, Stripe meter via the existing `BillingGateway`.

**Spec:** `docs/superpowers/specs/2026-12-08-build-boost-design.md`

## Global Constraints

- Never touch `.env`. Commit only the explicit paths each task lists, on main. Don't push.
- Sizes: `8gb` = 4 vCPU / 8 GB (DigitalOcean `s-4vcpu-8gb`, Hetzner `cpx31`); `16gb` = 8 vCPU / 16 GB (`s-8vcpu-16gb`, `cpx41`). Contabo is never a boost provider.
- Default prices: $0.01 per minute (8 GB), $0.02 per minute (16 GB). Usage `amount` is in units of $0.00001 (`UsageRecord::UNITS_PER_DOLLAR`), so $0.01/min = 1000 units/min.
- Billing: minutes = ceil((destroyed_at − created_at) / 60 s), minimum 1, capped at 45.
- Machine-time cap 45 minutes; ready wait 4 minutes; limit wait 10 minutes; presigned URLs expire in 15 minutes; reaper runs every 5 minutes, reaps rows older than 50 minutes and provider servers labelled `upentra=build-boost` older than 60 minutes with no live row.
- Limits: 2 machines per team, 10 platform-wide (admin settings).
- Charged outcomes: `succeeded`, `build_failed`, `cancelled`, `timed_out`. Free: `boot_failed`, `machine_lost`, `transfer_failed`, `reaped`.
- Labels on every machine: `upentra=build-boost`, `upentra-build=<build_machines.ulid>`.
- Supported: app types where `AppType::usesNode()` is true, x86-64 servers. Not Laravel, Docker or templates, not ARM.
- Secrets reach the machine only as SFTP-uploaded files with mode 0600. The archive excludes `.git`, `.env*` and the deploy key.
- Copy that the spec fixes (use verbatim):
  - "Starting an {8 GB|16 GB} build machine ({Provider}, {region}) at ${price} per minute."
  - "Waiting for a free build machine…"
  - "All build machines are busy. Nothing was charged. Deploy again in a few minutes."
  - "The build took more than 45 minutes on the boost machine."
  - "This build connects to your server's database, which the build machine can't reach. Move migrations and seeds to Post-deploy commands, or turn Build boost off for this app."
  - "Build boost isn't available for ARM servers yet."
  - "Not included in your plan"
- Archives use `tar -czf` (gzip), not zstd: zstd isn't guaranteed on customer servers. This is a deliberate deviation from the spec's wording.

## Review Focus

1. **A queue worker killed mid-build.** The `finally` never runs. The reaper must delete the machine, mark it `reaped`, and bill nothing. The test goes in Task 10.
2. **An env value split across two output chunks.** The redactor must still mask it. That means line buffering, tested in Task 8.
3. **A cancel while the machine is building.** The deploy ends as cancelled, the machine is destroyed and the minutes are charged. Today a cancel only takes effect between stages, so it lands at the Install→Build boundary. Tested in Task 9.
4. **A server whose detect output lacks the new facts (old script cached, odd distro).** Treat it as "unknown": boost is refused with a clear reason, not a crash. Tested in Task 4.
5. **Retrying at 16 GB after 16 GB already failed.** There's no bigger size, so the failure panel offers no boost retry and shows the "Even 16 GB wasn't enough" text. Tested in Task 11.

---

### Task 1: Smarter swap before Node builds (free step 1)

**Files:**
- Modify: `app/Domains/Deployments/Jobs/RunDeployment.php` (`checkMemory`)
- Modify: the `MemoryProbe` class (find with `grep -rn "class MemoryProbe" app`): `addSwap` and `read`
- Modify: the out-of-memory help in `app/Domains/Deployments/Pipeline/Stages/BuildStage.php` (`OUT_OF_MEMORY_HELP`)
- Test: `tests/Feature/Deployments/RunDeploymentTest.php`

**Interfaces:**
- Produces: `MemoryProbe::growSwap(Server $server, int $ramMb, int $swapMb, int $freeDiskMb): bool`, plus `read()`'s array gaining `ramTotal`, `swapTotal` (already there) and `diskFreeMb` keys.

- [ ] **Step 1: Write failing tests** in `RunDeploymentTest.php`:
  - `it('grows swap to RAM size before a node build on a 2 GB server with no swap')`. Fake the memory probe output with RAM 2048, swap 0, free 1100 and disk free 20000. Assert the SSH fake ran a script containing `fallocate -l 2048M` and `vm.swappiness=10`.
  - `it('caps grown swap at 25% of free disk')`: RAM 2048, disk free 4000. Assert `fallocate -l 1000M`.
  - `it('does not grow swap on a 4 GB server')`: RAM 4096. Assert no `fallocate`.
  - `it('grows swap at most once a day per server')`: two deploys. Assert one `fallocate`. Use a cache key `swap-grown:{server_id}` with a 24 h TTL.
  - `it('does not grow swap for a rollback')`.
- [ ] **Step 2: Run them** with `php artisan test --filter=RunDeploymentTest`. Expected: the 5 new tests FAIL.
- [ ] **Step 3: Implement.** In `checkMemory`, for a non-rollback deploy where the app type `usesNode()`, `ramTotal < 4096` and `swapTotal < ramTotal`, call `growSwap` with target `min(ramTotal, 4096, intdiv(diskFreeMb, 4))`. Do this only when the target exceeds `swapTotal` and the daily cache key is absent. `growSwap` creates or extends `/swapfile` (`swapoff` if it already exists, then `fallocate`, `chmod 600`, `mkswap`, `swapon`), makes sure `/etc/fstab` has the entry, and sets `sysctl vm.swappiness=10` (persisted in `/etc/sysctl.d/99-upentra-swap.conf`). Keep the existing small-server path for the other cases.
- [ ] **Step 4: Change `OUT_OF_MEMORY_HELP`** to end with " Or turn on Build boost in the app's Settings to build on a temporary larger machine." Update any test that asserts the old text.
- [ ] **Step 5: Run** `php artisan test --filter="RunDeploymentTest|NodeBuildTest"`. Expected: PASS.
- [ ] **Step 6: Commit** the files listed, with the message `feat(deploys): grow swap to match RAM before Node builds on small servers`.

### Task 2: Schema, enums, settings and the BuildMachine model

**Files:**
- Create migration `database/migrations/2026_12_09_100000_add_build_boost.php`:
  - `plans`: `build_boost` (bool, default false) and `build_boost_free_minutes` (unsigned int, default 0);
  - `applications`: `build_boost` (nullable string 8);
  - `deployments`: `build_boost` (nullable string 8);
  - `servers`: `os_version` (nullable string 16) and `arch` (nullable string 16);
  - new table `build_machines`: `id`, `ulid` (unique), `team_id`, `deployment_id` (nullable, null on delete), `provider_type`, `provider_account_id`, `provider_server_id` (nullable), `region`, `size`, `status`, `outcome` (nullable), `ipv4` (nullable), `private_key` (text, nullable), `host_key_fingerprint` (nullable), `price_units_per_minute` (unsigned int), `artifact_key` (nullable), `ready_at`, `destroyed_at`, `billed_at` (nullable timestamps), `reaped` (bool), timestamps. Indexes on `(status)` and `(team_id, status)`.
- Create `app/Domains/BuildBoost/Enums/BoostSize.php`, `BuildMachineStatus.php` and `BuildMachineOutcome.php`.
- Create `app/Domains/BuildBoost/Models/BuildMachine.php`.
- Modify `app/Domains/Platform/Enums/PlatformSettingKey.php`, plus the casts and fillables on `Plan`, `Application`, `Deployment` and `Server`.
- Test: `tests/Unit/BuildBoost/BoostSizeTest.php`, `tests/Feature/BuildBoost/BuildMachineModelTest.php`.

**Interfaces (Produces):**
- `enum BoostSize: string { case Gb8 = '8gb'; case Gb16 = '16gb'; }` with:
  - `label(): string` ("8 GB" / "16 GB");
  - `providerSize(ProviderType $type): string` (throws `InvalidArgumentException` for Contabo);
  - `priceSetting(): PlatformSettingKey`;
  - `bigger(): ?self` (8→16, 16→null).
- `enum BuildMachineStatus: string { Waiting='waiting'; Creating='creating'; Ready='ready'; Destroyed='destroyed'; }`
- `enum BuildMachineOutcome: string`: cases `Succeeded`, `BuildFailed`, `Cancelled`, `TimedOut`, `BootFailed`, `MachineLost`, `TransferFailed`, `Reaped`, with snake_case values, plus `charged(): bool`.
- `BuildMachine` model: team-scoped like other models. Casts: `size` BoostSize, `status`, `outcome`, `provider_type` ProviderType, `private_key` `encrypted`, `reaped` bool, timestamps. Relations: `deployment()`, `team()`, `providerAccount()`. Scope `live()` means `status != destroyed`. `minutesUsed(): int` follows the Global Constraints rule, using `destroyed_at ?? now()`.
- `PlatformSettingKey` cases:
  - `BuildBoostEnabled = 'build_boost.enabled'`
  - `BuildBoostProvider = 'build_boost.provider'`
  - `BuildBoostPrice8gb = 'build_boost.price_8gb'`
  - `BuildBoostPrice16gb = 'build_boost.price_16gb'`
  - `BuildBoostTeamLimit = 'build_boost.team_limit'`
  - `BuildBoostPlatformLimit = 'build_boost.platform_limit'`
  - `BuildBoostBucketEndpoint = 'build_boost.bucket.endpoint'`
  - `BuildBoostBucketRegion = 'build_boost.bucket.region'`
  - `BuildBoostBucketName = 'build_boost.bucket.name'`
  - `BuildBoostBucketKey = 'build_boost.bucket.key'`
  - `BuildBoostBucketSecret = 'build_boost.bucket.secret'`

  Store the secret and key the way `StripeSecret` is stored (encrypted). Defaults: prices `"0.01"` and `"0.02"` (dollars, as strings), limits 2 and 10, provider `digitalocean`, enabled false.
- `Application::$build_boost` and `Deployment::$build_boost` cast to `?BoostSize`.

- [ ] **Step 1: Write failing tests:**
  - `BoostSize::Gb8->providerSize(ProviderType::DigitalOcean) === 's-4vcpu-8gb'`, and Hetzner gives `cpx31`.
  - `Gb16` gives `s-8vcpu-16gb` and `cpx41`.
  - Contabo throws.
  - `Gb8->bigger() === Gb16` and `Gb16->bigger() === null`.
  - Outcome `charged()` is true for exactly succeeded, build_failed, cancelled and timed_out.
  - `minutesUsed()` is 1 for 10 s, 5 for 241 s and 45 for 3 h.
  - `private_key` is encrypted at rest: the raw DB value isn't the plaintext.
- [ ] **Step 2: Run** `php artisan test --filter=BuildBoost`. Expected: FAIL.
- [ ] **Step 3: Implement** the migration, enums, model, setting keys and casts.
- [ ] **Step 4: Run** `php artisan migrate` and `php artisan test --filter="BuildBoost|BillingSchemaTest|PlanFeaturesTest"`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): schema, enums, settings and build machine model`.

### Task 3: Provider `listByLabel`

**Files:**
- Modify `app/Domains/Providers/Contracts/CloudProvider.php` and the drivers `DigitalOceanProvider.php`, `HetznerProvider.php`, `ContaboProvider.php` and `FakeProvider.php` in `app/Domains/Providers/Drivers/`.
- Test: `tests/Unit/Providers/ListByLabelTest.php` (HTTP-faked like the existing driver tests in `tests/Unit/Providers`).

**Interfaces (Produces):** `CloudProvider::listByLabel(string $key, string $value): Collection<int, ProviderServer>`. `ProviderServer` must expose a creation time. Add `?CarbonImmutable $createdAt` if it's missing, and fill it from DigitalOcean `created_at` and Hetzner `created`.

- [ ] **Step 1: Write failing tests:**
  - DigitalOcean calls `GET /v2/droplets?tag_name=upentra-build-boost`, mapping the label to a tag the same way `findByLabel` already does, and returns 2 servers with `createdAt`.
  - Hetzner calls `GET /v1/servers?label_selector=upentra==build-boost`.
  - Contabo returns an empty collection.
  - Fake returns the servers created with that label.
- [ ] **Step 2: Run** `php artisan test --filter=ListByLabelTest`. Expected: FAIL.
- [ ] **Step 3: Implement** in each driver, following the driver's own pagination helper.
- [ ] **Step 4: Run** `php artisan test tests/Unit/Providers`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(providers): list servers by label`.

### Task 4: Server facts from the detect step

**Files:**
- Modify `resources/scripts/deploy/detect.sh.blade.php`, `app/Domains/Deployments/Pipeline/Stages/CloneStage.php` and `app/Domains/Deployments/Pipeline/DeploymentContext.php`.
- Test: `tests/Feature/Deployments/NodeBuildTest.php`.

**Interfaces (Produces):**
- On `DeploymentContext`: `public ?int $serverNodeMajor = null;` and `public array $packageManagerVersions = [];` (`['pnpm' => '9.12.0', ...]`, keeping only those present).
- On `Server`: `os_version` (for example `24.04`) and `arch` (`x86_64` or `aarch64`), saved by `CloneStage` when they change.

- [ ] **Step 1: Write failing tests:**
  - The detect output carries `::osversion:: 24.04`, `::arch:: x86_64`, `::servernode:: 22`, and `::pm:: <base64 of "pnpm 9.12.0\nyarn 1.22.22">`. After the clone, `server->os_version === '24.04'`, `arch === 'x86_64'`, `context->serverNodeMajor === 22` and the versions are parsed.
  - Detect output without those markers leaves the fields null or empty, and the deploy still succeeds.
- [ ] **Step 2: Run** `php artisan test --filter=NodeBuildTest`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement.** The script reads `. /etc/os-release; echo "::osversion:: $VERSION_ID"`, `uname -m`, `node -v` (major only, through the system Node rather than `use-node`), and `pnpm -v`, `yarn -v`, `bun -v`, each guarded with `command -v`. `CloneStage::detect` parses the markers with `DeploymentContext::marker`.
- [ ] **Step 4: Run** `php artisan test tests/Feature/Deployments`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(deploys): record server OS, CPU, Node and package manager versions on clone`.

### Task 5: Platform artifact bucket (presigned URLs)

**Files:**
- Modify `app/Domains/Backups/Services/S3Client.php`.
- Create `app/Domains/BuildBoost/Services/ArtifactStore.php`.
- Test: `tests/Unit/BuildBoost/ArtifactStoreTest.php`.

**Interfaces (Produces):**
- `S3Client::presign(BackupDestination $destination, string $method, string $key, int $seconds): string`: an AWS SigV4 query-string presigned URL, reusing the client's existing signing key derivation.
- `ArtifactStore::configured(): bool`, `putUrl(string $key): string`, `getUrl(string $key): string` (both 900 s), `delete(string $key): void`, and `keyFor(BuildMachine $m): string`, which returns `build-boost/{team_ulid}/{machine_ulid}.tar.gz`. It builds an unsaved `BackupDestination` from the `BuildBoostBucket*` settings.

- [ ] **Step 1: Write failing tests:**
  - The presigned URL contains `X-Amz-Algorithm=AWS4-HMAC-SHA256`, `X-Amz-Expires=900` and `X-Amz-SignedHeaders=host`, and matches a fixed known-good signature for frozen time, credentials and key. Compute the expected value once from the AWS SigV4 example procedure and hard-code it.
  - `configured()` is false when any bucket setting is empty.
  - `delete` sends a DELETE to the key (`Http::fake`).
- [ ] **Step 2: Run** `php artisan test --filter=ArtifactStoreTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test --filter="ArtifactStoreTest|Backups"`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): platform artifact bucket with presigned URLs`.

### Task 6: Eligibility and region

**Files:**
- Create `app/Domains/BuildBoost/Services/BoostEligibility.php` and `app/Domains/BuildBoost/Services/BoostRegion.php`.
- Test: `tests/Feature/BuildBoost/BoostEligibilityTest.php` and `tests/Unit/BuildBoost/BoostRegionTest.php`.

**Interfaces (Produces):**
- `BoostEligibility::reason(Application $app, BoostSize $size): ?string`. It returns null when boost may run, otherwise the first reason that applies, in this order:
  1. "Build boost isn't available right now.": the platform switch is off, or the bucket isn't configured, or there's no platform account for the boost provider.
  2. "Not included in your plan"
  3. "Build boost only builds Node apps.": the app's detected or chosen type isn't `usesNode()`.
  4. "Build boost isn't available for ARM servers yet."
  5. "Build boost needs the server's OS version. Deploy once without it first.": `os_version` or `arch` is null.
  6. "You've used this month's free Build boost minutes. Subscribe to keep using it.": no valid subscription carrying the metered price (`BillingGateway::hasMeteredUsage` or its equivalent, so find the existing check used by `StartCheckout`), and the free minutes left are 0.
- `BoostEligibility::freeMinutesLeft(Team $team): int` is the plan's free minutes minus the sum of `quantity` over `BUILD_BOOST` usage records in the current period, never below 0.
- `BoostRegion::for(Server $server, ProviderType $boost): string`. Use the server's `region` when `server->provider_type === $boost`. Otherwise use a constant continent map: DigitalOcean `nyc3`/`sfo3`/`ams3`/`fra1`/`lon1`/`sgp1`/`syd1`/`blr1`/`tor1`, Hetzner `nbg1`/`fsn1`/`hel1`/`ash`/`hil`/`sin`. Pick the boost provider's region on the server's continent, worked out from the server's provider region slug. Fall back to `DefaultManagedRegion` when that setting applies to the boost provider, then to the provider's first available region.

- [ ] **Step 1: Write failing tests**, one per reason above, each asserting the exact copy, plus:
  - an eligible app returns null;
  - a team with 30 free minutes, 25 used and no subscription is eligible, then with 30 used isn't;
  - a DigitalOcean server in `fra1` gives `fra1`;
  - a Hetzner server in `fsn1` with DigitalOcean boost gives `fra1` or `ams3` (whichever the map sets for Europe);
  - a BYO server with no region falls back to the default.
- [ ] **Step 2: Run** `php artisan test --filter="BoostEligibility|BoostRegion"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the same filter.** Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): eligibility rules and region choice`.

### Task 7: Build machine SSH shell

**Files:**
- Create `app/Domains/BuildBoost/Contracts/BuildMachineShell.php`, `app/Domains/BuildBoost/Services/PhpseclibBuildMachineShell.php`, `app/Domains/BuildBoost/Testing/FakeBuildMachineShell.php` and `app/Domains/BuildBoost/Exceptions/BuildMachineLost.php`.
- Register the binding in a new `app/Domains/BuildBoost/BuildBoostServiceProvider.php`, added to `bootstrap/providers.php`.
- Test: `tests/Unit/BuildBoost/FakeBuildMachineShellTest.php`, plus one integration-style test in `tests/Integration` only if that folder already has SSH tests to copy.

**Interfaces (Produces):**
- `interface BuildMachineShell`:
  - `runScript(BuildMachine $m, string $script, ?callable $onOutput, int $timeout): CommandResult`
  - `upload(BuildMachine $m, string $contents, string $path, int $mode = 0600): void`
  - `isReady(BuildMachine $m): bool`, which is true when `test -f /var/lib/upentra-build-ready` succeeds; connection errors return false.
- `final class BuildMachineLost extends DeploymentFailed` with the default message "Lost the connection to the build machine. Nothing was charged for it. Deploy again."
- The phpseclib version logs in as root with `$m->private_key`. It trusts the first host key and stores `host_key_fingerprint` on the row with `KeyGenerator::fingerprint`, rejecting a later mismatch. It wraps every connection or transport failure in `BuildMachineLost`, and doesn't take the `ssh:script:{serverId}` lock.
- The fake mirrors `FakeSshService`: `install()`, `respondTo(pattern, CommandResult)`, `failScriptsMatching`, `loseConnection()`, `assertRanScriptContaining`, `uploads()`, and a `ready` flag.

- [ ] **Step 1: Write failing tests** for the fake: scripted responses, `loseConnection()` makes `runScript` throw `BuildMachineLost`, and uploads are recorded with their mode.
- [ ] **Step 2: Run** `php artisan test --filter=FakeBuildMachineShellTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the contract, exception, fake and phpseclib shell. Extract nothing from `PhpseclibSshService`, whose connect logic is tied to `Server`. Copy only the 20-line connect and login sequence.
- [ ] **Step 4: Run the same filter.** Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): SSH shell for build machines`.

### Task 8: Machine lifecycle and secret redaction

**Files:**
- Create `app/Domains/BuildBoost/Services/BuildMachines.php`, `resources/scripts/build-machine/cloud-init.sh.blade.php` and `app/Domains/Deployments/Support/SecretRedactor.php`.
- Modify `app/Domains/Deployments/Pipeline/DeploymentContext.php` (redactor and line buffering) and `app/Domains/Deployments/Pipeline/StageRunner.php` (flush at stage end).
- Test: `tests/Feature/BuildBoost/BuildMachinesTest.php` and `tests/Unit/Deployments/SecretRedactorTest.php`.

**Interfaces:**
- Consumes `BoostSize`, `BuildMachine`, `BoostRegion`, `BuildMachineShell`, `CloudProvider::createServer`/`deleteServer`, `ProviderAccountRepository::platformFor` and `KeyGenerator`.
- Produces:
  - `BuildMachines::acquire(DeploymentContext $c, BoostSize $size): BuildMachine` waits for a slot, creates, waits until ready and returns a `Ready` row. It throws `DeploymentFailed` with the "All build machines are busy…" copy after 10 minutes. When boot fails it sets outcome `BootFailed` and throws `DeploymentFailed("The build machine didn't start. Nothing was charged. Deploy again.")`.
  - `BuildMachines::destroy(BuildMachine $m): void` is idempotent: `ProviderServerNotFound` counts as deleted. It sets `destroyed_at` and `status` and nulls `private_key`.
  - `SecretRedactor::for(Application $app): self` and `redact(string $text): string` replace each env value of 8 or more characters with `••••••`, longest values first.
  - `DeploymentContext::useRedactor(SecretRedactor $r): void` and `DeploymentContext::flushOutput(): void`. When a redactor is set, `output()` buffers up to the last newline and redacts complete lines only.

- [ ] **Step 1: Write failing tests:**
  - `acquire` creates the provider server with size `s-4vcpu-8gb`, labels `upentra=build-boost` and `upentra-build=<ulid>`, the chosen region and the Ubuntu image matching `server->os_version`. It writes the start line, using the exact copy, to the context output, and returns a Ready row with `ready_at` set.
  - With 2 live machines for the team (team limit 2), `acquire` writes "Waiting for a free build machine…", polls with `Sleep::fake()`, and succeeds once one is destroyed.
  - With the limit still reached after 10 minutes, it throws the busy copy and leaves no row in `creating`.
  - When the provider throws on create, the outcome is `boot_failed` and the busy-or-boot copy is thrown.
  - When `isReady` stays false for 4 minutes, the server is deleted at the provider and the outcome is `boot_failed`.
  - `destroy` is safe to call twice and treats `ProviderServerNotFound` as done.
  - Redactor: an env value `s3cr3t-value-123` is masked, while a 5-character value isn't.
  - A value split across two `output()` calls (`"...s3cr3t-va"` then `"lue-123\n"`) is masked once the line completes.
  - `flushOutput` emits the remainder, redacted.
- [ ] **Step 2: Run** `php artisan test --filter="BuildMachinesTest|SecretRedactorTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - `cloud-init.sh` installs `git curl ca-certificates build-essential python3`. It installs Node `{{ $nodeMajor }}` from NodeSource (the server's major, else 22), runs `corepack enable`, adds the panel's one-off public key to `/root/.ssh/authorized_keys`, and finally `touch /var/lib/upentra-build-ready`.
  - Provider images: `ubuntu-24-04-x64` / `ubuntu-24.04` (22.04 equivalents when `os_version` is `22.04`).
  - Generate the key pair with `KeyGenerator`, the same way server keys are made.
  - Snapshot the price into `price_units_per_minute` from the setting: dollars × 100000.
  - `StageRunner` calls `$context->flushOutput()` in its success and failure paths.
  - `RunDeployment::prepare` sets the redactor for every deploy. This redacts the server's own deploy output too, which the spec allows ("apply the same redactor there too").
- [ ] **Step 4: Run** `php artisan test --filter="BuildMachinesTest|SecretRedactorTest|StageRunnerTest|RunDeploymentTest"`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): create, wait for and destroy build machines; redact env values in deploy output`.

### Task 9: Boosted install, build and ship inside the pipeline

**Files:**
- Create `app/Domains/BuildBoost/Services/BoostedBuild.php`, `resources/scripts/build-machine/prepare.sh.blade.php` (clone at a commit with the uploaded key), `resources/scripts/build-machine/pack.sh.blade.php` and `resources/scripts/deploy/unpack-boost.sh.blade.php`.
- Modify `InstallStage.php`, `BuildStage.php`, `DeploymentContext.php` (`?BoostSize $boost`, `?BuildMachine $buildMachine`; `for()` reads `deployment->build_boost`), `app/Domains/Deployments/Jobs/RunDeployment.php` (call `finish` in a `finally` around the stage loop), and `app/Domains/Deployments/Actions/QueueDeployment.php` (new `?BoostSize $boost = null` parameter; the deployment's `build_boost` = `$boost ?? $app->build_boost`, and null for rollbacks).
- Test: `tests/Feature/BuildBoost/BoostedDeployTest.php`.

**Interfaces:**
- Consumes everything from Tasks 2 to 8.
- Produces:
  - `BoostedBuild::applies(DeploymentContext $c): bool`: `$c->boost !== null`, not a rollback, and `$c->type->usesNode()`.
  - `BoostedBuild::install(DeploymentContext $c): void` checks `BoostEligibility::reason` and throws `DeploymentFailed` with that reason when it isn't null, so it's never silently skipped. It then runs `acquire`, uploads `.env.node` and the deploy key (mode 0600), runs `prepare.sh` (clone at `deployment->commit_sha` and symlink `.env` to the uploaded env file; when `package.json` has no `packageManager` field and `$c->packageManagerVersions` has the app's manager, `corepack prepare <pm>@<version> --activate`, or for bun the official installer pinned to that version), and runs `deploy.install-node` with the remaining time out of 45 minutes as the timeout.
  - `BoostedBuild::build(DeploymentContext $c): void` runs `deploy.build-node`, then `pack.sh`. That removes the `.env` symlink, `.git` and the key, refuses to continue if any file contains the first 32 characters of the env file (grep -rF on the env's longest value), runs `tar -czf`, computes `sha256sum`, PUTs to `putUrl`, and prints `::sha256::`. Then `unpack-boost.sh` on the server, with `getUrl` and the sha, empties the release folder (the server's clone), extracts, verifies, and re-links `.env` to `shared/.env.node`.
  - `BoostedBuild::finish(DeploymentContext $c, ?Throwable $e): void`: when `$c->buildMachine` is null, it returns. When the outcome isn't set yet, `DeploymentCancelled` → `Cancelled`, `BuildMachineLost` → `MachineLost`, and anything else → `MachineLost`. It then calls `destroy` and `ArtifactStore::delete`, and records billing (Task 10) inside a try/catch that reports and never throws.
- Outcome rules in `install`/`build`:
  - A script exit code other than 0 means `BuildFailed`. An out-of-memory exit message appends "Even 16 GB wasn't enough. Try a Build command that builds one package at a time." on 16 GB, or "Try Build boost 16 GB." on 8 GB.
  - A timeout means `TimedOut`, with the exact 45-minute copy.
  - A pack, upload, download, checksum or extract failure means `TransferFailed`, with "Couldn't move the build to your server. Nothing was charged. Deploy again."
  - Success after unpack means `Succeeded`.
  - A failed output that matches `/ECONNREFUSED (127\.0\.0\.1|::1|localhost):(3306|5432|6379|27017)|\bP1001\b|Can't reach database server at `?(localhost|127\.0\.0\.1)/i` gets the database copy instead of the generic failure, and the outcome is still `BuildFailed`.
- Stage changes: `InstallStage::run` and `BuildStage::run` begin with `if (app(BoostedBuild::class)->applies($context)) { …install/build…; return; }`.

- [ ] **Step 1: Write failing tests**, using `FakeProvider`, `FakeSshService`, `FakeBuildMachineShell` and `Http::fake` for the bucket:
  - `it('builds a boosted node app on a build machine and ships it')`. The machine shell ran `install-node` and `build-node`. The server ran `unpack-boost` and never `install-node`. The deployment completed. The machine is `destroyed` with outcome `succeeded`. The provider server was deleted. The artifact DELETE was sent.
  - `it('uploads env and deploy key as 0600 files and never puts them in a script')`. Assert the uploads have mode 0600, and that no script the fake ran contains the env value or the private key.
  - `it('destroys the machine when the build fails and marks build_failed')`.
  - `it('says the build needs the server database on ECONNREFUSED 127.0.0.1:5432')`, using the exact copy.
  - `it('marks transfer_failed when the checksum differs')`.
  - `it('marks machine_lost when the build machine connection drops')`, using `loseConnection()`. The failure reason is the `BuildMachineLost` message, not "Lost the connection to the server".
  - `it('marks cancelled when cancel is requested during install')`. Set `cancel_requested_at` while install runs; the deploy ends cancelled, the machine is destroyed, and the outcome is `cancelled`.
  - `it('fails with the eligibility reason instead of building on the server')`, for an ARM server with boost on.
  - `it('does not boost a rollback')`.
  - `it('pins the server pnpm version on the machine when package.json has no packageManager')`: the script contains `corepack prepare pnpm@9.12.0 --activate`.
  - `it('queues a deploy with the app setting unless a size is passed')`, covering `QueueDeployment`.
- [ ] **Step 2: Run** `php artisan test --filter=BoostedDeployTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test tests/Feature/Deployments tests/Feature/BuildBoost`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): run install and build on a build machine and ship the release`.

### Task 10: Billing and the reaper

**Files:**
- Create `app/Domains/BuildBoost/Services/BuildBoostBilling.php` and `app/Domains/BuildBoost/Jobs/ReapBuildMachines.php`.
- Modify `app/Domains/Billing/Models/UsageRecord.php` (`BUILD_BOOST = 'build_boost'`), `app/Domains/Billing/Jobs/ReportUsage.php` (`whereIn('kind', [MANAGED_HOUR, BUILD_BOOST])`), `app/Domains/Billing/Services/UsageMeter.php` (adds `boostMinutes`, `boost` dollars and `boostFreeLeft`), and `routes/console.php` (schedule the reaper every five minutes, `withoutOverlapping`).
- Test: `tests/Feature/BuildBoost/BuildBoostBillingTest.php`, `tests/Feature/BuildBoost/ReapBuildMachinesTest.php` and `tests/Feature/Billing/UsageTest.php`.

**Interfaces (Produces):**
- `BuildBoostBilling::record(BuildMachine $m): ?UsageRecord` returns null and only stamps `billed_at` when the outcome isn't charged or `billed_at` is already set.
- Otherwise it creates one record in a transaction that also sets `billed_at`:
  - `kind` BUILD_BOOST, `team_id`, `period` = the `destroyed_at` month;
  - `hour_at` = `destroyed_at` truncated to the hour;
  - `quantity` = `minutesUsed()`;
  - `amount` = max(0, minutes − free minutes left before this record) × `price_units_per_minute`.

**`ReapBuildMachines::handle()`:**
- (a) Live rows older than 50 minutes, or whose deployment is no longer running (status is final): `destroy`, then set `reaped = true` and outcome `Reaped` if it was unset. Call `record`, which bills nothing for `Reaped`.
- (b) For each provider used by boost, `listByLabel('upentra', 'build-boost')` on its platform account. Delete servers whose `createdAt` is more than 60 minutes ago and whose `upentra-build` label has no live row. Log each one with `Log::warning`.

- [ ] **Step 1: Write failing tests:**
  - 6 minutes at 1000 units, with no free minutes, gives `amount` 6000 and `quantity` 6.
  - 30 free minutes with 28 used, then 6 minutes, gives `amount` 4 × 1000.
  - `record` twice creates one record.
  - `boot_failed` gives no record, but `billed_at` is set.
  - `ReportUsage` sends a BUILD_BOOST record with its ULID to the fake gateway.
  - The usage meter shows `boostMinutes`.
  - Reaper: a Ready row 55 minutes old (a worker killed mid-build) is deleted at the provider, `reaped` is true and nothing is billed.
  - A Ready row 10 minutes old with a running deployment is untouched.
  - An orphan provider server labelled build-boost, 70 minutes old with no row, is deleted; a 20-minute-old orphan isn't.
- [ ] **Step 2: Run** `php artisan test --filter="BuildBoostBilling|ReapBuildMachines|UsageTest"`. Expected: FAIL.
- [ ] **Step 3: Implement**, and wire `BoostedBuild::finish` to `BuildBoostBilling::record`.
- [ ] **Step 4: Run** `php artisan test tests/Feature/BuildBoost tests/Feature/Billing`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): bill minutes on the usage meter and reap leftover machines`.

### Task 11: Customer UI (setting, retry, deploy info, billing line)

**Files:**
- Modify `app/Http/Controllers/Apps/AppController.php`: validate `build_boost` as `nullable|in:8gb,16gb`, and pass `buildBoost` (setting, prices, eligibility reason per size, `freeMinutesLeft`) to the page.
- Modify the redeploy action in the controller that handles the `apps.deployments.redeploy` route, adding an optional `boost` input (`in:8gb,16gb`). If `BoostEligibility::reason` is not null, return a validation error with that reason. Pass the size to `QueueDeployment`.
- Modify the deployment presenter or props used by the app page and the deployment page: add `buildBoost` (`size`, `minutes`, `cost`, `outcome`) from the deployment's `BuildMachine`, plus `boostRetry`. `boostRetry` is `{ size: '8gb'|'16gb', estimate: '$0.05' }`, or null. It's set when the deployment failed, its failure reason contains `DeploymentContext::OUT_OF_MEMORY`, the type `usesNode()`, and the next size exists: 8 GB when the deploy wasn't boosted, `bigger()` when it was. The estimate is 5 × the price.
- Modify `resources/js/pages/apps/show.tsx`: a Build boost select next to Build Command, a retry button and an "Always use Build boost for this app" link on failed deploys, and a "Built on Boost 8 GB · 6 min · $0.06" line on deploy rows.
- Modify the billing page component that renders `UsageMeter` values: add a Build boost line.
- Test: `tests/Feature/BuildBoost/BuildBoostUiTest.php`.

- [ ] **Step 1: Write failing tests:**
  - Saving `build_boost=16gb` persists it, and `build_boost=32gb` is rejected.
  - The app page props include the prices `0.01` and `0.02`, and the reason "Not included in your plan" for a plan without boost.
  - Redeploy with `boost=8gb` queues a deployment with `build_boost=8gb`, while the app setting stays null.
  - Redeploy with `boost=8gb` on an ARM server returns the ARM copy as an error.
  - `boostRetry` covers the cases from Review Focus 5:
    - out-of-memory and not boosted gives 8 GB with estimate `$0.05`;
    - out-of-memory on 8 GB gives 16 GB with `$0.10`;
    - out-of-memory on 16 GB gives null;
    - a non-memory failure gives null.
  - The billing page props include `boostMinutes`.
- [ ] **Step 2: Run** `php artisan test --filter=BuildBoostUiTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the backend, then the React UI. Follow the existing Build Command field's form pattern. The select options are "Off", "8 GB, $0.01/min" and "16 GB, $0.02/min", with the eligibility reason under a disabled option. The help text is "Builds on a temporary machine and ships the result to this server. Typical Next.js build: 4–8 minutes."
- [ ] **Step 4: Run** `php artisan test tests/Feature/BuildBoost` and `npm run build` (or the project's type check script). Expected: PASS and no type errors.
- [ ] **Step 5: Verify in the browser** through the dev server: the setting saves, and the retry button shows on a seeded failed out-of-memory deployment. Take a screenshot.
- [ ] **Step 6: Commit** with the message `feat(build-boost): app setting, retry on out-of-memory, deploy and billing display`.

### Task 12: Admin UI (settings, plans, build machines list)

**Files:**
- Modify `app/Http/Controllers/Admin/PlatformSettingsController.php` and `resources/js/pages/admin/settings.tsx`: a Build boost section with the enabled switch, the provider (DigitalOcean or Hetzner only), the two prices, the two limits, and the bucket's endpoint, region, name, key and secret. The secret is write-only, as `StripeSecret` is shown today. A "Test bucket" button PUTs and DELETEs a small object through `ArtifactStore`.
- Modify `app/Http/Controllers/Admin/PlanController.php` and `resources/js/pages/admin/plans.tsx` (the comparison table from 2b32e15): add the "Build boost" and "Free boost minutes" rows.
- Create `app/Http/Controllers/Admin/BuildMachineController.php` (index only), a route `admin.build-machines.index`, `resources/js/pages/admin/build-machines.tsx` and a nav entry. It lists live machines and the last 24 h, with team, app, size, provider, region, status, outcome, minutes and reaped, plus a reaped count for 24 h.
- Test: `tests/Feature/Admin/BuildBoostAdminTest.php`.

- [ ] **Step 1: Write failing tests:**
  - A super admin saves the settings; the secret is stored encrypted and not returned in props.
  - Provider `contabo` is rejected.
  - Plan update persists `build_boost` and `build_boost_free_minutes`.
  - The build machines page lists a live machine and the reaped count.
  - A non-admin gets 403.
- [ ] **Step 2: Run** `php artisan test --filter=BuildBoostAdminTest`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test tests/Feature/Admin` and the front-end build. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(build-boost): admin settings, plan fields and build machines list`.

### Task 13: Whole-feature check

- [ ] **Step 1: Run** `php artisan test` (the full suite) and the front-end build. Expected: everything passes.
- [ ] **Step 2: Run** `vendor/bin/pint --dirty` and the project's static analysis, if configured (`composer analyse` or `vendor/bin/phpstan`). Expected: clean.
- [ ] **Step 3: Note in the hand-over what tests can't prove.** Real DigitalOcean and Hetzner creates and deletes, a real R2 presigned PUT and GET, the cloud-init boot time, and a real Next.js build shipped to a 2 GB server all need one staging run with real credentials, which the user sets up. The production `STRIPE_USAGE_PRICE` must be fixed before boost minutes bill correctly.
