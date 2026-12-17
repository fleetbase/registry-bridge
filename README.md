<p align="center">
    <img src="https://flb-assets.s3.ap-southeast-1.amazonaws.com/static/fleetbase-logo-svg.svg" alt="Fleetbase" width="380" height="100">
</p>

<p align="center">
    The Extensions screens of the Fleetbase console, and the installer that puts extensions on your instance.
</p>

<p align="center">
    <a href="https://github.com/fleetbase/registry-bridge">
        <img src="https://img.shields.io/badge/repo-fleetbase%2Fregistry--bridge-111827?style=flat-square" alt="Repository">
    </a>
    <a href="https://github.com/fleetbase/registry-bridge/blob/main/LICENSE.md">
        <img src="https://img.shields.io/badge/license-AGPL--3.0--or--later-blue?style=flat-square" alt="License: AGPL-3.0-or-later">
    </a>
    <a href="https://codecov.io/gh/fleetbase/registry-bridge">
        <img src="https://codecov.io/gh/fleetbase/registry-bridge/branch/main/graph/badge.svg" alt="Coverage">
    </a>
    <a href="https://www.npmjs.com/package/@fleetbase/registry-bridge-engine">
        <img src="https://img.shields.io/badge/npm-%40fleetbase%2Fregistry--bridge--engine-CB3837?style=flat-square" alt="NPM package">
    </a>
    <a href="https://packagist.org/packages/fleetbase/registry-bridge">
        <img src="https://img.shields.io/badge/packagist-fleetbase%2Fregistry--bridge-F28D1A?style=flat-square" alt="Packagist package">
    </a>
    <a href="https://www.fleetbase.io/docs/extension-development">
        <img src="https://img.shields.io/badge/docs-extensions-0EA5E9?style=flat-square" alt="Extension documentation">
    </a>
    <img src="https://img.shields.io/badge/node-%3E%3D18-339933?style=flat-square" alt="Node >= 18">
    <img src="https://img.shields.io/badge/php-%5E8.2-777BB4?style=flat-square" alt="PHP ^8.2">
</p>

## What is Registry Bridge?

