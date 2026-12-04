> v0.4.1 ~ "Private listings stay out of Discover, and tidier cards"

---
## Highlights

- **Private extensions are not for discovery.** The Registry Service now leaves private listings out of its list, search, publisher pages and category counts for every caller. The bridge follows: Discover asks for the public list only, and the lookups that resolve what is installed, licensed or named by a package ask for the private listings this instance may see (`private=1`). So Installed, Purchased, updates and installs by package name keep working for a private extension, and nobody browses into one.

- **On Fleetbase Cloud, a company sees its own private listings only.** The service answers a catalog request from the cloud instance for the company named in it, so the bridge now keeps those answers apart: one listing by slug, its releases and the lists that ask for private listings are cached per company. The public list and the categories are still cached once for everyone.

- **A long category no longer pushes the button out of a card.** In the Discover grid a category such as "Collaboration and Communication Tools" pushed the install button over the edge of its card and onto the next one. The category now shortens with an ellipsis (the full name is its tooltip) and the button keeps its place.

- **No "Only what works with my Fleetbase" on Fleetbase Cloud.** The filter is for someone who runs their own Fleetbase and wants what its version can take. A company on the cloud does not run the platform, so the switch is gone there, in the rail and above result lists. Self-hosted consoles keep it.

---
## Upgrading

No changes needed. With a Registry Service that still lists private extensions to their owner, the bridge behaves as before until the service is updated.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
