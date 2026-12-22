# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What it is

Lets visitors rate a post — a scale of stars (or hearts, thumbs, …) or an
up/down pair — and renders the result. Template tags, a widget, an admin Ratings
column, comment author ratings, "highest rated" / "most rated" listings, Google
rich-snippet markup, and a WP-Stats section. Menu: **Settings** first, then
**Logs**.

Most of `includes/` is the shape and template machinery.

## Data

* Ratings live in **post meta**: `ratings_users`, `ratings_score`,
  `ratings_average`, `ratings_max`, `ratings_users_ip`. Unprefixed, and they stay
  that way — every existing site's data is under those keys.
* A **vote log table**, for spotting abuse. That is what the Logs screen is.
* `wp_postratings_options` folds in fifteen `postratings_*` rows;
  `wp_postratings_version` replaces **two** markers, `postratings_db_version` and
  `postratings_options_version`, and holds nothing but the `plugin` and `db`
  values. Keep them out of the settings array: a marker in there has to be
  rescued from the stored value on every save, because the settings form never
  posts one.
* It contributes a section to **WP-Stats**, a separate plugin, by answering the
  `wp_stats_sections` filter.

**Settings comes before Logs in the menu, deliberately.** The log is a record
for spotting abuse, not a workspace, so the menu opens on Settings and the
second entry is called *Logs* rather than "Manage" anything.

## The shared-row arrangement

`WP_PostRatings_Options::$shared_options` carries the docblock that explains it:

> the migration folds these in and deletes them — and, unlike the rows above,
> they are deliberately absent from `all_option_names()`, because uninstalling
> one plugin must not clear a setting that a sibling which has not upgraded yet
> is still reading.

`stats_display` and `stats_mostlimit` were unprefixed rows that WP-Stats and
several companion plugins all wrote into; none of them owned the rows. So the
migration deletes them once it has folded them in, and **uninstall must not**.
Keeping the two lists apart is the whole mechanism — do not merge them for
single-source-of-truth tidiness.

## Traps

* **Record the admin hook suffix; never spell it out and never derive it.**
  This plugin lost its shape picker to that **twice in one day** — every shape is
  a CSS mask from the admin stylesheet, so the screen
  became a list of labels. First `'ratings_page_'` was hardcoded and renaming the
  menu moved the real hook; then it was *derived from the menu title*, which
  survived the rename and broke when Settings became the top-level entry, because
  a top-level page's hook is `toplevel_page_<slug>` and owes nothing to the
  title. `WP_PostRatings_Admin::$screen_hooks[]` collects what
  `add_menu_page()` / `add_submenu_page()` hand back. Assert against
  `get_plugin_page_hookname()` for the slugs actually in `$submenu`, never
  against a hand-built string.
* **`settings_errors()` is called in two different ways and both are correct.**
  The Settings screen (under a top-level menu) must call it itself — core only
  calls it for `options-general.php` children. The Logs screen calls
  `settings_errors( self::PAGE )`, and a transient carries the queue across the
  redirect. Getting this wrong prints every notice twice or none at all; carry a
  test asserting "the notice appears exactly once".
* **The defaults are written into the option row, not read back lazily.**
  Install and the migration both store `merge( defaults(), … )`, so changing a
  shipped default reaches new installs and nobody else — every existing site
  keeps whatever was frozen into its row. A default that is *wrong* therefore
  needs an upgrade step to correct the stored copy, or the fix ships looking
  complete and changes nothing for anyone already running the plugin. That is
  what `adopt_permission_token()` is; it replaces only the exact sentence the
  plugin shipped, translated through the same call that wrote it, so a site
  that reworded the template is left alone.
* **One refusal template, three reasons.** `can_rate()` turns a visitor away for
  three different reasons and they all render the same template, so the sentence
  inside it cannot be written for one of them. It comes from
  `%RATINGS_PERMISSION%`, which asks `permission_message()` at render time —
  that also makes it the one part of the template translated in the *visitor's*
  locale, because every other word in there was translated once when the row was
  written and frozen. A test that asserts on any-sentence-at-all passes for every
  branch and tells you nothing: assert the reason for the refusal you set up.
* **`WP_PostRatings_Shapes::all()` is the single enumeration of shapes.** The
  settings picker, the sanitizer's allow-list and the stylesheet all read from
  it, so a shape registered through the filter is immediately selectable *and*
  savable. Deriving them separately is how a plugin ends up offering a choice its
  own sanitizer rejects.
* **Shapes are CSS masks, not images.** Before 2.0.0 the plugin shipped 121 GIF
  and PNG files across 16 folders, ten of which were the same handful of shapes
  in different colours — a job for a custom property. The markup carries no
  `<img>` at all and the colour is whatever `background-color` the theme sets.
  All paths are drawn in a 24×24 viewBox so one set of sizing rules covers them.
  A custom image folder falls back to stars; registering a shape through the
  filter is the replacement, and it survives an update.
* **The numeric shape is the exception, and had to be.** Every mask shape is one
  path repeated once per point, so a set of digits could not be one: the glyph
  differs per position. `WP_PostRatings_Shapes::NUMERIC` carries no path at all
  and the position supplies the glyph, which is why `row()` is the one row that
  is not a `str_repeat()`. Two things bite. The glyph is an `<i>`, which every
  other shape leaves empty and the browser italicises, so the stylesheet resets
  `font-style`. And a numeric glyph is real text inside the `<label>`, so it
  joins the radio's accessible name unless it is `aria-hidden` — leave it
  exposed and every value announces itself twice, "3 3 Stars".
