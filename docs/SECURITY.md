# Security model

## Assets

- **Each user's Paperless API token.** It carries that user's full Paperless rights (read, edit,
  delete) and Paperless tokens do not expire.
- **Paperless documents.**
- **The network behind Nextcloud.** The Nextcloud server can usually reach hosts the internet
  cannot.

## Attackers considered

| | Attacker | Mitigation in this app |
|---|---|---|
| A1 | Anonymous internet | No public routes. Every route needs a logged-in user and a CSRF token. |
| A2 | Logged-in user scripting the API | Search term, page, limit and cursor are bounded and type-checked; per-user rate limit (30 searches/minute); a user can only use their own token. |
| A3 | Hijacked session without the password | Saving a token requires password confirmation. The token is never readable back. |
| A4 | Malicious admin or admin session | Tokens are bound to the Paperless URL they were saved for (SHA-256 of the URL). If the URL is changed, no stored token is sent anywhere until each user saves it again. Admin changes need password confirmation. |
| A5 | Hostile document content (e.g. auto-ingested e-mail attachments) | Titles and OCR excerpts are reduced to plain text (tags stripped twice around entity decoding, control/bidi/zero-width characters removed, `<` `>` replaced, length capped). Links are built only from the admin-set URL and an integer id. |
| A6 | Spoofed Paperless / attacker on the LAN path | Redirects are never followed. `next` links are never requested. Responses over 2 MB are rejected. Timeouts 3 s connect / 8 s total. Malformed JSON and unexpected types are dropped. |

## Server-side requests (SSRF)

The app requests exactly one URL: `<internal Paperless URL>/api/documents/` with query
parameters passed as an array. The admin-set URL must be `http`/`https` without credentials,
query or fragment. Nextcloud's protection against local addresses stays on unless the admin
enables "Paperless runs in my local network"; that switch is applied per request
(`allow_local_address`) and never via the global `allow_local_remote_servers`.

## What this app cannot protect against

- **A full compromise of the Nextcloud server.** Tokens are stored with Nextcloud's credentials
  manager, encrypted with the server secret from `config.php`. Whoever controls the server can
  decrypt them and act as each user in Paperless. Recommendations:
  - Use HTTPS between Nextcloud and Paperless. On plain HTTP the token crosses the network in
    clear text on every search, and anyone who can spoof addresses on that network can read it.
  - Additionally allow only the Nextcloud server to reach Paperless' API port (host or
    hypervisor firewall, with IP/MAC filtering against spoofing). This limits who can use a
    leaked token; it does not stop eavesdropping.
  - Users who only need to search can use a Paperless account with view-only permissions.
- **Timing.** Response time can differ with the number of hits. Since every user searches only
  with their own permissions, this reveals nothing beyond what they can already see in Paperless.

## Resource limits

- Responses are capped at 2 MB while downloading (`Content-Length`, compressed encodings and the
  transfer progress are checked). This bounds memory, not time: a slow or endless response still
  holds a PHP worker until the 8 s timeout.
- The per-user rate limit (30 searches per minute) needs a Nextcloud memory cache (Redis, APCu).
  Without one, Nextcloud's null cache cannot count and the limit is not enforced.

## Logging

On failure the app logs only a reason code and the HTTP status. It never logs tokens, search
terms, URLs with queries or response bodies.

## Reporting

Please report vulnerabilities privately via the repository's security advisory feature rather
than in a public issue.
