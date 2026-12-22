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
| A2 | Logged-in user scripting the API | Search term, page, limit and cursor are bounded and type-checked; per-user rate limit (30 searches/minute) and six search slots shared by all users (see [Resource limits](#resource-limits)); a user can only use their own token. |
| A3 | Hijacked session without the password | Saving a token requires password confirmation. The token is never readable back. The search switch ("Ask Paperless on every search") is not protected by a password: it changes no credential, but such a session can switch it on or off. |
| A4 | Malicious admin or admin session | Tokens are bound to the Paperless URL they were saved for (SHA-256 of the URL). If the URL is changed, no stored token is sent anywhere until each user saves it again. Admin changes need password confirmation. |
| A5 | Hostile document content (e.g. auto-ingested e-mail attachments) | Titles and OCR excerpts are reduced to plain text (tags stripped twice around entity decoding, control/bidi/zero-width characters removed, `<` `>` replaced, length capped). Links are built only from the admin-set URL plus an integer id or, for the "All results" link, the URL-encoded search term. |
| A6 | Spoofed Paperless / attacker on the LAN path | Redirects are never followed. `next` links are never requested. Responses over 2 MB are rejected. Each request has a time limit and each search a total budget (see [Server-side requests](#server-side-requests-ssrf)). Malformed JSON and unexpected types are dropped. HTTPS is the default (see [Transport](#transport-and-target-address)). |

## Server-side requests (SSRF)

The app requests only these four paths below the admin-set internal Paperless URL, all with `GET`
and with query parameters passed as an array:

| Path | When | What is sent | What is read from the answer | Time limit |
|---|---|---|---|---|
| `/api/documents/` | Every search that reaches Paperless | Search term, page, page size, field list | Id, title, creation date, highlighted excerpt; whether there is a next page | 8 s (3 s to connect) |
| `/api/documents/` | Testing a token before it is saved | `page_size=1`, `fields=id` | Status code only | 8 s (3 s to connect) |
| `/api/tags/` | Result page 1 only | Search term (`name__icontains`), ordering, `page_size=3` | Id, name, document count | 2 s (1 s to connect) |
| `/api/correspondents/` | Result page 1 only | as above | as above | 2 s (1 s to connect) |
| `/api/document_types/` | Result page 1 only | as above | as above | 2 s (1 s to connect) |

One search waits at most 8 s for Paperless in total: a request to one of the last three paths is
only started while its 2 s still fit into that budget. DNS lookups that Nextcloud makes itself are
not included.

Every request carries the token in the `Authorization` header. Every search request carries the
search term in the query string, and the search box of Nextcloud sends it to Nextcloud that way
too. Web servers and proxies in front of Nextcloud and Paperless may therefore log search terms:
check those logs, or shorten how long they are kept.

The admin-set URL must be `http`/`https` without credentials, query or fragment. Redirects are
never followed. Nextcloud's protection against local addresses stays on unless the admin enables
"Allow this server to contact a local network address"; that switch is applied per request
(`allow_local_address`) and never via the global `allow_local_remote_servers`.

Both stored addresses are checked again each time they are read. If the internal URL does not pass
that check (for example because it was changed with `occ` or in the database instead of on the
admin page), nothing is requested and no token is sent. If the address used for links does not
pass it, the search returns no Paperless results and nothing is requested either.

## Transport and target address

- **HTTPS is the default.** Saving an internal URL that uses plain HTTP to anything other than
  `localhost`, `127.0.0.1` or `[::1]` is refused until the admin ticks "Allow an unencrypted
  connection (HTTP)". The confirmation is dropped when an address is saved that does not need it.
  An HTTP address configured before version 0.3.0 keeps working; the next save needs the
  confirmation. The public URL is not checked, because no token is sent to it.
- **The target address is shown.** The personal page shows the address that the token and the
  searches are sent to, and warns if the connection is unencrypted. Everyone who is allowed to use
  the search therefore sees the internal URL. When a token is saved, the server compares the
  address the page showed with the configured one and refuses, without any request to Paperless,
  if they differ.
- **Forms without JavaScript.** Both settings forms use `POST`, and the token field has no `name`
  and therefore is never part of a native form submission. On the personal page the fields and
  buttons that save something stay disabled until the script has attached its handlers; the admin
  page disables only its Save button until then.

## Which searches reach Paperless

By default, everything typed into Nextcloud's search is also sent to Paperless (from three
characters on). Each user can switch this off on their personal page; then only searches that start
with `pl:` are sent, for example `pl: invoice`. The prefix works with the switch in either
position and is not sent to Paperless. It only controls this app: other Nextcloud search providers
still receive the text as typed, including the prefix.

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
  transfer progress are checked). A slow or endless response holds a PHP worker until the time
  limit of the request.
- Each user can start 30 searches per minute.
- At most six searches run at the same time, all users together, and at most three of them for one
  user, so that one user cannot occupy all six. A further one returns no Paperless results. A slot
  that a crashed request did not give back is freed after 15 s. With only a local cache such as
  APCu, the slots are counted per web server.
- Testing a token does not take a slot; it has its own limit of 5 per minute and user.
- Both search limits need a Nextcloud memory cache (APCu or Redis). Without one they are not
  enforced, and the admin page says so.

## Disabling the app deletes the tokens

Nextcloud runs an app's uninstall step also when the app is **disabled** (`occ app:disable`, or
automatically when a Nextcloud update finds it incompatible). All tokens and settings of this app
are then deleted and must be entered again. Do not disable the app for troubleshooting.

## Logging

On failure the app logs only a reason code and the HTTP status. It never logs tokens, search
terms, URLs with queries or response bodies.

## Reporting

Please report vulnerabilities privately via the repository's security advisory feature rather
than in a public issue.
