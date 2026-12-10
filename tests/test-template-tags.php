<?php
/**
 * Tests for the public template tags.
 *
 * These names and signatures are the plugin's API, so they are pinned here
 * against accidental change.
 *
 * @package WP-PostRatings
 */

/**
 * Rendering, token expansion and the stats tags.
 *
 * @covers ::the_ratings
 * @covers ::the_ratings_results
 * @covers ::the_ratings_vote
 * @covers ::expand_ratings_template
 * @covers WP_PostRatings_Template::expand
 */
class WP_PostRatings_Template_Tags_Test extends WP_PostRatings_TestCase {

	/**
	 * Every documented tag still exists and is callable.
	 *
	 * @return void
	 */
	public function test_the_public_api_is_intact() {
		$tags = array(
			'the_ratings',
			'the_ratings_results',
			'the_ratings_vote',
			'expand_ratings_template',
			'check_rated',
			'check_allowtorate',
			'comment_author_ratings',
			'ratings_images_folder',
			'get_ratings_users',
			'get_most_rated',
			'get_most_rated_category',
			'get_most_rated_range',
			'get_most_rated_range_category',
			'get_highest_rated',
			'get_highest_rated_category',
			'get_highest_rated_range',
			'get_highest_rated_range_category',
			'get_lowest_rated',
			'get_lowest_rated_category',
			'get_lowest_rated_range',
			'get_highest_score',
			'get_highest_score_category',
			'get_highest_score_range',
			'get_highest_score_range_category',
			'get_highest_rated_tag',
			'get_lowest_rated_tag',
		);

		foreach ( $tags as $tag ) {
			$this->assertTrue( function_exists( $tag ), $tag . '() is gone' );
		}
	}

	/**
	 * Every %TOKEN% is replaced, none left literal.
	 *
	 * A missed replacement shows up on the page as the raw token.
	 *
	 * @return void
	 */
	public function test_every_token_is_replaced() {
		$post_id = $this->make_rated_post( 4, 18 );

		$tokens = array(
			'%RATINGS_IMAGES%',
			'%RATINGS_IMAGES_VOTE%',
			'%RATINGS_ALT_TEXT%',
			'%RATINGS_TEXT%',
			'%RATINGS_MAX%',
			'%RATINGS_SCORE%',
			'%RATINGS_AVERAGE%',
			'%RATINGS_PERCENTAGE%',
			'%RATINGS_USERS%',
			'%POST_ID%',
			'%POST_TITLE%',
			'%POST_URL%',
			'%POST_EXCERPT%',
			'%POST_THUMBNAIL%',
		);

		$output = expand_ratings_template( implode( ' ', $tokens ), $post_id, null, 0, false );

		foreach ( $tokens as $token ) {
			$this->assertStringNotContainsString( $token, $output, $token . ' was not replaced' );
		}
	}

	/**
	 * A post title cannot break out of the attribute the stock listings put it in.
	 *
	 * KSES lets an author keep `<abbr title="...">` in a title, and its inner
	 * quote closed the `title="%POST_TITLE%"` attribute of the highest and most
	 * rated templates, so the rest became a live attribute on the link.
	 *
	 * @return void
	 */
	public function test_post_title_is_escaped_in_an_attribute() {
		$post_id = $this->make_rated_post( 4, 18 );

		$payload = '<abbr title=" onmouseover=alert(1) x">T</abbr><script>alert(2)</script>';
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => $payload ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		$output = expand_ratings_template( '<a href="%POST_URL%" title="%POST_TITLE%">%POST_TITLE%</a>', $post_id, null, 0, false );

		$this->assertStringNotContainsString( '<abbr', $output, 'The title is stored unsanitised, as a pre-fix row would hold it, and no tag of it survives.' );
		$this->assertStringNotContainsString( '<script', $output, 'No script element reaches the listing.' );
		$this->assertStringContainsString( '&lt;abbr title=&quot; onmouseover=alert(1) x&quot;&gt;T', $output, 'The title text is kept, escaped, rather than dropped.' );

		$truncated = expand_ratings_template( 'title="%POST_TITLE%"', $post_id, null, 10, false );

		$this->assertStringNotContainsString( '" onmouseover', $truncated, 'Truncating the title escapes it too.' );
	}

