# Changelog

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## 0.3.1 - Unreleased

### Added

- This changelog.

### Changed

- The search shows two documents first, then matching tags, correspondents and document types, then the other
  documents. Before, these entries could fill the short result list, so that no document was visible.
- The app description says that no documents are copied and that AI tools are used in the development.

### Fixed

- The order of the entries in `appinfo/info.xml` follows the schema of the Nextcloud App Store.

### Security

- The stored internal URL is checked again before every request. If it is not valid, for example because it was
  changed with `occ` or in the database, nothing is requested and no token is sent.
- If the URL used for links is not valid, the search returns no Paperless results and nothing is requested.

## 0.3.0 - 2026-12-22

### Added

- Personal switch *Ask Paperless on every search* (on by default). When it is off, only searches that start with
  `pl:` are sent to Paperless, for example `pl: invoice`.
- The personal page shows the address the token and searches go to, and checks it again when you save.
- The admin page warns when no memory cache is available.

### Security

- The token form can no longer put the token into a URL. Without JavaScript the form stays disabled.
- An unencrypted internal URL (`http://`) has to be confirmed by the administrator (not needed for `localhost`).
- One time budget of 8 seconds per search, and a limit on simultaneous searches, per person and in total.

## 0.2.2 - 2026-12-21

### Added

- First public release.