* **Never put padding on a rating bar.** The numeric shape draws cells, so the
  obvious way to space them off the ends is `padding-inline` on
  `.wp-postratings-strip` — and that silently breaks the result display, because
  `.wp-postratings-fill` is absolutely positioned and resolves against the
  padding box while the track sits in the content box. The two rows come apart
  by exactly the padding. The end caps are a border, which widens the bar the
  way the caps are meant to; the top and bottom rules are inset shadows, which
  do not, so the bar stays exactly `--wp-postratings-size` tall.
* **The shape picker groups its rows by family, not by type.** The radios above
  it offer two choices, because there are two controls: one value out of N, or a
  pair of opposing actions. A shape's type is finer than that, so grouping the
  rows by it puts a numeric shape in a group no radio names and hides it for
  good.
* **Rich snippets default to No, and that is a correctness fix.** The old markup
  declared `schema.org/Article`, and Google shows ratings only for Book, Course,
  Event, Local Business, Movie, Organization, Product, Recipe, Software App and a
  few subtypes — so on an ordinary post it never produced a rich result.
  `wp_postratings_schema_itemtype` still has the last word. Marking a blog post
  as a `Product` to collect stars is spammy structured markup and costs a manual
  action.
* **A comment reaches `comment_text` as an argument, not as a global.** Comment
  author ratings looked switched off on every block theme, for the whole of the
  time block themes have been the default: the filter read
  `$GLOBALS['comment']`, which a classic theme's comment loop sets and the
  comment template block does not — it carries the comment as block context and
  leaves the global empty. Take the comment from the filter's second argument
  (so the hook has to be registered with `10, 2`) and pass it down to
  `get_comment_type()`, `get_comment_author()` and `get_comment_author_IP()`,
  each of which otherwise falls back to that same global. A unit test cannot see
  this, because its comment loop is one the test set up by hand.
* **A rendered rating is three per-visitor answers, and a page cache freezes all
  three.** The vote count as it stood, which of the three templates that visitor
  should see, and a nonce that expires within a day. Cached, they go stale, then
  wrong, then voting fails outright with "Failed To Verify Referrer" — and no
  vote purges the cache, so nothing corrects it. The fix is the `page_cache`
  setting: the front end re-asks the REST read route after load and repaints.
  **`WP_PostRatings_Template::block()` is the one place that three-way branch
  lives**, because `the_ratings()` and the read route must not answer it
  differently — drift there means a visitor handed a control their vote will be
  refused from. Off by default and skipped for logged-in visitors, who bypass
  every page cache and whose markup was therefore built for them.
* **The REST read routes must send their own `no-store`.** Core sends no-cache
  headers on a REST response only when `is_user_logged_in()`, and these routes
  exist for logged-out visitors. The payload holds `has_rated`, `can_rate` and a
  nonce — all answered for one visitor — so an intermediary caching it hands one
  visitor's answers to the next and reintroduces the bug the route exists to fix.
* **`setcookie()` is guarded by `headers_sent()`.**
* **Only the first valid address in the trusted proxy header is read.** Logs
  recorded through the old whole-chain behaviour no longer match, so a few
  visitors can rate once more; the Upgrade Notice says to clear the field unless
  genuinely behind a proxy.
* **Every class and id is slug-prefixed now** — `.post-ratings` →
  `.wp-postratings`, `post-ratings-123` → `wp-postratings-123`,
  `postratings-css.css` → `css/wp-postratings.css`, no `-rtl` variant,
  `.post-ratings-image` gone entirely. Custom CSS breaks; the FAQ documents the
  custom properties that replace most overrides.
* **`rate_post` → `wp_postratings_rate_post`, `RATINGS_IMG_EXT` →
  `WP_POSTRATINGS_IMG_EXT`**, no shims. The twenty-two `wp_postratings_*` filters
  and every template tag are unchanged.
* **No inline `onmouseover`/`onclick` and no jQuery.** Browser code calling
  `current_rating()` or `rate_post()` must be rewritten against the delegated
  listener in `js/wp-postratings.js`.
* Repeat-vote checking is separate from whether votes are logged (commit
  `4c52e74`).
* **The sanitiser merges the submitted subset over the stored value.**
  `register_setting()`'s callback is handed only the fields the submitting form
  posted, so a sanitiser that returns just what it was given wipes the other
  tab's values silently. This screen has two tabs; that is not hypothetical.

## Checks

`bin/test.sh` runs PHPUnit, `bin/test-multisite.sh` the network pass, `bin/test-e2e.sh`
the Playwright suite and `composer analyse` PHPStan at level 8. CI runs them all. A
failure is never cleared by regenerating `phpstan-baseline.neon`.

## More detail

Each file below loads by itself when Claude Code opens a file it covers. Anyone else
should read the matching one before changing that part.

| Working on | Read |
|---|---|
| Tests, PHPStan, the upgrade routine, option rows | `.claude/rules/testing.md` |
| The block, `wp postratings`, `postratings/v1` | `.claude/rules/blocks-cli-rest.md` |
