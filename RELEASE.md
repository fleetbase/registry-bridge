> v0.4.0 ~ "Images that ship their extensions load them from the registry"

---
## Highlights

- **`php artisan registry:fetch-engines`: the console half of an extension, without a console rebuild, on an image that ships its extensions.** With `REGISTRY_PREINSTALLED_EXTENSIONS=true` (Fleetbase Cloud) nothing is installed at runtime, so until now an extension had to be added twice: its server package to the API image and its engine to the console's `package.json`. The command removes the second step. After the image's Composer install it:

  - takes every package `api/extensions/composer.json` requires, at the version in its lock file;
  - asks the registry for that release and downloads its ready-built console files;
  - checks them (the release's sha256 and the file list in its manifest) and unpacks them into the runtime engines folder.

  The API then lists them at `GET ~registry/v1/engines/runtime` and serves the files, and the console loads them at boot. Adding or upgrading an extension on such an image is one line in `api/extensions` and a new API image; the console image stays stock.

  It needs no database, so it can run in the image build. Free public extensions need no token; private and paid ones need `REGISTRY_INSTANCE_TOKEN` (or run the command at start). A release with no ready-built console files is reported and skipped, or fails the run with `--strict`.

- **Runtime engines are per organization on such an image.** Each entry in the runtime manifest carries `scope: "organization"` when `REGISTRY_PREINSTALLED_EXTENSIONS=true`: the image has the engine for everyone, and an organization's install record decides who gets it. This needs `@fleetbase/ember-core` 0.4.1 in the console; an older console sets the engine up for every organization.

- **Preinstalled images say what they carry** (0.3.2): the catalog no longer asks for a console rebuild there, and an extension the image lacks reads "Not on Fleetbase Cloud yet".

---
## Upgrading

No changes needed for an instance that installs at runtime.

For an image that ships its extensions:

1. Add each extension's server package to `api/extensions/composer.json`.
2. Run `php artisan registry:fetch-engines` after the Composer install in the image build (or at start).
3. Take the engines out of the console's `package.json` once they load at runtime. An engine the console was built with keeps winning over its runtime copy.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
