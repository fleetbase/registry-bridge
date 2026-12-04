> v0.4.3 ~ "A listing keeps its description"

---
## Highlights

- **An extension's Overview no longer turns into its subtitle.** On an extension's page the description showed for about a second and was then replaced by the subtitle, for every listing. The Registry Service sends the description only with a listing's detail; its lists carry the subtitle. The API filled the gap with the subtitle, and when the page then loaded "More in this category", the list entry for the same listing overwrote the description the console already had. A list entry now sends no description, so the console keeps the real one.

---
## Upgrading

- No migrations and no configuration changes.
- The fix is in the server package; the console package is unchanged apart from its version.
