> v0.3.2 ~ "Preinstalled images say what they carry"

---
## Highlights

- **On an image that ships its extensions (`REGISTRY_PREINSTALLED_EXTENSIONS=true`, as Fleetbase Cloud does), the catalog no longer asks for a console rebuild.** 0.3.1 marked every extension that was not switched on yet as "Not available for your setup: this extension needs the console to be rebuilt". That check is for installs that download and build, which such an image never does. It now asks one question instead: does the image carry the extension?

  - If it does, the extension can be installed. Installing records that it is switched on for the organization, as before.
  - If it does not, the page says so. On Fleetbase Cloud: "Not on Fleetbase Cloud yet. This extension hasn't been added to Fleetbase Cloud yet." On any other preinstalled image: "This extension isn't included in this Fleetbase installation. Ask whoever runs your Fleetbase to add it." In 0.3.1 nothing checked this, so an install could be recorded for an extension the image did not have. A paid extension the image does not carry is not offered for purchase either.

  An image carries an extension when its Composer package is installed in the API (core's `vendor` or `api/extensions`). For an extension with no server package, its engine has to be built into the console or be one of the runtime engines the API serves. The API cannot see what a separately deployed console was built with, so the console half is still yours to add.

- **"Not available for your setup" now reads "Not available here"**, on the detail page, the install button's hint and the list rows. The new messages are translated in all four languages.

---
## Upgrading

No changes needed. On a preinstalled image, an extension becomes installable once its server package is in the image.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
