# Contributing

This repository is the only source of the app. Changes reach `main` through a pull request.

## Before you open a pull request

- **Specification first.** [docs/SPEC.md](docs/SPEC.md) describes what the app does. If a change
  alters behaviour, change the specification in the same pull request. Code and tests both follow
  the specification, not each other.
- **Run the tests.** They must pass before a merge:

  ```sh
  composer install          # dev tools only: phpunit, Nextcloud OCP stubs
  vendor/bin/phpunit -c phpunit.xml
  ```

- **Security-relevant changes** (anything touching the stored token, the target address, or what
  is sent to Paperless) also update [docs/SECURITY.md](docs/SECURITY.md).
- **Keep it small.** One concern per pull request.

## Conventions

- English for code, comments, commit messages and documentation. Texts shown to users go through
  `l10n/`.
- All files use LF line endings (see `.gitattributes`); some tests check this.
- The app has no build step and no runtime dependencies beyond Nextcloud itself. Please keep it
  that way.
- New files must be covered by [REUSE.toml](REUSE.toml) or carry their own SPDX header. The licence
  is AGPL-3.0-or-later.

## Releases

- The version lives in `appinfo/info.xml`. A release is a tag `vX.Y.Z` on `main` plus the archive
  `paperless_direct_search-X.Y.Z.tar.gz`, built without the paths listed in `.nextcloudignore`.
- Every release has a section in [CHANGELOG.md](CHANGELOG.md) whose heading starts with the version in
  `appinfo/info.xml`; the Nextcloud App Store shows that section.
- A new version number means users have to run `occ upgrade` (see the README). Do not bump the
  version for changes that are not released.

## AI assistance

AI tools are used in the development of this app. If you used one for a contribution, say so in
the pull request description.

## Bugs and security reports

Bugs and questions go to the GitHub issues of this repository. Please report security
vulnerabilities privately through the repository's security advisory feature, not in a public
issue.
