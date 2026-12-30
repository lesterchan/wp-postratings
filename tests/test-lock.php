<?php
/**
 * Tests for the vote lock.
 *
 * WP-Polls takes the same database lock around a vote, and tests it the same way.
 *
 * @package WP-PostRatings
 */

/**
 * The per-post lock around a rating.
 *
 * @covers WP_PostRatings_Rating::acquire_lock
 * @covers WP_PostRatings_Rating::release_lock
 * @covers WP_PostRatings_Rating::lock_name
 * @covers WP_PostRatings_Rating::process_vote
 */
class WP_PostRatings_Lock_Test extends WP_PostRatings_TestCase {

	/**
	 * The lock is named per site and per post, within MySQL's limit.
	 *
	 * The server shares lock names between every database on it, so a name built
	 * from ids alone would let one site refuse another's votes.
	 *
	 * @return void
	 */
	public function test_lock_names_are_unique_per_site_and_post() {
		global $wpdb;

		$first = WP_PostRatings_Rating::lock_name( 1 );

		$this->assertSame( $first, WP_PostRatings_Rating::lock_name( 1 ), 'Every request for one post asks for the same lock.' );
		$this->assertNotSame( $first, WP_PostRatings_Rating::lock_name( 2 ), 'Two posts get two locks.' );
		$this->assertStringStartsWith( 'wp_postratings_', $first, 'Named for the plugin.' );
		$this->assertLessThanOrEqual( 64, strlen( $first ), 'MySQL refuses a longer name.' );

		$prefix       = $wpdb->prefix;
		$wpdb->prefix = 'another_site_';
		$other        = WP_PostRatings_Rating::lock_name( 1 );
		$wpdb->prefix = $prefix;

		$this->assertNotSame( $first, $other, 'Two sites on one database server get two locks.' );
	}

	/**
	 * Only one connection holds the lock, and the next one gets it on release.
	 *
	 * @return void
	 */
	public function test_the_lock_is_exclusive_until_released() {
		$other = $this->other_connection();
		$name  = WP_PostRatings_Rating::lock_name( 1 );
		$lock  = WP_PostRatings_Rating::acquire_lock( 1 );

		$this->assertSame( $name, $lock, 'Acquiring the lock hands back its name.' );
		$this->assertSame( '0', $this->take_lock( $other, $name ), 'A second visitor is refused while it is held.' );

		$this->assertTrue( WP_PostRatings_Rating::release_lock( $lock ), 'Releasing a held lock reports success.' );
		$this->assertSame( '1', $this->take_lock( $other, $name ), 'And the next visitor can have it.' );
		$this->assertFalse( WP_PostRatings_Rating::acquire_lock( 1 ), 'Which refuses everybody else in turn.' );

		$other->close();
	}

	/**
	 * Releasing a lock that was never taken reports failure.
	 *
	 * @return void
	 */
	public function test_releasing_a_lock_that_is_not_held_is_refused() {
		$this->assertFalse( WP_PostRatings_Rating::release_lock( false ), 'The answer to a refused acquire is not a lock.' );
		$this->assertFalse( WP_PostRatings_Rating::release_lock( '' ), 'Nor is an empty name.' );
		$this->assertFalse( WP_PostRatings_Rating::release_lock( WP_PostRatings_Rating::lock_name( 1 ) ), 'Nor is a lock nobody took.' );
	}

	/**
	 * A counted rating and a refused one both give the lock back.
	 *
	 * @return void
	 */
	public function test_voting_leaves_no_lock_behind() {
		$post_id = $this->make_rated_post( 0, 0 );
		$name    = WP_PostRatings_Rating::lock_name( $post_id );

		$this->set_options( array( 'allowtorate' => 2 ) );
		$this->set_options( array( 'check_method' => 2 ) );

		$this->cast_vote( $post_id, 4 );

		$other = $this->other_connection();
		$this->assertSame( '1', $this->take_lock( $other, $name ), 'A counted rating gives the lock back.' );
		$other->close();

		$this->assertStringContainsString( 'Already Rated', $this->cast_vote( $post_id, 4 ), 'Refused by the repeat check, not by the lock.' );

		$other = $this->other_connection();
		$this->assertSame( '1', $this->take_lock( $other, $name ), 'A refused rating gives it back as well.' );
		$other->close();
	}

	/**
	 * A vote that cannot take the lock is refused rather than double counted.
	 *
	 * @return void
	 */
	public function test_a_vote_that_cannot_lock_is_refused() {
		$post_id = $this->make_rated_post( 0, 0 );

		$this->set_options( array( 'allowtorate' => 2 ) );
		$this->set_options( array( 'check_method' => 0 ) );

		$other = $this->other_connection();
		$this->take_lock( $other, WP_PostRatings_Rating::lock_name( $post_id ) );

		$output = $this->cast_vote( $post_id, 4 );

		$other->close();

		$this->assertStringContainsString( 'Unable to obtain lock', $output, 'A vote that cannot take the lock says so.' );
		$this->assertSame( 0, (int) get_post_meta( $post_id, 'ratings_users', true ), 'And records nothing.' );
	}

	/**
	 * A second database connection, which is what another request has.
	 *
	 * MySQL lets one connection take the same lock twice, so contention cannot be
	 * shown on $wpdb alone.
	 *
	 * @return wpdb
	 */
	private function other_connection() {
		return new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	}

	/**
	 * Try to take a named lock on a given connection.
	 *
	 * @param wpdb   $connection Connection to take it on.
	 * @param string $name       Lock name.
	 *
	 * @return string|null '1' when taken, '0' when another connection holds it.
	 */
	private function take_lock( $connection, $name ) {
		return $connection->get_var( $connection->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) );
	}

	/**
	 * Cast a vote through the endpoint's testable half.
	 *
	 * @param int $post_id Post to rate.
	 * @param int $rate    Position on the scale.
	 *
	 * process_vote() throws on a refusal now rather than returning the reason,
	 * so this catches and hands the message back -- which is what every caller
	 * here was already asserting on.
	 *
	 * @return string
	 */
	private function cast_vote( $post_id, $rate ) {
		try {
			return WP_PostRatings_Rating::process_vote( $post_id, $rate );
		} catch ( InvalidArgumentException $e ) {
			return $e->getMessage();
		}
	}
}
