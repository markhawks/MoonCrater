# Contributing

Run `setup/check.sh` before proposing a change. Keep credentials, customer names, inventories,
database exports and operational logs out of commits. Schema changes require a numbered,
idempotent migration in `migrations/` and corresponding documentation.

Record notable changes in **Unreleased** in both `CHANGELOG.md` and
`app/changelog.php` as part of the change. When publishing a release, move those
entries into the new version and date in both changelogs.

By submitting a contribution, you agree to license it under AGPL-3.0-or-later, the same license
used by the project. Add a clear description and tests for behavior changes.
