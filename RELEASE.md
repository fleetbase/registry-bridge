> v0.4.2 ~ "Settings for runtime engines"

---
## Highlights

- **An instance can give its runtime engines their settings.** An engine built into the console reads values such as an analytics key or a price id from the console build's environment. Ready-built console files are built once for the registry, so they have none of them, which kept such an extension from being loaded at runtime. The new `REGISTRY_RUNTIME_ENGINES_CONFIG` is a JSON object keyed by engine package; each engine's part is merged over the config it was built with, in the runtime manifest the console reads at boot:

  ```bash
  REGISTRY_RUNTIME_ENGINES_CONFIG='{"@acme/widgets-engine": {"analytics": {"key": "pk_123"}}}'
  ```

  Objects merge key by key and any other value replaces the built one. The manifest is public and read before sign-in, so only values a browser may see belong there. A value that cannot be read is logged once and the engines are served as built. See "Settings for a runtime engine" in the README.

---
## Upgrading

- The console needs `@fleetbase/ember-core` 0.4.2 or later for the settings to reach an engine. Before that, a runtime engine used the config inside its own files.
- Nothing changes for an instance that does not set `REGISTRY_RUNTIME_ENGINES_CONFIG`.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
