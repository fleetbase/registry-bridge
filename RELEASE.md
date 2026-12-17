> v0.5.2 ~ "Installing an extension sets up its database tables"

---
## Fixes

- **An installed extension's tables exist straight away.**
  - Until now the installer never ran the database migrations. An extension that brings its own tables (most do) was installed and switched on, but its tables only appeared the next time the deploy script ran `php artisan migrate`. Using the extension before that failed with "table not found" errors.
  - Installs and updates of an extension with a server package now run `php artisan migrate --force` after package discovery and before the install is recorded. The console shows it as **Setting up the extension's database tables…**.
  - If a migration fails, the job fails and the files are rolled back as for any other step, and nothing is recorded. Tables a migration already made stay; Laravel skips those migrations when the install is tried again.
  - `REGISTRY_INSTALLER_MIGRATE=false` turns the step off where migrations may only run during a deploy.
  - Uninstalling still leaves the extension's tables and data in place.

---
## Upgrading

- No new migrations of its own.
- The migrate step is on by default. Set `REGISTRY_INSTALLER_MIGRATE=false` to keep the old behaviour.
- Images that ship their extensions (`REGISTRY_PREINSTALLED_EXTENSIONS=true`) are not affected: their installs only write a record, and their migrations run with the image's deploy.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
