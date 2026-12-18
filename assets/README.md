# assets

Shipped with the plugin and loaded only on the ProCoders Release screen, list view of Themes & Plugins (see DESIGN.md, "Summary").

- `summary.css`: the one plugin stylesheet. Every selector is scoped to `.pctr-summary` (the summary block) or `.pctr-update` (the Update now dialog). Plain CSS, no build step. It is enqueued with the plugin version and depends on core's `dashboard` handle.
- `procoders-logo.svg`: the official ProCoders logo mark, bundled byte for byte, never redrawn.
  - Source: https://procoders.tech/icon.svg, fetched 2026-12-09. It has the same paths as the `prologo` mark in the procoders.tech header.
  - SHA-256: `1b5b12be7f73ed4c33792fe8604cd64573925ea72d2f6d6d83594f5c790f77fe`.
  - Shown with `alt="ProCoders"`. No remote asset is loaded at runtime.
