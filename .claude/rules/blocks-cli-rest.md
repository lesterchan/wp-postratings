---
paths:
  - "src/**"
  - "includes/class-wp-postratings-blocks.php"
  - "includes/class-wp-postratings-command.php"
  - "includes/class-wp-postratings-api.php"
  - "includes/class-wp-postratings-data.php"
---

# The block, WP-CLI and REST

## The block

`wp-postratings/ratings`, registered by `WP_PostRatings_Blocks` from the metadata
`bin/build` compiles out of `src/` into `build/`. **`build/` is generated and
gitignored**, so a checkout that has never been built registers no block;
`bin/test.sh` and `bin/test-e2e.sh` build first.

**The block wraps `[ratings]` and never replaces it.** The shortcode stays
registered and supported. Both entry points meet at
`WP_PostRatings::render_ratings( $post_id, $results )` and **neither calls the
other**; the block does not run `do_shortcode()`.

**`results` is deliberately not normalised.** The shortcode has always treated
any value as "yes", so `results="0"` renders the result on live pages today.
Running it through a boolean filter would silently change them. The shared
renderer reads truthiness only, so a real boolean from the block and a string
from the shortcode agree wherever a block can express the value at all.

**The renderer is on `WP_PostRatings`, not on `WP_PostRatings_Template`.** The
composition step sits on top of the `the_ratings()` template tags, which
themselves sit on the template class -- putting it there would make the markup
builder call back up into its own public API.

**`block_editor_styles()` is load-bearing.** Every rating shape is a CSS mask on
an empty `<i class="wp-postratings-item">` sized entirely from the stylesheet,
so an editor without it previews labels with zero-width nothing beside them.
Guarded on `is_admin()` because `enqueue_block_assets` fires on the front end
too, where `styles()` has already run.

## WP-CLI and REST

`wp postratings list|get|delete`, and `postratings/v1` with three routes: read a
post's rating, read several at once, cast one.

**A rating lives in two places** -- the running totals in post meta and a row per
vote in the log -- so "clear this post's ratings" is ambiguous until you say
which. `delete --what=logs|data|both` is that choice, and `WP_PostRatings_Data`
is where both halves are done, so the admin screen and the command cannot
disagree about what clearing means.

**`process_vote()` returns a string whether the rating landed or not** -- rendered
markup on success, a plain sentence on refusal, an empty string for the refusals
that say nothing. Nothing in that return distinguishes them, so the REST route
decides by watching `ratings_users` instead: a rating that counted always moves
it by one. Reading the return instead makes "outside the scale" and "already
rated" both answer 200. Do not simplify it.

**The `admin-ajax.php` `wp_postratings` action is still registered and still
supported**, with a test asserting so.
