> v0.5.1 ~ "Subscriptions from the console, extension permissions enforced, safe listing overviews, and upgraded instances report their versions"

---
## Security

- **The extension permissions are enforced on the server** ([GHSA-wrcj-h9w5-ggc9](https://github.com/fleetbase/registry-bridge/security/advisories/GHSA-wrcj-h9w5-ggc9), medium).
  - Until now any signed-in console user could queue installs, updates and uninstalls, start a checkout or change an auto-update policy. The console hid the buttons, but the server only checked that an organization was in session.
  - Install, update and the auto-update policy now need `registry-bridge install extension`, uninstall needs `registry-bridge uninstall extension`, and checkout needs `registry-bridge purchase extension`. A registry-bridge wildcard permission also passes.
  - Admins always pass, and anything else is refused.
- **A listing's overview can't run script in the console** ([GHSA-gwq7-69g7-9m52](https://github.com/fleetbase/registry-bridge/security/advisories/GHSA-gwq7-69g7-9m52), medium).
  - The extension page rendered `promotional_text` as raw HTML. It is now sanitised with DOMPurify and the allow-list the registry's Studio editor produces, with `href` the only attribute kept.
  - Unsafe link schemes are dropped, and links open in a new tab.

---
## Highlights

- **Subscriptions from the console.**
  - A listing sold as a subscription shows **Subscribe · $19/mo**, or **Try free for 14 days · then $19/mo** when it has a trial.
  - The extension page has a monthly or yearly plan picker, with the yearly saving, the trial and the terms.
  - After checkout the console says **Subscribed** or **Trial started**, with the plan and the renewal or first-charge date.
  - On **Purchased**, each subscription shows its plan and when it renews, its trial ends or it ends. It offers **Cancel subscription** or **Keep subscription**, and **Manage billing** opens Stripe's customer portal.
  - An ended subscription's licence no longer counts: the extension can't be installed, and the button offers Subscribe again.
  - Needs Registry Service v2.3.0 with subscriptions switched on. Against any other registry, listings have no plans and nothing changes.

- **CI runs and developer machines no longer register themselves on their own.** When `APP_URL` is not a public address (`localhost`, a loopback address, a name without a dot, or a name under `.test`, `.local`, `.localhost`, `.internal`, `example.com` and the like) or `APP_ENV` is `testing`, onboarding, deploys and the scheduler leave the instance unregistered. Every CI run that started a fresh stack used to add a new instance to the registry. Such an instance registers when it is asked: an admin opening Extensions, an install, or `php artisan registry:auto-register`. Local development works as before. A private network address such as `192.168.1.20` is treated as a real install.

- **An upgraded instance tells the registry its new versions.** The registry answers updates and compatibility for the console and API versions it has for an instance, and until now it only learned them at registration. On boot and with each scheduled check, a registered instance now compares the versions it runs with the ones the registry has and, when they differ, sends them (`PATCH /v1/instances/me`). The instance token stays the same. This covers Fleetbase Cloud too (`registry:cloud-register`).

- **An install registers first.** An install or update asked for while the instance is not registered (from the console or `registry:install`) registers it first instead of failing.

---
## Fixed

- **Access grants count for paid listings.** An organization granted access to a paid listing saw Buy, and the console blocked the install, although the registry allows it. The install check now follows the registry's rule, and the card shows **Licensed** and Install. A new `is_licensed` field goes with it, while `is_purchased` still means bought.
- **The console names the extension a release needs.** A release whose `compat.extensions` isn't met says which extension, the range it needs and the version installed here. **Show details** lists each required extension. "Needs an update of {name} first" no longer blames Fleetbase.
- **Buy waits for the verdict.** A listing that needs an update first or is unavailable here shows that instead of Buy.
- **The installer honours the console build setting.** With builds off, a release without usable ready-built console files now fails at download, before Composer or pnpm run, and the message names `REGISTRY_INSTALLER_CONSOLE_BUILD=true`. Before, it started a rebuild anyway.
- **`registry:job` exit codes.** It exits 0 when the job completed, 1 when it failed or doesn't exist, and 2 while it is queued or running.
- **Docs and help text match the code.** The README describes 0.5 and documents the remaining settings. Every setting in the config file has a comment. The Registry config help says a self-hosted Fleetbase registers itself without a code. The worker hint includes `--tries=1`.

---
## Upgrading

- Version reports need Registry Service v2.3.0. Against an older service nothing changes: the registry keeps the versions from the registration, and the bridge asks again once a day.
- No migrations, no new settings.
- **Subscriptions:**
  - New routes `POST ~registry/v1/subscriptions/{subscription}/cancel`, `…/resume` and `POST ~registry/v1/billing/portal`. They pass through to the registry, and need the purchase permission, as checkout does.
  - Listings carry `price_model`, `price_interval`, `plans`, `trial_days`, `is_subscribed` and `meta.subscription`.
  - Checkouts send `supports: ["subscriptions"]` and the chosen `interval`. Older registries ignore them.
- **Fleetbase Cloud:** when a subscription ends, the extension stays installed for the company. No new install or update gets a licence.
- **Permissions:** users who aren't admins now need the registry-bridge install, uninstall or purchase permission to do those things. A role that relied on the console's buttons being visible needs the permission added.
- **Console builds:** on a source install that never set `REGISTRY_INSTALLER_CONSOLE_BUILD`, builds are now allowed when the console path has a `package.json`. Installs of extensions without usable ready-built files rebuild the console (`pnpm build`) instead of being refused. Set `REGISTRY_INSTALLER_CONSOLE_BUILD=false` to keep the old behaviour. The Docker image's API container has no console checkout, so builds stay off there.
- `REGISTRY_PROTECTED_PREFIXES` is removed. Nothing read it.
- `registry:job` returns 1 and 2 for failed and pending jobs. A script that treated any non-zero exit as a failure should check for 2.
- `extension.json` declares `compat`: console `>=0.9.5 <1.0.0`, API `^2.0`.
- The scheduler now runs `registry:auto-register --scheduled`. Run by hand, `registry:auto-register` registers an instance on a placeholder host too.
- `GET ~registry/v1/registration-notice` gains `on_demand`, true for an instance that onboarding does not register.
- On a placeholder host with `REGISTRY_AUTO_REGISTER_OWNER=admin` (the default), the first admin's name and email go only when an admin presses **Send confirmation link**. `always` still sends them with every registration.
- CI workflows should still set `REGISTRY_AUTO_REGISTER=false`: a CI stack on a public host name would otherwise register.
