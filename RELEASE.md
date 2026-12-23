> v0.6.0 ~ "The extension store in the window UI"

---
## New

**The extension store is a window on the canvas.**
- **Discover | Library** in the window bar. Discover has search, cards or list, and a category rail that counts each category and folds the rest behind "N more categories".
- **Extension sheets.** An extension opens as a sheet over its list, with Open or Update, a ⋯ menu (Open in, Docs, Remove), Overview, What's new and Support beside a facts column. It stays open across a reload, and ↗ opens its full page.
- **Installs you can follow.** An install, update or removal shows its steps and progress on the extension's page and as a chip in the taskbar's jobs panel, with Try again, Details and Dismiss on failure, and Reload now or Later when done. The reload waits for the last running job.
- **Checkout** is a sheet over the extension: choose a plan, pay on Stripe, confirming, ready. It replaces the purchase status dialog.
- **Library** with All, Installed, Updates and Purchased, search, Manage billing and row menus. Updates run one at a time with a release-notes sheet; Purchased shows each plan and where it is installed.
- The context bar shows the store's state: updates ready, registry paused, or not registered.

**Registry connection in System admin.** The registry connection is now a tab of System admin › Extensions instead of its own admin page: the service URL with Test and a one-line result, this instance's registration (status with Register again and Unregister, organization, token, owner with the confirmation link), saved from the settings bar.

---
## Fixed

- A paid licence keeps its plan (Bought, Renews, Refunded, Revoked) after its extension turns free; Purchased no longer shows "Free" for an extension the organization paid for.
- The compatibility switch reads "Works with my Fleetbase" on one line, and narrow windows drop columns instead of wrapping.

---
## Upgrading

- No migrations and no new settings.
- The registry settings moved to System admin › Extensions › Registry; Explore's registry settings link opens that tab.
- **Requires** fleetbase/core-api **^2.1.0** (System admin), `@fleetbase/ember-core` and `@fleetbase/ember-ui` **^0.5.0**, and console **>=0.10.0**.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
