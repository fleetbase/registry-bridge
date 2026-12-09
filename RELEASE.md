> v0.5.0 ~ "A self-hosted Fleetbase registers itself with the registry"

---
## Highlights

- **No code to paste, no sign-up first.** A self-hosted instance now asks the Registry Service for its instance token by itself. The service creates the instance and an organization for it and answers with the token, so Extensions can install free extensions straight away. Until now an instance stayed unregistered until an admin created a code in a registry organization and pasted it into Registry Config, which most installs never did.

- **It happens on install and on upgrade.** Onboarding registers the instance when it creates the first admin. An existing instance registers on its first boot after the upgrade, because the deploy script already runs `registry:init`. The scheduler tries every 30 minutes (`registry:auto-register`), and so does an admin opening Extensions. Nothing is sent again once the instance is registered.

- **A failure never breaks anything.** A registry that cannot be reached does not fail a boot, a deploy, onboarding or a page. The attempt is recorded and tried again later, after 5 minutes, then 15, 60, 180 and 360. Registry Config shows what stopped the last attempt and has a **Register now** button.

- **Buying waits for the owner to confirm.** The registry emails the first admin a link. Using it creates their registry account, or attaches the instance to the account they already have. Until then free extensions install and update, and a paid extension says that buying needs a confirmed registry account. An admin can send the link again from Registry Config, to the first admin or to another address.

- **What leaves the instance is stated, and limited.** A registration sends the app name, the app URL, the API and console versions and a random key the instance generates. The first admin's name and email address are sent only for the owner confirmation, and by default never from a deploy or the scheduler: at onboarding, or when an admin opens Extensions.

- **Registering with a code is unchanged.** A code still attaches an instance to a registry organization you already have. Instances that were registered with a code are left as they are: nothing is sent for them.

---
## Upgrading

- Needs Registry Service v2.2.0 or later. Against an older service the instance stays unregistered, as before, and tries again once a day.
- No migrations. The instance's key and what it remembers about registering are two new rows in `settings`.
- `REGISTRY_AUTO_REGISTER=false` turns it off; the instance then registers with a code only.
- `REGISTRY_AUTO_REGISTER_OWNER` decides when the first admin's name and email are sent: `always` (also from a deploy and the scheduler), `admin` (the default: at onboarding and when an admin opens Extensions) or `ask` (only when an admin presses **Send confirmation link**, or `registry:auto-register --owner`).
- `REGISTRY_AUTO_REGISTER_SCHEDULE` changes when the scheduler tries (`*/30 * * * *`).
- The first admin is the earliest created user of type `admin`; the lowest id breaks a tie, and an admin without a usable email address is passed over.
- Unregistering in Registry Config stops the instance from registering itself until an admin registers it again.
- Fleetbase Cloud is not affected: it registers through its platform secret.
- Update the console package together with the server package, for the notices and the owner confirmation in Registry Config.
