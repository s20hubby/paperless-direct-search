# Why another Paperless app for Nextcloud?

Short answer: every existing option either **copies the documents into Nextcloud** or **does not
search at all**. We wanted Paperless-ngx's full-text search inside Nextcloud's search bar, with
each hit opening the document in Paperless — one archive, not two.

This page records what we evaluated in December 2026 and why we did not use it. It is not a
judgement of the quality of those projects; several are carefully built. They solve a different
problem.

## What we wanted

- Type a word into Nextcloud's unified search, get Paperless hits (title, date, OCR excerpt).
- Click a hit, land on the document in Paperless.
- No second copy of any document in Nextcloud storage or in the Nextcloud backup.
- Each person searches with **their own** Paperless permissions.

## What we evaluated

| Option | What it does | Why not |
|---|---|---|
| **Paperless Unified Search** (`paperless_unified_search`) | Queries the Paperless full-text index from Nextcloud search. | Shows a hit only if a mirrored Nextcloud file named `…[P<id>]` exists for it; without mirrored files the search returns nothing. The hit opens the Nextcloud copy, not Paperless. One shared admin token for all users. |
| **Paperless Sync** (`paperless_sync`) | Mirrors every Paperless document as a real file into Nextcloud, plus an inbox back to Paperless. | That is exactly the duplicate archive we wanted to avoid: extra storage, extra backup volume, and every document present twice (more than twice with per-person archives). |
| **Paperless** (`integration_paperless`, official) | File action: upload a file from Nextcloud to Paperless. | No search. Marked as limited maintenance by its maintainers. |
| WebDAV sync scripts / containers | Copy documents into Nextcloud over WebDAV. | Copies again. |
| Mounting Paperless' media folder as external storage | No copy, Nextcloud sees Paperless' internal files. | Exposes Paperless' internal storage layout; reported as fragile; bypasses Paperless permissions. |
| A generic "search any REST API" Nextcloud app | — | None exists; Paperless publishes no OpenSearch description either. |

Sources checked: Nextcloud App Store, GitHub, the Paperless-ngx discussion about a Nextcloud
integration (where the Paperless maintainers declined to build one themselves), the Nextcloud
community forum, general web search.

We also read the code of Paperless Unified Search 1.8.2 and Paperless Sync 1.10.15 with a
security focus. We found no critical or high issue; the remaining concerns were architectural
(one read-everything token for all users stored on the internet-facing Nextcloud server) and, in
Paperless Sync, that the document download follows redirects to any address once the
local-network switch is on. Several of their good patterns are reused here: per-request local
address exception, no redirects, never following `next` links, plain-text output only.

## What this app does differently

- **No copy.** Results link to `<your Paperless>/documents/<id>/details`.
- **Per-user tokens.** Every person stores their own Paperless API token in their personal
  settings. Searches run with exactly their Paperless rights; nobody sees more than in Paperless.
- **Small.** One search provider, two settings pages, no runtime dependencies, no build step —
  small enough to audit in an afternoon.

## What it deliberately does not do

- No single sign-on. Opening a hit shows the Paperless login if you are not signed in there.
  Solve that with SSO in front of Paperless (for example OIDC via django-allauth), not inside
  this app.
- No dashboard widget, no notifications, no smart picker, no upload. Fewer features, smaller
  attack surface.
