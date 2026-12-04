> v0.4.4 ~ "Extension pages keep their details, and Docker installs can install"

---
## Highlights

- **An extension's page keeps its screenshots, links, languages and version list.** On an extension's page the screenshots, the Languages fact, the "Help and links" card and the list under What's new could disappear a moment after the page loaded. The Registry Service sends these only with a listing's detail. The API sent them from list entries too, as empty values, and when the page then loaded "More in this category", the list entry for the same listing overwrote what the console already had. v0.4.3 fixed this for the description; a list entry now sends none of the values only the detail carries. The version list is sent as its own `versions` value instead of inside `meta`.

- **On Docker, extensions that build on another extension can be installed again.** With the stock Docker setup, every listing that needs another extension (Fleet-Ops 0.6 or later, for example) read "Not available here. This extension can't be installed on this Fleetbase.", installed ones included, and a free one showed a disabled "Not available" button instead of Get. The API looked for the console's engines in `host-modules.json`, which lists the console's shared modules and no engines, so it took every required extension for missing. It now reads `extensions.json`, the list of engines every console build writes next to `host-modules.json`, and checks the required versions against it.

- **An engine the API cannot look up is unknown, not missing.** When the API can read neither the console's `extensions.json` nor its `package.json`, it does not hold a required extension against the instance. A listing that only needs a newer Fleetbase then says so, instead of "Not available here".

---
## Upgrading

- No migrations and no configuration changes.
- Docker: the API reads `extensions.json` from where `REGISTRY_HOST_MODULES_PATH` points, so `http://console:4200/extensions.json` with the stock `docker-compose.yml`. Every console build already serves it.
- If `REGISTRY_HOST_MODULES_PATH` is a file path, the API looks for `extensions.json` in the same folder. Without one there, and without a console checkout beside the API, required extensions are not checked.
- Update the console package together with the server package. The version list under What's new needs the new console package; everything else is fixed by the server package alone.