Registry Bridge connects a [Fleetbase](https://www.fleetbase.io) instance to the [Fleetbase Registry Service](https://github.com/fleetbase/registry), where extensions are published, reviewed and sold. It adds the **Extensions** section to the console and gives the API an installer that downloads an extension, installs it and rolls back if anything fails.

Registry Bridge ships as two packages:

| Package | Purpose |
| --- | --- |
| `@fleetbase/registry-bridge-engine` | Ember Engine that provides the Extensions screens in the console. |
| `fleetbase/registry-bridge` | Laravel package with the bridge API, the extension installer and the `registry:*` artisan commands. |

It is included with Fleetbase Cloud and with self-hosted Fleetbase. This README describes version 0.5 of the bridge, which Fleetbase v0.9.5 ships; the Extensions module in this form first shipped with Fleetbase v0.9.0 (bridge 0.3). Publishing, review and payouts are not part of the bridge: they live on the Registry Service's website, which the console links to as the publisher portal.

## Features

### Extensions in the console

- **Discover** shows featured extensions, categories and search, as cards or a list.
- **Extension pages** show screenshots, highlights, setup steps, release notes, links and the publisher.
- **Installed**, **Updates** and **Purchased** list what the organization has, what can be updated and what it has bought.
- Every extension carries a compatibility verdict for this instance: *Works with your Fleetbase*, *Needs a Fleetbase update* or *Not available here* (on Fleetbase Cloud, *Not on Fleetbase Cloud yet* for an extension the cloud has not added). An extension that can't be installed stays listed, with the reason.
- One button follows the extension's state: Get, Buy, the install progress, Open or Update.

### Installing, updating and removing

- Installs, updates and removals run as queued jobs, one at a time per instance. The console follows each job live.
- A job snapshots the instance before it changes anything. Any failure restores the snapshot and reports the stage that failed with the last lines of the log.
- An extension that ships a prebuilt console engine is loaded at runtime, so the console isn't rebuilt.
- Each installed extension has an auto-update policy: none, patch releases or minor releases.
- `registry:compat` checks every installed extension against a target Fleetbase version before an upgrade.

### Paid and private extensions

- Paid extensions are bought through Stripe Checkout, hosted by the Registry Service. The console starts the checkout and waits for the licence.
- Private extensions are not listed in Discover or search. An organization that holds an access grant or a licence opens one by its link, and it then shows under Installed.
- The service checks the licence again when an install starts.

### Administration

- A self-hosted instance registers itself with the registry: no code to paste and no sign-up first.
- **Registry Config** (admin panel) sets the service URL, shows the registration, sends the owner confirmation link and registers with a one-time code.
- The instance token is stored encrypted with the app key and is only ever shown masked.
- On Fleetbase Cloud the API registers itself as the one cloud instance and acts for each organization.

## How it works

```text
Console (Ember)                 Fleetbase API (Laravel)                 Registry Service
+--------------------+          +----------------------------+          +----------------------+
| Extensions screens | -------> | Bridge API   ~registry/v1  | -------> | Catalog API          |
| install progress   | <------- | Installer    queue job     | <------- | npm + Composer       |
+--------------------+  socket  | registry:*   artisan       |          | Instance API         |
                                +----------------------------+          +----------------------+
```

1. The console asks the bridge API for the catalog. The bridge reads it from the Registry Service and adds what it knows locally: what is installed, what was bought, and whether this instance can install each release.
2. An install request creates a job on the `installer` queue and returns its id. The console polls the job and listens on the socket for each step.
3. The job resolves the release, downloads it and verifies its checksums, snapshots the instance, runs Composer, adds the console engine, clears caches and records the install. The service is told when the install starts, and whether it finished or failed.

```text
registry-bridge/
+-- addon/              # Ember Engine source: routes, components, services, templates, utils
+-- app/                # Ember app re-exports
+-- translations/       # Locale files
+-- server/
|   +-- config/         # registry-bridge.php
|   +-- migrations/     # Database migrations
|   +-- resources/      # The npm config template used for installs
|   +-- src/            # Controllers, console commands, jobs, models, the installer
|   +-- tests/          # Pest test suite
+-- tests/              # Ember test suite
+-- package.json        # Frontend package metadata and scripts
+-- composer.json       # Backend package metadata and scripts
+-- extension.json      # Fleetbase extension metadata
```

## Getting started

Registry Bridge comes with Fleetbase, so there is nothing to install, and a self-hosted instance registers itself with the registry: there is nothing to paste. See [Registering itself](#registering-itself) for when it does that, what it sends and how to turn it off.

Free extensions install as soon as the instance has registered. To buy extensions, the instance's owner confirms it once: the registry emails a link to the first admin, and using it creates their registry account (or attaches the instance to the account they already have).

### Registering with a code

A code attaches the instance to a registry organization you already have, for example the one that holds your licences. It also works where registering itself is turned off.

1. Get a one-time registration code for your registry organization. An owner or admin of the organization creates it, for example with the [Fleetbase CLI](https://github.com/fleetbase/fleetbase-cli):

   ```bash
   flb instance code
   ```

2. In the console, open **Admin → Extensions Registry → Registry Config** and enter the code.

The same registration from the instance's command line:

```bash
php artisan registry:register --code=<code>
```

Or let the CLI do both steps. It creates the code and passes it to the instance, so the token never leaves the instance:

```bash
flb instance register --docker
```

Registering an instance that is already registered rotates its token instead of creating a second instance. The instance keeps its id, its installs and its licence seats. A new host, or a code from another organization, registers a new instance.

### Registering itself

A self-hosted instance asks the Registry Service for its token without a code (`POST /v1/instances/register/auto`). The service creates the instance and an organization for it, and answers with the token. It tries at these moments:

| When | How |
| --- | --- |
| Install | Onboarding creates the first admin; the instance registers after that response. |
| Upgrade, and every boot | `registry:init`, which the deploy script already runs. |
| Every 30 minutes | `registry:auto-register --scheduled` from the scheduler, beside `registry:auto-update`. |
| An admin opens Extensions | After the page's response, when there is still something to do. |
| An install or update | `registry:install` or the console's Install, when the instance is not registered yet. |
| An admin asks | **Register now** in Registry Config, or `php artisan registry:auto-register` (`--force` also skips the wait after a failure). |

**Developer machines and CI runs register only when asked.** When `APP_URL` is not a public address (`localhost`, a loopback address such as `127.0.0.1`, a name without a dot, or a name under `.test`, `.local`, `.localhost`, `.internal`, `.lan`, `example.com`, …; a private network address such as `192.168.1.20` counts as public) or `APP_ENV` is `testing`, onboarding, deploys and the scheduler do not register the instance. A CI run that starts a fresh stack would otherwise add a new instance to the registry every time. It registers when an admin opens Extensions, before an install, or with `php artisan registry:auto-register`, which is all local development needs, and with `REGISTRY_AUTO_REGISTER_OWNER=admin` the first admin's address goes only when an admin presses **Send confirmation link**. CI workflows should still set `REGISTRY_AUTO_REGISTER=false`.

Once registered it sends nothing more, apart from checking its token on a deploy and every six hours, and telling the service its versions after an upgrade.

**Versions after an upgrade.** The service answers updates and compatibility for the console and API versions it has for the instance. On boot and with each scheduled check (`registry:auto-register`, and `registry:cloud-register` on Fleetbase Cloud), a registered instance compares the versions it runs with the ones the service last returned and, when they differ, sends them (`PATCH /v1/instances/me`). The token stays the same. A registry older than v2.3.0 does not take them; the bridge then asks again after a day and the service keeps the versions from the registration. None of these can fail a boot, a deploy, onboarding or a page: a failure is recorded and tried again later, after 5 minutes, then 15, 60, 180 and 360. A refusal by the service (it has self-registration turned off, or revoked the instance) is tried again after a day. Registry Config shows what stopped the last attempt.

**What leaves the instance.** A registration sends the app name (`APP_NAME`), the app URL (`APP_URL`), the API and console versions, and a random key the instance generates and keeps in its settings. With its URL, the key lets the service find the same instance again if the token is lost. Nothing about users is in it.

The owner confirmation needs one person's details: the first admin's name and email address, and their organization's name for the registry organization. The service uses the address to email the confirmation link and keeps it only until the link is used, declined or expires after 7 days. `REGISTRY_AUTO_REGISTER_OWNER` decides when they are sent:

| Value | The first admin's details are sent |
| --- | --- |
| `always` | With every registration, including a deploy and the scheduler. |
| `admin` (default) | At onboarding, and when an admin opens Extensions. A deploy registers without them. |
| `ask` | Only when an admin presses **Send confirmation link** in Registry Config, or runs `registry:auto-register --owner`. |

They are sent by themselves once. After that only **Send confirmation link** sends them again, to the first admin or to another address the admin enters.

**The first admin** is the earliest created user of type `admin`; the lowest id breaks a tie. An admin whose address is missing, malformed or a placeholder (`admin@localhost`, `example.com`, `.local`, `.test`) is passed over for the next one. With no such admin, as on a fresh install before onboarding, the instance registers without an owner and names one later.

**Until the owner confirms**, free extensions install and update, and a paid extension says that buying needs a confirmed registry account. The console notices the confirmation the next time it reads the catalog; nothing has to be registered again.

**Saying so at onboarding.** `GET ~registry/v1/registration-notice` answers `{registers, on_demand, sends_owner, service_url}` before anyone is signed in, so the onboarding form can state that creating the first admin sends their name and email address to the registry. `on_demand` is true for a developer machine or CI run, which onboarding does not register.

**Turning it off.** `REGISTRY_AUTO_REGISTER=false` sends nothing and leaves registering to a code. Unregistering in Registry Config also stops it, until an admin registers the instance again. It never runs on Fleetbase Cloud, which registers through its platform secret.

**Instances registered with a code** are left as they are: nothing is sent for them.

### The installer's worker

Installs run on the `installer` queue, so a queue worker has to work it:

```bash
php artisan queue:work --queue=installer --timeout=7200 --tries=1
```

The official Docker image starts this worker beside the API when `REGISTRY_INSTALLER_WORKER=true`, which the stock `docker-compose.yml` sets. Where no worker can run, `REGISTRY_INSTALLER_ASYNC=false` runs each job inside the request.

## Configuration

Settings live in [`server/config/registry-bridge.php`](server/config/registry-bridge.php). The service URL and the registration are stored in the `settings` table and can be edited in Registry Config; the environment provides the defaults.

### Registry

| Variable | Default | Purpose |
| --- | --- | --- |
| `REGISTRY_SERVICE_URL` | `https://registry.fleetbase.io` | The Registry Service this instance uses. |
| `REGISTRY_INSTANCE_KIND` | `self_hosted` | `self_hosted` or `cloud`. Reported at registration and matched against each extension's hosting. |
| `REGISTRY_INSTANCE_TOKEN` | none | The instance token. Normally issued by registering and stored encrypted in settings instead. |
| `REGISTRY_AUTO_REGISTER` | `true` | A self-hosted instance registers itself with the service. `false` leaves registering to a code. See [Registering itself](#registering-itself). |
| `REGISTRY_AUTO_REGISTER_OWNER` | `admin` | When the first admin's name and email are sent for the owner confirmation: `always`, `admin` or `ask`. |
| `REGISTRY_AUTO_REGISTER_SCHEDULE` | `*/30 * * * *` | The cron expression `registry:auto-register` runs on. |
| `REGISTRY_PUBLISHER_URL` | the service URL | The publisher portal the console links to. |
| `REGISTRY_SERVICE_CHECKOUT` | `auto` | `auto` turns purchases on for a registered instance unless the service has no checkout. Or `true`, `false`. |
| `REGISTRY_SETTINGS_CACHE_TTL` | `30` | Seconds the stored registry settings stay cached between requests. `0` reads the table on every request. |
| `REGISTRY_MAINTENANCE` | `false` | Refuses checkout, install, update and uninstall, and shows a banner. `registry:maintenance on` does the same at runtime. |
| `REGISTRY_MAINTENANCE_MESSAGE` | a message about the move to the new registry | The message the refusals and the banner show while the freeze is on. |

Stored settings are read per request through a short cache that is cleared whenever one of them changes. A registration made in another process therefore reaches every web and queue worker without `octane:reload` or `queue:restart`.

### Installer

| Variable | Default | Purpose |
| --- | --- | --- |
| `REGISTRY_INSTALLER_ASYNC` | `true` | Queue installs and return a job id. `false` runs the job inside the request. |
| `REGISTRY_INSTALLER_QUEUE` | `installer` | The queue the jobs go on. |
| `REGISTRY_INSTALLER_CONNECTION` | the default connection | The queue connection. |
| `REGISTRY_INSTALLER_CACHE_STORE` | the default store | Holds job records, the queue order and the instance lock. It must be shared by the web and queue processes and support locks (Redis, database, file). |
| `REGISTRY_INSTALLER_MIGRATE` | `true` | Run `php artisan migrate --force` after installing or updating an extension that has a server package, so its database tables exist straight away instead of at the next deploy. `false` leaves migrations to your deploy. |
| `REGISTRY_INSTALLER_RELOAD_OCTANE` | `false` | Run `octane:reload` after each job, so Octane's workers load the change. For a worker in the same container as Octane. |
| `REGISTRY_INSTALLER_CONSOLE_BUILD` | automatic | Whether the installer may rebuild the console for an extension without ready-built console files (or with files this console refuses). Unset: yes when the console's source checkout is on the API's host (a `package.json` at `REGISTRY_INSTALLER_CONSOLE_PATH`, by default `CONSOLE_PATH`), as on a source install, or when `REGISTRY_RUNTIME_ENGINES_BASE_URL` is set; no in the Docker image. When it is off, such an install is refused before anything changes, from the console, `registry:install` and the API alike. |
| `REGISTRY_INSTALLER_TIMEOUT` | `7200` | Seconds a job may run. |
| `REGISTRY_INSTALLER_REQUIRE_CHECKSUMS` | `false` | Refuse a release that has no checksums. |
| `REGISTRY_PREINSTALLED_EXTENSIONS` | `false` | For images that ship every extension already installed (Fleetbase Cloud). An install only changes the install record: nothing is queued and no code is downloaded. An extension the image does not carry is listed as not available. See [Images that ship their extensions](#images-that-ship-their-extensions). |
| `REGISTRY_INSTALLER_API_PATH` | the API's base path | The API checkout the installer runs Composer and artisan in. |
| `REGISTRY_INSTALLER_CONSOLE_PATH` | `CONSOLE_PATH` (`/fleetbase/console`) | The console the installer adds engines to and rebuilds, and where it looks for `dist/host-modules.json` and `dist/extensions.json`. |
| `REGISTRY_INSTALLER_WORK_PATH` | `storage/app/registry-installer` | Scratch space for each job: downloads, unpacked releases and the snapshot a failed job is rolled back from. |
| `REGISTRY_INSTALLER_BUILD_ENV` | `APP_ENV` | The `--environment` of the console build (`pnpm build`). |
| `REGISTRY_INSTALLER_BATCH_ARTISAN` | `true` | Run package discovery, the cache commands and the Octane reload in one artisan process (`registry:installer-refresh`) instead of one per command. |
| `REGISTRY_INSTALLER_LOCK_SECONDS` | `10800` | How long the instance-wide installer lock lasts, so a crashed worker cannot hold it for ever. Keep it above `REGISTRY_INSTALLER_TIMEOUT`. |
| `REGISTRY_INSTALLER_STALE_AFTER` | `1800` | Seconds without a heartbeat after which a running job is taken to belong to a worker that died: the next delivery rolls its snapshot back instead of leaving it alone. |
| `REGISTRY_COMPOSER_BINARY` | `composer` | The Composer the installer runs. |
| `REGISTRY_PNPM_BINARY` | `pnpm` | The pnpm the installer runs for console engines and builds. |
| `REGISTRY_PHP_BINARY` | `php` | The PHP the installer runs artisan with. |
| `REGISTRY_NODE_BINARY` | `node` | The Node.js that runs ember-core's engine compatibility script. |

Composer and pnpm get the instance's credentials through the process environment only. No `auth.json` or `.npmrc` holding a token is written.

### Runtime engines

A release can carry its console engine prebuilt. The installer checks it against the console's `host-modules.json`, unpacks it and adds it to the manifest at `GET ~registry/v1/engines/runtime`, which the console reads at boot. Without a prebuilt engine the installer falls back to `pnpm add` and a console build, which needs a console checkout beside the API.

| Variable | Default | Purpose |
| --- | --- | --- |
| `REGISTRY_RUNTIME_ENGINES_BASE_URL` | none | Unset: the API serves the engine files at `~registry/v1/engines/files`, so the console needs no access to the folder. Set (for example `/engines-dist/`) when the console serves the folder itself. |
| `REGISTRY_RUNTIME_ENGINES_FILES_URL` | `APP_URL` + `/~registry/v1/engines/files` | The public URL of the engine files the API serves. Set it when `APP_URL` is not where the console reaches the API, such as an API under a path the proxy strips: `https://example.com/api/~registry/v1/engines/files` for an API at `https://example.com/api` with `APP_URL=https://example.com`. A path on the console's own origin works too (`/api/~registry/v1/engines/files`). Not used when `REGISTRY_RUNTIME_ENGINES_BASE_URL` is set. |
| `REGISTRY_RUNTIME_ENGINES_PATH` | `storage/app/registry-runtime-engines` | Where engines are unpacked, one folder per package. Keep it on a volume. |
| `REGISTRY_HOST_MODULES_PATH` | `<console>/dist/host-modules.json` | The console's `host-modules.json`: a path, or a URL where the console serves it. Production console builds write it; `FLEETBASE_HOST_MODULES=1` makes `ember serve` write it too. The API also reads `extensions.json` from the same folder or URL base: see below. |
| `REGISTRY_ENGINE_COMPAT_POLICY` | `minor` | How closely a prebuilt engine must match the console's host modules: `exact`, `minor` or `major`. |
| `REGISTRY_ENGINE_COMPAT_DRIVER` | `auto` | How that check runs: `node` (ember-core's `check-engine-compat` script), `php` (the bridge's port of it), or `auto`: the script when Node.js and the script exist, else the port. |
| `REGISTRY_ENGINE_COMPAT_SCRIPT` | `<console>/node_modules/@fleetbase/ember-core/bin/check-engine-compat.js` | The script the `node` driver runs. |
| `REGISTRY_RUNTIME_ENGINES_MANIFEST` | `<engines path>/runtime-engines.json` | The manifest of installed runtime engines that the console reads at boot from `~registry/v1/engines/runtime`. |
| `REGISTRY_RUNTIME_ENGINES_CONFIG` | none | Settings this instance gives its runtime engines: a JSON object keyed by engine package. See [Settings for a runtime engine](#settings-for-a-runtime-engine). |

A listing can need other extensions (`compat.extensions`, such as Fleet-Ops 0.6 or later). To check that, the API has to know which engines the console loads and in which versions. `host-modules.json` does not say: its `versions` are the console's shared modules (`@fleetbase/ember-ui`, `@fleetbase/ember-core`, `ember-source` and the like). The list is in `extensions.json`, which every console build writes next to it (`[{name, version, route}]`), so the API reads `extensions.json` from where `host-modules.json` is: the same folder, or the same URL base (`http://console:4200/extensions.json` in the stock Docker setup), fetched and kept for 5 minutes like `host-modules.json`. With the console's files on the same host, its `package.json` also names the engines, without versions. When the API can read neither, it does not know the console's engines and holds no `compat.extensions` requirement against the instance; it never treats an engine it could not look up as missing.

### Images that ship their extensions

With `REGISTRY_PREINSTALLED_EXTENSIONS=true` nothing is installed at runtime, so the image has to carry both halves of each extension:

1. **The server package**, in `api/extensions/composer.json`. The image build installs it with the rest of that Composer project.
2. **The console half**, as a runtime engine. Run this after the Composer install, when the image is built or when the API starts:

   ```bash
   php artisan registry:fetch-engines
   ```

   For every package `api/extensions` requires, it asks the registry for the release of the installed version, downloads its ready-built console files, checks them and unpacks them into the runtime engines folder. The API then serves them and the console loads them at boot. The console needs no entry for the extension in its `package.json` and no rebuild.

The command needs no database. Free public extensions need no token. Private and paid ones need the instance token: set `REGISTRY_INSTANCE_TOKEN` for the build, or run the command at start, when the registered token is available. A release with no ready-built console files is reported and skipped; `--strict` makes that fail the build.

On such an image the runtime manifest marks each engine `scope: "organization"`: the console sets an engine up only for an organization that installed it (ember-core 0.4.1 or later; older consoles set it up for everyone).

### Settings for a runtime engine

An engine built into the console can read values from the console build's environment in its `config/environment.js`: an analytics key, a price id. Ready-built console files are built once for the registry, so they hold none of those values, and the values differ between instances anyway.

`REGISTRY_RUNTIME_ENGINES_CONFIG` supplies them. It is a JSON object keyed by engine package. Each engine's part is merged over the config the engine was built with, in the manifest the console reads at boot (`GET ~registry/v1/engines/runtime`), and the engine's `config/environment` then returns the result:

```bash
REGISTRY_RUNTIME_ENGINES_CONFIG='{"@acme/widgets-engine": {"analytics": {"key": "pk_123"}, "prices": {"annual": "price_1"}}}'
```

- Objects merge key by key. Any other value (a string, a number, `null`, a list) replaces what the engine was built with.
- The keys are the ones in the engine's `config/environment.js`. `GET ~registry/v1/engines/runtime` shows each engine's `config` as the console gets it, so that is where to check the result.
- **That manifest is public and read before sign-in.** Put only values a browser may see here: publishable keys and ids, never a secret.
- A value that is not valid JSON, or an entry that is not an engine package with an object of settings, is left out and logged once (`REGISTRY_RUNTIME_ENGINES_CONFIG was not fully applied`). The engines are then served as they were built.
- The console needs `@fleetbase/ember-core` 0.4.2 or later. Before that, a runtime engine used the config inside its own files and ignored the manifest's.
- It does not apply to an engine built into the console, which keeps the config of its build.

### Auto-update

| Variable | Default | Purpose |
| --- | --- | --- |
| `REGISTRY_AUTO_UPDATE` | `true` | Schedule `registry:auto-update`. |
| `REGISTRY_AUTO_UPDATE_SCHEDULE` | `17 * * * *` | The cron expression it runs on. |

Each install has a policy. It is set on the Updates screen, on the row of an extension with an update waiting, or through the API with `POST ~registry/v1/registry-extensions/{id}/auto-update` and `{"policy": "none" | "patch" | "minor"}`:

| Policy | Updates to |
| --- | --- |
| `none` (default) | Nothing. Update by hand. |
| `patch` | The newest compatible `x.y.Z`. |
| `minor` | The newest compatible `x.Y.z`. A `0.x` extension stays on its minor, because `0.x` minors may break. |

An automatic update goes through the same installer job as the Update button. A version whose automatic update failed isn't tried again until a newer one appears.

### Fleetbase Cloud

| Variable | Purpose |
| --- | --- |
| `REGISTRY_CLOUD_AUTO_REGISTER` | The API registers itself with the service on boot (`registry:init`) and every five minutes from the scheduler. |
| `REGISTRY_CLOUD_PLATFORM_SECRET` | Signs that registration. The service holds the same secret. |
| `REGISTRY_PREINSTALLED_EXTENSIONS` | `true` on Cloud, where the image ships every extension. |

## Artisan commands

| Command | What it does |
| --- | --- |
| `registry:register` | Register this instance with a registration code. |
| `registry:auto-register` | Register this self-hosted instance without a code, also on a placeholder host; does nothing once it is registered, apart from reporting new versions. `--force` tries now, `--owner` also has the confirmation link emailed to the first admin, `--scheduled` is the scheduler's run (leaves a placeholder host alone), `--json`. |
| `registry:install <extension>` | Queue an install. Takes a public id, slug or package name, with `--release=` or `name@version`. |
| `registry:update <extension>` | Queue an update to the current release, or to `--release=`. |
| `registry:uninstall <extension>` | Queue a removal. |
| `registry:job <id>` | Show an installer job's status; `--json` prints the job record. Exits 0 when the job completed, 1 when it failed (or there is no such job), 2 while it is still queued or running. |
| `registry:auto-update` | Queue the updates each install's policy allows. `--dry-run` shows them without queueing. |
| `registry:compat` | Check installed extensions against a target Fleetbase version. Exits 0 when nothing is blocked, 1 when something is, 2 when the check couldn't run. |
| `registry:maintenance on\|off\|status` | Turn the freeze on installs and purchases on or off. |
| `registry:init` | Run on boot. Registers the instance: a self-hosted one without a code, Cloud with its platform secret. Never fails the boot. |
| `registry:cloud-register` | Register this API as the cloud instance. |
| `registry:cloud-sync-installs` | Record locally what each cloud organization has installed. |
| `registry:fetch-engines` | On an image that ships its extensions: fetch the ready-built console files of the extensions in `api/extensions`, so the API serves them as runtime engines. `--package=`, `--engine=name@version`, `--strict`, `--json`. |

The install, update and uninstall commands take `--company=` on an instance with more than one organization, `--sync` to run in the current process and `--json` for the job record.

```bash
php artisan registry:install pallet@0.0.2
```

```bash
php artisan registry:compat --console=0.9.0 --api=2.0.5
```

## Development

Install both sets of dependencies:

```bash
pnpm install
```

```bash
composer install
```

To work on the bridge inside a running Fleetbase, link it from the Fleetbase repository root:

```bash
flb-package-linker enable registry-bridge
```

```bash
flb-package-linker install registry-bridge
```

The Console and API then use your checkout instead of the published packages. The [development setup guide](https://www.fleetbase.io/docs/platform/quickstart/development-setup) covers package linking, Docker and Octane reloads.

Build the engine, and lint each side:

```bash
pnpm build
```

```bash
pnpm lint
```

```bash
composer test:lint
```

## Testing

Composer installs into `server_vendor`, but Pest only looks for `vendor/autoload.php`. Link the two once (the link isn't committed):

```bash
ln -sfn server_vendor vendor
```

Run the backend suite:

```bash
composer test:unit
```

Run it with coverage (needs Xdebug or PCOV). The second command writes `coverage/clover.xml`, which CI uploads to [Codecov](https://codecov.io/gh/fleetbase/registry-bridge):

```bash
XDEBUG_MODE=coverage composer test:coverage
```

```bash
XDEBUG_MODE=coverage composer test:coverage:clover
```

Run static analysis:

```bash
composer test:types
```

Run the Ember test suite:

```bash
pnpm test:ember
```

## Documentation

- [Extension development](https://www.fleetbase.io/docs/extension-development)
- [Fleetbase CLI](https://www.fleetbase.io/docs/cli)
- [Registry Service](https://github.com/fleetbase/registry), for the catalog, publishing and the instance API
- [Fleetbase docs](https://www.fleetbase.io/docs)

## Contributing

Contributions are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.

Useful project files:

- [package.json](package.json) for frontend scripts and package metadata.
- [composer.json](composer.json) for backend scripts and package metadata.
- [extension.json](extension.json) for Fleetbase extension metadata.
- [RELEASE.md](RELEASE.md) for the notes of the current release.

## License

Registry Bridge is open-source software licensed under the [GNU Affero General Public License v3.0 or later](LICENSE.md).
