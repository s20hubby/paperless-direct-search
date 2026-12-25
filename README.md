# Paperless Direct Search

Search your [Paperless-ngx](https://docs.paperless-ngx.com/) archive from Nextcloud's search bar.
Each hit opens the document **in Paperless**. Nothing is copied into Nextcloud.

Documents are never stored in Nextcloud. Titles, dates and excerpts of up to 240 characters do pass
through the Nextcloud server and are shown there.

![Search results from Paperless in the Nextcloud search](docs/screenshots/search.png)

More screenshots: [personal settings](docs/screenshots/personal-settings.png),
[admin settings](docs/screenshots/admin-settings.png). All documents shown are invented.

- Full-text search through Paperless' own index (titles, OCR text, Paperless query syntax).
- Every user stores their own Paperless API token, so everyone finds exactly what they may see
  in Paperless.
- Available in German (informal and formal), French, Spanish, Italian, Dutch and Polish. The
  language follows the user's Nextcloud language setting; every other language falls back to English.
- No runtime dependencies, no build step, no telemetry. Small enough to read in one sitting.

Why a new app instead of the existing ones: see [docs/WHY.md](docs/WHY.md).
Security design and limits: see [docs/SECURITY.md](docs/SECURITY.md).
Binding specification the code and tests were built from: [docs/SPEC.md](docs/SPEC.md).

## Requirements

- Nextcloud 32–35, PHP 8.2+ (declared range; so far tested in practice on Nextcloud 35 only —
  reports from other versions are welcome)
- Paperless-ngx reachable from the Nextcloud **server** (API) and from the users' **browsers**
  (links). These can be two different URLs.

## Install

Copy this folder as `paperless_direct_search` into your Nextcloud `custom_apps` directory, then:

```sh
occ app:enable paperless_direct_search
```

## Update

Replace the files in `custom_apps/paperless_direct_search` with the new version (keep the folder
name), then run:

```sh
occ upgrade
```

Until then Nextcloud reports `needsDbUpgrade: true` (`occ status`), because the app version on disk
is newer than the one it has registered; the web interface may not offer the upgrade. Settings
and stored tokens are kept. Removing the app with `occ app:remove paperless_direct_search`
deletes all stored tokens.

Nextcloud runs an app's uninstall step also when the app is **disabled** (`occ app:disable`, or
automatically when a Nextcloud update finds it incompatible): all tokens and settings are then
deleted and must be entered again. Do not disable the app for troubleshooting.

## Configure

**Admin** — *Administration settings → Additional settings → Paperless Direct Search*:

| Setting | Example | Meaning |
|---|---|---|
| Internal URL | `https://paperless.lan.example.org` | Used by the Nextcloud server for the API. Tokens are bound to it. |
| Allow an unencrypted connection (HTTP) | off | Has to be ticked to save an internal URL that starts with `http://` (not needed for `localhost`). Tokens, search terms and results then cross the network readable. |
| Public URL | `https://paperless.example.org` | Used for links in search results. Empty = internal URL. |
| Allow this server to contact a local network address | on | Lets Nextcloud reach a private address — for this URL only. |
| Allowed Nextcloud groups | `family` | Only members may search. Empty = everyone with a token. Paperless permissions still apply. |

**Each user** — *Personal settings → Additional settings → Paperless Direct Search*: paste your
Paperless API token (Paperless → *My Profile* → *API Auth Token*). The token is tested before it is
saved and can never be displayed again. The page shows the address the token and the searches are
sent to; check it before you enter the token.

The token has all rights of its Paperless account. Recommended: use a Paperless account that may
only view documents.

By default every search in Nextcloud is also sent to Paperless. Switch off *Ask Paperless on every
search* and only searches that start with `pl:` are sent, for example `pl: invoice`. The prefix
also works while the switch is on. Other Nextcloud search providers still receive the text you
typed, including the prefix.

The settings pages (since 0.2.1) use large, grouped input fields with a short help text under each. The
personal page has an info button next to the token field that explains where to find the token in
Paperless (user menu → *My Profile*; there is exactly one token per person), a show/hide switch for the
field, and a status badge for the saved token.

Recommended: allow only the Nextcloud server to reach Paperless' API port in your firewall.

## Development

```sh
composer install          # dev tools only: phpunit, Nextcloud OCP stubs
vendor/bin/phpunit -c phpunit.xml
```

The code and the tests were written independently from [docs/SPEC.md](docs/SPEC.md) and then run
against each other.

AI tools are used in the development of this app.
Changes per version: see [CHANGELOG.md](CHANGELOG.md).

## Bugs and security

Bugs and questions: GitHub issues of this repository. Security vulnerabilities: please report them
privately via the repository's security advisory feature, not in a public issue (details in
[docs/SECURITY.md](docs/SECURITY.md)).

## Licence

AGPL-3.0-or-later. © 2026 s20hubby
