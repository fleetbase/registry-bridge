> v0.5.1 ~ "CI runs stop registering, and upgraded instances report their versions"

---
## Highlights

- **CI runs and developer machines no longer register themselves on their own.** When `APP_URL` is not a public address (`localhost`, a loopback address, a name without a dot, or a name under `.test`, `.local`, `.localhost`, `.internal`, `example.com` and the like) or `APP_ENV` is `testing`, onboarding, deploys and the scheduler leave the instance unregistered. Every CI run that started a fresh stack used to add a new instance to the registry. Such an instance registers when it is asked: an admin opening Extensions, an install, or `php artisan registry:auto-register`. Local development works as before. A private network address such as `192.168.1.20` is treated as a real install.

- **An upgraded instance tells the registry its new versions.** The registry answers updates and compatibility for the console and API versions it has for an instance, and until now it only learned them at registration. On boot and with each scheduled check, a registered instance now compares the versions it runs with the ones the registry has and, when they differ, sends them (`PATCH /v1/instances/me`). The instance token stays the same. This covers Fleetbase Cloud too (`registry:cloud-register`).

- **An install registers first.** An install or update asked for while the instance is not registered (from the console or `registry:install`) registers it first instead of failing.

---
## Upgrading

- Version reports need Registry Service v2.3.0. Against an older service nothing changes: the registry keeps the versions from the registration, and the bridge asks again once a day.
- No migrations, no new settings.
- The scheduler now runs `registry:auto-register --scheduled`. Run by hand, `registry:auto-register` registers an instance on a placeholder host too.
- `GET ~registry/v1/registration-notice` gains `on_demand`, true for an instance that onboarding does not register.
- On a placeholder host with `REGISTRY_AUTO_REGISTER_OWNER=admin` (the default), the first admin's name and email go only when an admin presses **Send confirmation link**. `always` still sends them with every registration.
- CI workflows should still set `REGISTRY_AUTO_REGISTER=false`: a CI stack on a public host name would otherwise register.