	/**
	 * The figures come out as configured.
	 *
	 * @return void
	 */
	public function test_the_figures_are_correct() {
		$post_id = $this->make_rated_post( 4, 18 );

		$this->assertSame( '4', expand_ratings_template( '%RATINGS_USERS%', $post_id, null, 0, false ), 'The vote count is the number of voters.' );
		$this->assertSame( '18', expand_ratings_template( '%RATINGS_SCORE%', $post_id, null, 0, false ), 'The score is their ratings added up.' );
		$this->assertSame( '4.50', expand_ratings_template( '%RATINGS_AVERAGE%', $post_id, null, 0, false ), 'The average is the score over the count.' );
		$this->assertSame( '5', expand_ratings_template( '%RATINGS_MAX%', $post_id, null, 0, false ), 'The maximum is the top of the scale.' );
		$this->assertSame( '90.00', expand_ratings_template( '%RATINGS_PERCENTAGE%', $post_id, null, 0, false ), 'And the percentage is the average against it.' );
	}

	/**
	 * An unrated post reports zeroes rather than dividing by zero.
	 *
	 * @return void
	 */
	public function test_an_unrated_post_reports_zero() {
		$post_id = $this->make_rated_post( 0, 0 );

		$this->assertSame( '0', expand_ratings_template( '%RATINGS_USERS%', $post_id, null, 0, false ), 'An unrated post has no voters.' );
		$this->assertSame( '0.00', expand_ratings_template( '%RATINGS_AVERAGE%', $post_id, null, 0, false ), 'And an average of zero rather than a division by it.' );
	}

	/**
	 * Expanding a template restores the global $post it reassigns.
	 *
	 * It used to leak the other post to the rest of the loop.
	 *
	 * @return void
	 */
	public function test_the_global_post_is_restored() {
		global $post;

		$current = $this->make_rated_post( 1, 5 );
		$other   = $this->make_rated_post( 2, 6 );

		$post = get_post( $current );
		setup_postdata( $post );

		expand_ratings_template( '%POST_EXCERPT%', $other, null, 0, false );

		$this->assertSame( $current, (int) $post->ID, 'the global $post leaked' );

		wp_reset_postdata();
	}

	/**
	 * The vote markup carries data attributes, not inline handlers.
	 *
	 * The old inline onmouseover/onclick interpolated per-rating text through
	 * esc_js( esc_attr( ... ) ) into a JS string inside an HTML attribute.
	 *
	 * @return void
	 */
	public function test_the_vote_markup_has_no_inline_handlers() {
		$post_id = $this->make_rated_post( 0, 0 );

		$output = the_ratings_vote( $post_id );

		$this->assertStringNotContainsString( 'onmouseover', $output, 'The vote markup carries no hover handler.' );
		$this->assertStringNotContainsString( 'onclick', $output, 'And no click handler.' );
		$this->assertStringContainsString( 'data-post-id="' . $post_id . '"', $output, 'The post is carried as data for the script to read.' );
		$this->assertStringContainsString( 'role="radiogroup"', $output, 'The scale is announced as a radio group.' );
		$this->assertStringContainsString( 'type="radio"', $output, 'And is really built from radios.' );
	}

	/**
	 * A rating label carrying markup is escaped exactly once.
	 *
	 * The labels are visible text in a <span> now rather than being pushed
	 * through esc_js( esc_attr( ... ) ) into a JS string inside an attribute,
	 * which is where the double escaping used to happen.
	 *
	 * @return void
	 */
	public function test_rating_labels_are_escaped_once() {
		$options                    = WP_PostRatings_Options::get();
		$options['ratings']['text'] = array( "O'Brien & \"co\"", 'b', 'c', 'd', 'e' );
		WP_PostRatings_Options::update( $options );

		$post_id = $this->make_rated_post( 0, 0 );
		$output  = the_ratings_vote( $post_id );

		$this->assertStringContainsString( 'O&#039;Brien &amp; &quot;co&quot;', $output, 'A label is escaped once, so an apostrophe reads as one.' );
		$this->assertStringNotContainsString( '&amp;amp;', $output, 'the label was double encoded' );
	}

