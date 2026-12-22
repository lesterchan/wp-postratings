---
paths:
  - "tests/**"
  - "bin/test*.sh"
  - "phpstan*"
  - "uninstall.php"
  - "includes/class-wp-postratings-install.php"
  - "includes/class-wp-postratings-options.php"
---

# Migrations and tests

## Migrations, and why they are tested through a browser

`maybe_upgrade()` hangs off `init`, so every request reaches it — activation
hooks do not fire on a plugin update, which is the usual reason a migration
never runs at all. Fifteen unprefixed rows fold into one, two markers collapse
into one row, and two settings come out of the shared WP-Stats rows.

What a browser adds over `test-upgrade.php` is the shape question. The shape a
site chose years ago is a *folder name* that no longer exists — the sixteen
image folders became ten shapes — and whether the migration turned it into
one the settings screen can actually **draw** is a question about a page, not
about an array. `tests/e2e/upgrade.spec.js` asserts the resolved shape comes back
checked in the picker, and that an unrecognised folder lands on stars rather
than on nothing.

Three things its fixtures rely on:

* **A `wp eval` call is itself an upgrade request**, because the migration runs
  on `init` and WP-CLI boots the plugin before running anything. Seed the
  fixture and read it back inside *one* call; a second call finds the rows
  already migrated and the browser request then has nothing left to do.
* **Read rows raw** — the options accessor merges the defaults, so it cannot
  tell a written row from an absent one.
* **A scalar legacy row reads back as a string.** `postratings_max` comes out of
  `wp_options` as `"5"` whatever was written, while the two parallel ratings
  arrays keep their types.

## Tests

`bin/test.sh` runs PHPUnit, `bin/test-multisite.sh` the network pass, and
`bin/test-e2e.sh` the Playwright suite. **Run them rather than trusting a note
about their last result** — CI is the authority, and this file cannot be.

**Static analysis.** `composer analyse` runs PHPStan at level 8 over the main
file, `uninstall.php` and `includes/`, and CI fails on anything it reports.
`phpstan-baseline.neon` holds the errors that already existed when the analysis
was switched on — a new one fails the build, and a fixed one leaves a stale
entry that PHPStan names and that gets deleted rather than regenerated around.
Regenerating the whole baseline to make a run green is the one thing the file
exists to prevent. `phpstan-stubs/constants.stub` declares only the constants
the main file computes with a function call, which PHPStan will not call to
find out; never a literal it already defines, because that is a second copy of
the version string.

`test-shapes.php` covers the enumeration/allow-list agreement; `test-upgrade.php`
the two-marker fold-in; `test-lock.php` and `test-vote.php` the concurrency and
eligibility paths.

The e2e helpers deliberately drive the *screen* rather than the database — a
helper that wrote the option row directly would skip the sanitizer and the form,
which are two of the three things these tests exist to watch. The migration
helpers are the one exception, and they say so: fifteen rows in the shape a
release left them have no screen to go in through, because the screen that wrote
them has not existed for years.