	/**
	 * A visitor who has rated sees the results, not the voting strip.
	 *
	 * @return void
	 */
	public function test_a_rated_visitor_sees_results() {
		$this->set_options( array( 'check_method' => 2 ) );

		$post_id = $this->make_rated_post( 1, 4 );
		$this->log_rating( $post_id, 4, 'Guest', '203.0.113.1' );

		$output = the_ratings( 'div', $post_id, false );

		$this->assertStringNotContainsString( 'wp-postratings-vote', $output, 'A visitor who has voted is not offered the form again.' );
		$this->assertStringContainsString( 'wp-postratings', $output, 'They are shown the results instead of nothing.' );
	}

	/**
	 * A visitor who may not rate gets the permission template.
	 *
	 * Asserting on the reason for *this* refusal, not on any sentence: the
	 * template used to carry one hard-coded line for all three refusals, and a
	 * test that accepted it whatever the setting was is what let the Guests
	 * Only case tell a logged-in member to go and register.
	 *
	 * @return void
	 */
	public function test_a_visitor_without_permission_sees_the_notice() {
		$this->set_options( array( 'allowtorate' => 1 ) );
		wp_set_current_user( 0 );

		$post_id = $this->make_rated_post( 1, 4 );

		$this->assertStringContainsString( 'You need to be logged in to rate this.', the_ratings( 'div', $post_id, false ), 'A visitor without permission is told why rather than shown the form.' );
	}

	/**
	 * A post with no ratings uses the "none" template.
	 *
	 * @return void
	 */
	public function test_an_unrated_post_uses_the_none_template() {
		$post_id = $this->make_rated_post( 0, 0 );

		$this->assertStringContainsString( 'No Ratings Yet', the_ratings_vote( $post_id ), 'An unrated post uses the none template.' );
	}

	/**
	 * The shortcode renders and is not the raw tag.
	 *
	 * @return void
	 */
	public function test_the_shortcode_renders() {
		$post_id = $this->make_rated_post( 4, 18 );

		$output = do_shortcode( '[ratings id="' . $post_id . '"]' );

		$this->assertStringContainsString( 'wp-postratings-' . $post_id, $output, 'The shortcode renders the strip.' );
		$this->assertStringNotContainsString( '[ratings', $output, 'And is consumed rather than printed.' );
	}

	/**
	 * The results-only shortcode omits the voting strip.
	 *
	 * @return void
	 */
	public function test_the_results_shortcode_omits_voting() {
		$post_id = $this->make_rated_post( 4, 18 );

		$output = do_shortcode( '[ratings id="' . $post_id . '" results="true"]' );

		$this->assertStringNotContainsString( 'wp-postratings-vote', $output, 'The results shortcode omits the voting form.' );
	}

	/**
	 * The markup references no image files at all.
	 *
	 * Every shape is a CSS mask since 2.0.0, so a plugin installed under any
	 * directory name cannot 404 its own artwork -- there is none to fetch.
	 *
	 * @return void
	 */
	public function test_the_markup_references_no_images() {
		$post_id = $this->make_rated_post( 4, 18 );

		$output = expand_ratings_template( '%RATINGS_IMAGES%%RATINGS_IMAGES_VOTE%', $post_id, null, 0, false );

		$this->assertStringNotContainsString( '<img', $output, 'The markup has no image element.' );
		$this->assertStringNotContainsString( '/images/', $output, 'And nothing under the images directory.' );
		$this->assertStringContainsString( 'data:image/svg+xml,', $output, 'The shapes are inline data URIs instead.' );
	}

	// --- stats ------------------------------------------------------------

	/**
	 * The ranking lists order as their names promise.
	 *
	 * @return void
	 */
	public function test_the_rankings_order_correctly() {
		// Ten voters averaging 1.0, versus two averaging 5.0.
		$low  = $this->make_rated_post( 10, 10 );
		$high = $this->make_rated_post( 2, 10 );

		// %POST_ID% is unambiguous; permalinks vary with the rewrite rules.
		$options                              = WP_PostRatings_Options::get();
		$options['templates']['highestrated'] = '<li>[%POST_ID%]</li>';
		$options['templates']['mostrated']    = '<li>[%POST_ID%]</li>';
		WP_PostRatings_Options::update( $options );

		$this->assertSame(
			array( $high, $low ),
			$this->ranked_ids( get_highest_rated( '', 0, 10, 0, false ) ),
			'highest rated did not lead with the better average'
		);

		$this->assertSame(
			array( $low, $high ),
			$this->ranked_ids( get_lowest_rated( '', 0, 10, 0, false ) ),
			'lowest rated did not lead with the worse average'
		);

		$this->assertSame(
			array( $low, $high ),
			$this->ranked_ids( get_most_rated( '', 0, 10, 0, false ) ),
			'most rated did not lead with the higher vote count'
		);
	}

	/**
	 * Pull the post ids out of a rendered ranking, in order.
	 *
	 * @param string $output Rendered list.
	 *
	 * @return array
	 */
	private function ranked_ids( $output ) {
		preg_match_all( '/\[(\d+)\]/', $output, $matches );

		return array_map( 'intval', $matches[1] );
	}

	/**
	 * A list with nothing to show says so rather than emitting an empty list.
	 *
	 * @return void
	 */
	public function test_an_empty_ranking_reports_na() {
		$this->assertStringContainsString( 'N/A', get_highest_rated( 'nonexistent_type', 0, 10, 0, false ), 'An empty ranking says so rather than rendering an empty list.' );
	}

	/**
	 * A category filter with no terms cannot build "IN ()".
	 *
	 * @return void
	 */
	public function test_an_empty_term_list_is_safe() {
		$this->assertStringContainsString( 'N/A', get_highest_rated_category( array(), '', 0, 10, 0, false ), 'An empty term list is safe.' );
		$this->assertStringContainsString( 'N/A', get_highest_rated_category( 0, '', 0, 10, 0, false ), 'And so is a zero where the list should be.' );
	}

	/**
	 * The minimum-votes floor is applied.
	 *
	 * @return void
	 */
	public function test_minimum_votes_filters_the_list() {
		$this->make_rated_post( 1, 5 );

		$this->assertStringContainsString( 'N/A', get_highest_rated( '', 50, 10, 0, false ), 'A minimum nothing reaches leaves the list empty.' );
	}

	/**
	 * The total vote count adds up.
	 *
	 * @return void
	 */
	public function test_the_vote_total_adds_up() {
		$this->make_rated_post( 4, 18 );
		$this->make_rated_post( 6, 20 );

		wp_cache_flush();

		$this->assertSame( 10, (int) get_ratings_users( false ), 'The site total is every vote added up.' );
	}

	// --- a broken scale on the front end ----------------------------------

	/**
	 * A stored scale of zero neither fatals nor reaches the markup.
	 *
	 * The percentage divides by the scale, so on PHP 8 a zero is a
	 * DivisionByZeroError on any rated post -- and on PHP 7 it was an INF that
	 * carried on and wrote bestRating="0" into the structured data, which Search
	 * Console rejects. The migration repairs the stored value of an install that
	 * carried one across from 1.x; this is the row that got there some other
	 * way.
	 *
	 * @return void
	 */
	public function test_a_zero_scale_does_not_reach_the_structured_data() {
		$post_id = $this->make_rated_post( 4, 18 );

		// Written past update() on purpose: sanitize() would refuse it, which is
		// the whole reason a row in this state is worth a test.
		update_option(
			WP_PostRatings_Options::OPTION,
			array_merge(
				WP_PostRatings_Options::get(),
				array(
					'max'         => 0,
					'schema_type' => 'Product',
				)
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		$rendered = WP_PostRatings_Template::expand( '%RATINGS_IMAGES%', $post_id );

		$this->assertStringNotContainsString( 'bestRating', $rendered, 'a one point scale still claimed a best rating' );
		$this->assertStringNotContainsString( 'aggregateRating', $rendered, 'an aggregate rating was published with nothing to aggregate against' );
	}

	/**
	 * A scale the site does have is published as the best rating.
	 *
	 * @return void
	 */
	public function test_the_scale_is_the_best_rating() {
		$post_id = $this->make_rated_post( 4, 18 );

		$this->set_options( array( 'schema_type' => 'Product' ) );
		$this->go_to( get_permalink( $post_id ) );

		$rendered = WP_PostRatings_Template::expand( '%RATINGS_IMAGES%', $post_id );

		$this->assertStringContainsString( '<meta itemprop="bestRating" content="5" />', $rendered, 'the best rating did not follow the scale' );
	}
}
