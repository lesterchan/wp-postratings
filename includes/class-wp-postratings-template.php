<?php
/**
 * WP-PostRatings class-wp-postratings-template.php
 *
 * @package WP-PostRatings
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the rating markup and expands the %TOKEN% templates.
 *
 * @since 2.0.0
 */
class WP_PostRatings_Template {

	/**
	 * Where a glyph's colours come from.
	 *
	 * Three surfaces draw the same shapes and disagree about this, which is why
	 * it is a parameter rather than something each renderer decides:
	 *
	 * - STORED, the front end: the colours the site saved for this rating.
	 * - BUILTIN, the shape picker: the colours a shape has before anybody
	 *   chooses any, so the rows differ only by shape.
	 * - NONE, the settings table: no colours at all, because the cell around
	 *   each preview carries the ones being edited and has to win.
	 *
	 * @var string
	 */
	const COLORS_STORED  = 'stored';
	const COLORS_BUILTIN = 'builtin';
	const COLORS_NONE    = 'none';

	/**
	 * Whether anything on this request has rendered rating markup.
	 *
	 * @var bool
	 */
	private static $needs_assets = false;

	/**
	 * Whether the front end stylesheet and script should be enqueued.
	 *
	 * @return bool
	 */
	public static function needs_assets() {
		return self::$needs_assets;
	}

	/**
	 * Ask for the front end assets on this request.
	 *
	 * Anything emitting rating markup must come through here. expand() covers
	 * the template tags, the shortcode, the block, the widget and the stats
	 * lists; the comment author strip asks on its own because it expands no
	 * template, and its shapes are CSS masks from the same stylesheet.
	 *
	 * @return void
	 */
	public static function request_assets() {
		self::$needs_assets = true;
	}

	/**
	 * Echo markup this plugin built itself.
	 *
	 * The one place the plugin prints rendered markup, and therefore the one
	 * place the escaping sniff has to be told about it. The rating markup is
	 * assembled here attribute by attribute with esc_attr() and esc_html(), and
	 * it carries inline custom properties holding an SVG mask as a data URI --
	 * which safecss_filter_attr() strips, so running it back through wp_kses()
	 * on the way out would leave every rating invisible. The widget hands its
	 * sidebar chrome through here for the same reason: escaping a theme's
	 * before_widget prints the wrapper instead of opening it.
	 *
	 * @param string $html Markup built by this plugin.
	 *
	 * @return void
	 */
	public static function render( $html ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup built and escaped piece by piece above; see the note on this method.
		echo $html;
	}

	/**
	 * What a given visitor should be shown inside a rating's wrapper.
	 *
	 * Three outcomes -- the read-only result, the refusal, or the control --
	 * and which one applies depends on the visitor rather than the post: the
	 * cookie, the IP or the username the check method matches on. It is
	 * therefore decided per request and cannot be cached with the page.
	 *
	 * Both callers need the same answer. the_ratings() renders it into the
	 * page; the REST read route hands it to a client correcting a page that
	 * was rendered for somebody else. Two copies of a three-way branch would
	 * drift, and drift here means a visitor shown a control that will not
	 * accept their vote.
	 *
	 * The nonce comes back beside the markup because only the third outcome
	 * has one, and the caller has no other way to tell which outcome it got.
	 *
	 * @since 2.1.0
	 *
	 * @param int $post_id Post being rendered.
	 *
	 * @return array{html: string, nonce: string} Inner markup, and the vote nonce or ''.
	 */
	public static function block( $post_id ) {
		$post_id = (int) $post_id;

		if ( WP_PostRatings_Rating::has_rated( $post_id ) ) {
			return array(
				'html'  => the_ratings_results( $post_id ),
				'nonce' => '',
			);
		}

		if ( ! WP_PostRatings_Rating::can_rate() ) {
			return array(
				'html'  => the_ratings_results( $post_id, 0, 0, 0, 1 ),
				'nonce' => '',
			);
		}

		return array(
			'html'  => the_ratings_vote( $post_id ),
			'nonce' => wp_create_nonce( 'wp_postratings_' . $post_id . '-nonce' ),
		);
	}

	/**
	 * Resolve a stored name to a shape.
	 *
	 * Installs that have not run the 2.0.0 migration yet still store an image
	 * folder name, so both are accepted and anything unrecognised falls back to
	 * stars. Rendering therefore stays correct at every step of the upgrade
	 * rather than only once the option has been rewritten.
	 *
	 * @param string $name Shape name, or a pre-2.0.0 image set name.
	 *
	 * @return string
	 */
	public static function resolve_shape( $name ) {
		$name = (string) $name;

		return WP_PostRatings_Shapes::get( $name ) ? $name : WP_PostRatings_Shapes::from_legacy( $name );
	}

	/**
	 * Resolve a name only if it is one the plugin recognises.
	 *
	 * The rendering fallback above is deliberately forgiving, because a page
	 * should still draw something. Anything that *accepts* a value needs the
	 * strict answer instead, and both the settings sanitizer and the rating
	 * fields endpoint use this one so they cannot disagree about what exists --
	 * which is precisely how the "numbers" set came to be offered by the screen
	 * and rejected on save.
	 *
	 * @param string $name Shape name, or a pre-2.0.0 image set name.
	 *
	 * @return string Shape name, or '' when unrecognised.
	 */
	public static function resolve_shape_strict( $name ) {
		$name = trim( (string) $name );

		if ( WP_PostRatings_Shapes::get( $name ) ) {
			return $name;
		}

		return array_key_exists( $name, WP_PostRatings_Shapes::legacy_map() )
			? WP_PostRatings_Shapes::from_legacy( $name )
			: '';
	}

	/**
	 * Inline custom properties carrying the shape's mask.
	 *
	 * The mask travels on the element rather than in the stylesheet so a site
	 * can register a shape through wp_postratings_shapes without also having to
	 * enqueue CSS for it.
	 *
	 * @param string $shape Shape name.
	 *
	 * @return string
	 */
	private static function shape_style( $shape ) {
		// No mask, so no custom property: emitting url() around an empty data
		// URI is a parse error, and the browser drops the whole declaration.
		if ( WP_PostRatings_Shapes::is_numeric_shape( $shape ) ) {
			return '';
		}

		if ( WP_PostRatings_Shapes::is_updown( $shape ) ) {
			return '--wp-postratings-shape-up:url(' . WP_PostRatings_Shapes::data_uri( $shape, 'up' ) . ');' .
				'--wp-postratings-shape-down:url(' . WP_PostRatings_Shapes::data_uri( $shape, 'down' ) . ')';
		}

		return '--wp-postratings-shape:url(' . WP_PostRatings_Shapes::data_uri( $shape ) . ')';
	}

	/**
	 * The classes a rating surface carries for its shape.
	 *
	 * A numeric scale is marked by type as well as by name, because the
	 * stylesheet has to reach any numeric shape rather than only the one this
	 * plugin ships: a site registering its own through wp_postratings_shapes
	 * gets a name of its own, and rules keyed to that name would miss it.
	 *
	 * @param string $shape Shape name, already resolved.
	 *
	 * @return string
	 */
	private static function shape_classes( $shape ) {
		$classes = 'wp-postratings-shape-' . $shape;

		return WP_PostRatings_Shapes::is_numeric_shape( $shape ) ? $classes . ' wp-postratings-numeric' : $classes;
	}

	/**
	 * How much of the strip reads as filled, as a percentage.
	 *
	 * Replaces the half-image rounding the GIF sets forced: an average of 3.7
	 * out of 5 renders as 74% rather than being snapped to 3.5.
	 *
	 * @param float $rating Rating to display.
	 * @param int   $max    Top of the scale.
	 *
	 * @return float
	 */
	public static function fill_percentage( $rating, $max ) {
		$max = (float) $max;

		if ( $max <= 0 ) {
			return 0.0;
		}

		return max( 0.0, min( 100.0, round( ( (float) $rating / $max ) * 100, 2 ) ) );
	}

	/**
	 * One row of shapes.
	 *
	 * @param int    $count    Number of shapes.
	 * @param string $extra    Extra style for each item.
	 * @param bool   $numbered Whether each shape is drawn as its own position.
	 *
	 * @return string
	 */
	private static function row( $count, $extra = '', $numbered = false ) {
		$style = '' !== $extra ? ' style="' . esc_attr( $extra ) . '"' : '';
		$count = max( 0, (int) $count );

		if ( ! $numbered ) {
			$item = '<i class="wp-postratings-item"' . $style . '></i>';

			return '<span class="wp-postratings-row">' . str_repeat( $item, $count ) . '</span>';
		}

		// The one row that is not a repeat. Every other shape is one mask
		// repeated, so str_repeat() was the whole of it; a numeric scale draws
		// a different glyph at every position, which is the reason it could not
		// be registered as an ordinary shape in the first place.
		$items = '';

		for ( $i = 1; $i <= $count; $i++ ) {
			$items .= '<i class="wp-postratings-item"' . $style . '>' . esc_html( number_format_i18n( $i ) ) . '</i>';
		}

		return '<span class="wp-postratings-row">' . $items . '</span>';
	}

	/**
	 * The one glyph an up/down rating is shown as.
	 *
	 * An up/down set is not a one-point-out-of-two scale, it is a pair of
	 * opposing actions, so a rating on one is a direction rather than a
	 * position. Drawing it as a strip of $max glyphs is what produced two
	 * thumbs up for a two step shape: the strip repeats one shape $max times,
	 * and for an up/down set that shape is the up one.
	 *
	 * @param string $shape     Shape name, already resolved.
	 * @param string $direction Either 'up' or 'down'.
	 * @param string $image_alt Text describing the rating.
	 * @param string $colors    One of the COLORS_* constants.
	 *
	 * @return string
	 */
	private static function single_glyph( $shape, $direction, $image_alt, $colors = self::COLORS_STORED ) {
		$style = self::style_for(
			$shape,
			'up' === $direction ? 2 : 1,
			array( '--wp-postratings-shape:var(--wp-postratings-shape-' . $direction . ')' ),
			$colors
		);

		// A single glyph in normal flow, not the track-and-fill overlay: the fill
		// layer is absolutely positioned, so on its own it leaves the strip with
		// no intrinsic size and nothing renders.
		return '<span class="wp-postratings-strip wp-postratings-single wp-postratings-shape-' . esc_attr( $shape ) . '"' .
			' style="' . esc_attr( $style ) . '"' .
			( '' !== $image_alt ? ' role="img" aria-label="' . esc_attr( $image_alt ) . '"' : ' aria-hidden="true"' ) .
			'>' . self::row( 1 ) . '</span>';
	}

	/**
	 * Which way an up/down rating went, if it went either way.
	 *
	 * Zero is not a direction. Testing `> 0` for up and treating everything else
	 * as down made a tie -- one up vote and one down vote, average zero -- render
	 * as a thumbs down, and did the same to a post with no votes at all.
	 *
	 * @param float $rating Signed rating, where down is negative and up positive.
	 *
	 * @return string 'up', 'down', or '' when the rating names neither.
	 */
	private static function updown_direction( $rating ) {
		$rating = (float) $rating;

		if ( 0.0 === $rating ) {
			return '';
		}

		return $rating > 0 ? 'up' : 'down';
	}

	/**
	 * An up/down rating with no verdict: both glyphs, neither of them lit.
	 *
	 * The alternative was to pick a side anyway, which is what a `> 0` test does
	 * -- and picking one is a claim the data does not support. Showing the pair
	 * unlit says what is true: this post is rated up or down, and it is currently
	 * neither.
	 *
	 * @param string $shape     Shape name, already resolved.
	 * @param string $image_alt Text describing the rating.
	 *
	 * @return string
	 */
	private static function undecided_pair( $shape, $image_alt ) {
		$items = '';

		foreach ( array( 'up', 'down' ) as $direction ) {
			$items .= '<i class="wp-postratings-item" style="' .
				esc_attr( '--wp-postratings-shape:var(--wp-postratings-shape-' . $direction . ')' ) .
				'"></i>';
		}

		// No step, so no per-rating colour: there is no rating to take one from.
		// The stylesheet paints an undecided pair in the unrated colour.
		return '<span class="wp-postratings-strip wp-postratings-undecided wp-postratings-shape-' . esc_attr( $shape ) . '"' .
			' style="' . esc_attr( self::style_for( $shape ) ) . '"' .
			( '' !== $image_alt ? ' role="img" aria-label="' . esc_attr( $image_alt ) . '"' : ' aria-hidden="true"' ) .
			'><span class="wp-postratings-row">' . $items . '</span></span>';
	}

	/**
	 * The inline style a rating surface carries.
	 *
	 * The single place a rating's appearance is composed. There are four
	 * renderers -- the read-only strip, the single glyph a comment or a settings
	 * preview shows, the up/down buttons and the scale's radios -- and each used
	 * to build this string itself. That is exactly how the settings preview
	 * stayed orange after every other surface had learned about per-rating
	 * colours: the colour was added to one renderer and forgotten in another,
	 * and nothing could notice, because each was correct on its own terms.
	 *
	 * @param string $shape  Shape name, already resolved.
	 * @param int    $step   Position on the scale, or 0 for no particular step.
	 * @param array  $extra  Further declarations, already built.
	 * @param string $colors One of the COLORS_* constants.
	 *
	 * @return string
	 */
	private static function style_for( $shape, $step = 0, array $extra = array(), $colors = self::COLORS_STORED ) {
		$declarations = array();

		if ( '' !== $shape ) {
			$declarations[] = self::shape_style( $shape );
		}

		if ( $step > 0 && self::COLORS_NONE !== $colors ) {
			$declarations[] = self::rating_color_style( $step, $shape, $colors );
		}

		foreach ( $extra as $declaration ) {
			$declarations[] = $declaration;
		}

		return implode( ';', array_filter( $declarations ) );
	}

	/**
	 * The colour a given rating is shown in, if it has one of its own.
	 *
	 * Empty means "use the rated colour", which is what the stylesheet already
	 * does, so nothing is emitted and the site-wide setting stands.
	 *
	 * The step is the rating rounded to the nearest whole one, because that is
	 * what the scale actually offers: a 3.4 average is drawn as three lit
	 * glyphs and a partial fourth, and it is the third step's colour that the
	 * reader is looking at. On a two step up/down set that makes step 1 the
	 * down vote and step 2 the up vote, which is the case this exists for.
	 *
	 * @param float  $rating Rating being displayed.
	 * @param string $shape  Shape being drawn, or '' for the one the site saved.
	 * @param string $colors One of the COLORS_* constants.
	 *
	 * @return string CSS declarations, or '' to leave the built-in colours alone.
	 */
	public static function rating_color_style( $rating, $shape = '', $colors = self::COLORS_STORED ) {
		$step = (int) round( (float) $rating );

		if ( $step < 1 ) {
			return '';
		}

		/*
		 * The shape being drawn, not the shape that is saved.
		 *
		 * These are the same thing on the front end and different on the
		 * settings screen, which draws shapes the site has not chosen: the
		 * picker previews all of them, and switching type rebuilds the table
		 * before anything is saved. Reading the saved shape here asked whether
		 * the site's rating is an up/down pair when the question was whether
		 * this glyph is, so a pair of thumbs previewed under a saved star scale
		 * got the scale's colour and came out orange.
		 */
		$shape = self::resolve_shape( '' !== $shape ? $shape : (string) WP_PostRatings_Options::get( 'shape' ) );

		// Both colours, not just the rated one. A step that sets neither, and has
		// no built-in of its own, emits nothing and the stylesheet decides.
		$properties = array(
			'color'     => '--wp-postratings-color-on',
			'color_off' => '--wp-postratings-color-off',
		);

		$declarations = array();

		foreach ( $properties as $key => $property ) {
			$color = self::COLORS_BUILTIN === $colors
				? WP_PostRatings_Options::builtin_color( $step, $key, $shape )
				: WP_PostRatings_Options::rating_color( $step, $key, $shape );

			if ( '' !== $color ) {
				$declarations[] = $property . ':' . $color;
			}
		}

		return implode( ';', $declarations );
	}

	/**
	 * The read-only rating strip.
	 *
	 * @param int    $ratings_custom Unused since 2.0.0; kept for the signature.
	 * @param int    $ratings_max    Number of points on the scale.
	 * @param float  $post_rating    Rating to display.
	 * @param string $shape          Shape name, or a pre-2.0.0 image set name.
	 * @param string $image_alt      Text describing the rating.
	 * @param int    $insert_half    Unused since 2.0.0; the fill is a percentage.
	 *
	 * @return string
	 */
	public static function ratings_images( $ratings_custom, $ratings_max, $post_rating, $shape, $image_alt, $insert_half = 0 ) {
		unset( $ratings_custom, $insert_half );

		$shape       = self::resolve_shape( $shape );
		$ratings_max = max( 1, (int) $ratings_max );
		/**
		 * Filters the accessible label describing a displayed rating.
		 *
		 * @since 1.84
		 *
		 * @param string $image_alt Text such as "4 votes, average: 3.70 out of 5".
		 */
		$image_alt = apply_filters( 'wp_postratings_ratings_image_alt', $image_alt );
		if ( WP_PostRatings_Shapes::is_updown( $shape ) ) {
			/*
			 * Which side won, not how far along a scale.
			 *
			 * An up/down vote is stored signed -- down is -1 and up is +1 -- so
			 * the average runs from -1 to +1 and zero is the dividing line. It is
			 * not a scale of two, and testing it against a scale's midpoint would
			 * read every average below 1.5 as a down vote, including a clear win
			 * for up.
			 *
			 * Zero is neither side, so it gets the unlit pair rather than a
			 * thumbs down.
			 */
			$direction = self::updown_direction( $post_rating );

			return '' === $direction
				? self::undecided_pair( $shape, $image_alt )
				: self::single_glyph( $shape, $direction, $image_alt );
		}

		$fill = self::fill_percentage( $post_rating, $ratings_max );

		$style = self::style_for( $shape, (int) round( (float) $post_rating ), array( '--wp-postratings-fill:' . $fill . '%' ) );

		return self::strip( $shape, $ratings_max, $style, $image_alt );
	}

	/**
	 * The track-and-fill markup a scale is drawn with.
	 *
	 * @param string $shape     Shape name, already resolved.
	 * @param int    $steps     Number of points on the scale.
	 * @param string $style     Inline style the strip carries.
	 * @param string $image_alt Accessible label, or '' to hide the strip.
	 *
	 * @return string
	 */
	private static function strip( $shape, $steps, $style, $image_alt ) {
		$item_style = '';
		$numbered   = WP_PostRatings_Shapes::is_numeric_shape( $shape );

		$html  = '<span class="wp-postratings-strip ' . esc_attr( self::shape_classes( $shape ) ) . '"';
		$html .= ' style="' . esc_attr( $style ) . '"';
		$html .= '' !== $image_alt ? ' role="img" aria-label="' . esc_attr( $image_alt ) . '"' : ' aria-hidden="true"';
		$html .= '>';
		$html .= '<span class="wp-postratings-track" aria-hidden="true">' . self::row( $steps, $item_style, $numbered ) . '</span>';
		$html .= '<span class="wp-postratings-fill" aria-hidden="true">' . self::row( $steps, $item_style, $numbered ) . '</span>';
		$html .= '</span>';

		return $html;
	}

	/**
	 * One shape as the picker shows it, in its built-in colours.
	 *
	 * The picker asks which shape, and nothing else, so every row has to differ
	 * only by shape: the same number of steps and the same colours throughout.
	 * Drawing them at the site's own scale and colours made a three step set
	 * look shorter than a five step one and made a pair of thumbs orange,
	 * because the colours saved for a five star scale are still in the row when
	 * the shape being previewed is not that scale.
	 *
	 * @param string $shape Shape name.
	 * @param int    $steps Points to draw a scale with; ignored by an up/down pair.
	 *
	 * @return string
	 */
	public static function shape_preview( $shape, $steps ) {
		$shape = self::resolve_shape( $shape );

		if ( WP_PostRatings_Shapes::is_updown( $shape ) ) {
			return self::single_glyph( $shape, 'up', '', self::COLORS_BUILTIN ) .
				self::single_glyph( $shape, 'down', '', self::COLORS_BUILTIN );
		}

		// Filled to 60% so the preview shows both states at once.
		$style = self::style_for( $shape, 0, array( '--wp-postratings-fill:60%' ), self::COLORS_BUILTIN );

		return self::strip( $shape, max( 1, (int) $steps ), $style, '' );
	}

	/**
	 * One row of the settings table's rating preview.
	 *
	 * Shape only, no colour: the cell around this carries both custom
	 * properties, built from the two colour inputs in the same row, and the
	 * script repaints them as the picker moves. A colour emitted here would sit
	 * on the inner element and win, which is how a row that had a colour saved
	 * stopped following its own swatch.
	 *
	 * @param string $shape Shape name.
	 * @param int    $steps Points on the scale.
	 * @param int    $step  Position this row is for, counting from one.
	 *
	 * @return string
	 */
	public static function step_preview( $shape, $steps, $step ) {
		$shape = self::resolve_shape( $shape );
		$step  = max( 1, (int) $step );

		if ( WP_PostRatings_Shapes::is_updown( $shape ) ) {
			return self::single_glyph( $shape, 2 === $step ? 'up' : 'down', '', self::COLORS_NONE );
		}

		$steps = max( 1, (int) $steps );
		$style = self::style_for(
			$shape,
			0,
			array( '--wp-postratings-fill:' . self::fill_percentage( $step, $steps ) . '%' ),
			self::COLORS_NONE
		);

		return self::strip( $shape, $steps, $style, '' );
	}

	/**
	 * The clickable rating control.
	 *
	 * A scale is a radio group inside a fieldset, so it announces as one
	 * control and arrow keys move between the values. Before 2.0.0 each point
	 * was a separate image carrying role="button", which a screen reader read
	 * as five unrelated buttons.
	 *
	 * An up/down set is a pair of buttons instead, because it is two opposing
	 * actions rather than one value out of several.
	 *
	 * @param int    $post_id        Post being rated.
	 * @param int    $ratings_custom Unused since 2.0.0; kept for the signature.
	 * @param int    $ratings_max    Number of points on the scale.
	 * @param float  $post_rating    The score so far, drawn as the resting state.
	 * @param string $shape          Shape name, or a pre-2.0.0 image set name.
	 * @param string $image_alt      Unused since 2.0.0; each value labels itself.
	 * @param int    $insert_half    Unused since 2.0.0.
	 * @param array  $ratings_texts  Per-value labels.
	 *
	 * @return string
	 */
	public static function ratings_images_vote( $post_id, $ratings_custom, $ratings_max, $post_rating, $shape, $image_alt, $insert_half, $ratings_texts ) {
		unset( $ratings_custom, $image_alt, $insert_half );

		$shape         = self::resolve_shape( $shape );
		$post_id       = (int) $post_id;
		$ratings_max   = max( 1, (int) $ratings_max );
		$ratings_texts = (array) $ratings_texts;

		if ( WP_PostRatings_Shapes::is_updown( $shape ) ) {
			return self::updown_control( $post_id, $shape, self::style_for( $shape ), $ratings_texts );
		}

		// The score so far is the control's resting state, so a visitor sees what
		// the post already scored rather than an empty scale beside text saying it
		// averages 3.15. Each step carries its own share of it -- see the note on
		// step_fill_percentage() for why it is not one strip over the row.
		return self::scale_control( $post_id, $shape, self::style_for( $shape ), $ratings_max, $ratings_texts, (float) $post_rating );
	}

	/**
	 * How much of one step on the scale the score so far fills.
	 *
	 * A share per shape rather than one percentage for the row, because a strip
	 * laid over the row has to assume the row's geometry and cannot: a theme that
	 * puts padding on a label moves that label's glyph and nothing the strip knows
	 * about, and the two grids come apart. Asking each glyph how full it is makes
	 * alignment a non-question.
	 *
	 * 3.15 of 5 fills the first three steps, 15% of the fourth and none of the
	 * fifth.
	 *
	 * @param float $rating The score so far.
	 * @param int   $step   Which point on the scale, from 1.
	 *
	 * @return float Percentage, 0 to 100.
	 */
	private static function step_fill_percentage( $rating, $step ) {
		$share = ( (float) $rating - ( (int) $step - 1 ) ) * 100;

		return max( 0.0, min( 100.0, round( $share, 2 ) ) );
	}

	/**
	 * A scale, as a radio group.
	 *
	 * The values are emitted highest first so a plain sibling combinator can
	 * light everything below the hovered one, which is what lets the hover
	 * behaviour be CSS rather than JavaScript rewriting image sources.
	 *
	 * @param int    $post_id       Post being rated.
	 * @param string $shape         Shape name.
	 * @param string $style         Inline custom properties.
	 * @param int    $ratings_max   Number of points.
	 * @param array  $ratings_texts Per-value labels.
	 * @param float  $fill          The score so far, shared out across the steps.
	 *
	 * @return string
	 */
	private static function scale_control( $post_id, $shape, $style, $ratings_max, $ratings_texts, $fill = 0.0 ) {
		// A <span>, not a <fieldset>: the [ratings] shortcode wraps its output in
		// a <span>, which is phrasing content, and the parser hoists any flow
		// element straight back out of it -- leaving the control outside its own
		// container. role="radiogroup" with a label is equivalent for assistive
		// technology and nests legally.
		$html  = '<span class="wp-postratings-vote wp-postratings-scale ' . esc_attr( self::shape_classes( $shape ) ) . '"';
		$html .= ' style="' . esc_attr( $style ) . '" data-post-id="' . esc_attr( $post_id ) . '"';
		$html .= ' role="radiogroup" aria-label="' . esc_attr__( 'Rate this post', 'wp-postratings' ) . '">';

		for ( $i = $ratings_max; $i >= 1; $i-- ) {
			if ( isset( $ratings_texts[ $i - 1 ] ) && '' !== $ratings_texts[ $i - 1 ] ) {
				$label = (string) $ratings_texts[ $i - 1 ];
			} else {
				/* translators: %s: position on the rating scale. */
				$label = sprintf( _n( '%s Star', '%s Stars', $i, 'wp-postratings' ), number_format_i18n( $i ) );
			}

			$id = 'wp-postratings-' . $post_id . '-' . $i;

			$html .= '<input type="radio" id="' . esc_attr( $id ) . '"';
			$html .= ' name="wp-postratings-' . esc_attr( $post_id ) . '"';
			$html .= ' value="' . esc_attr( $i ) . '" data-rating="' . esc_attr( $i ) . '" />';
			// Each step carries its own colours, for the reason given in
			// updown_control(): every step of the scale is on screen at once. It
			// carries its share of the score so far with them.
			$label_style = self::style_for( '', $i, array( '--wp-postratings-step-fill:' . self::step_fill_percentage( $fill, $i ) . '%' ) );

			$html .= '<label for="' . esc_attr( $id ) . '"';
			$html .= '' !== $label_style ? ' style="' . esc_attr( $label_style ) . '"' : '';
			$html .= '>';

			/*
			 * The digit is hidden from assistive technology, and has to be.
			 *
			 * The label's own text is the radio's accessible name, and every
			 * other shape contributes nothing to it because the glyph is an
			 * empty element carrying a mask. A numeric glyph is real text, so
			 * left exposed it is read as part of the name and every value on
			 * the scale announces itself twice -- "3 3 Stars".
			 */
			$glyph = WP_PostRatings_Shapes::is_numeric_shape( $shape )
				? '<i class="wp-postratings-item" aria-hidden="true">' . esc_html( number_format_i18n( $i ) ) . '</i>'
				: '<i class="wp-postratings-item"></i>';

			$html .= $glyph . '<span>' . esc_html( $label ) . '</span>';
			$html .= '</label>';
		}

		return $html . '</span>';
	}

	/**
	 * An up/down pair, as two buttons.
	 *
	 * @param int    $post_id       Post being rated.
	 * @param string $shape         Shape name.
	 * @param string $style         Inline custom properties.
	 * @param array  $ratings_texts Per-value labels.
	 *
	 * @return string
	 */
	private static function updown_control( $post_id, $shape, $style, $ratings_texts ) {
		$down = isset( $ratings_texts[0] ) && '' !== $ratings_texts[0]
			? (string) $ratings_texts[0]
			: __( 'Vote Down', 'wp-postratings' );

		$up = isset( $ratings_texts[1] ) && '' !== $ratings_texts[1]
			? (string) $ratings_texts[1]
			: __( 'Vote Up', 'wp-postratings' );

		$html  = '<span class="wp-postratings-vote wp-postratings-updown wp-postratings-shape-' . esc_attr( $shape ) . '"';
		$html .= ' style="' . esc_attr( $style ) . '" data-post-id="' . esc_attr( $post_id ) . '"';
		$html .= ' role="group" aria-label="' . esc_attr__( 'Vote on this post', 'wp-postratings' ) . '">';

		$buttons = array(
			array( 'up', 2, $up, '--wp-postratings-shape:var(--wp-postratings-shape-up)' ),
			array( 'down', 1, $down, '--wp-postratings-shape:var(--wp-postratings-shape-down)' ),
		);

		foreach ( $buttons as $button ) {
			list( $direction, $value, $label, $item_style ) = $button;

			/*
			 * The step's colours go on the button, not on the glyph inside it.
			 * The stylesheet colours these through the button's own `color`, and
			 * `background-color: currentColor` on the glyph inherits it -- a
			 * custom property set on the glyph would arrive too late to be read.
			 *
			 * This is what makes an up/down pair able to be green and red at
			 * once: the control shows both steps together, so colouring it from
			 * the post's current rating -- which is what the read-only strip
			 * does -- could only ever paint them the same.
			 */
			$button_style = self::style_for( '', $value );

			$html .= '<button type="button" class="wp-postratings-' . esc_attr( $direction ) . '"';

			if ( '' !== $button_style ) {
				$html .= ' style="' . esc_attr( $button_style ) . '"';
			}

			$html .= ' data-rating="' . esc_attr( $value ) . '">';
			$html .= '<i class="wp-postratings-item" style="' . esc_attr( $item_style ) . '"></i>';
			$html .= '<span>' . esc_html( $label ) . '</span>';
			$html .= '</button>';
		}

		return $html . '</span>';
	}

	/**
	 * The rating strip beside a comment author.
	 *
	 * @param int    $ratings_custom        Whether the set is an up/down one.
	 * @param int    $ratings_max           Number of points on the scale.
	 * @param int    $comment_author_rating Rating the author gave.
	 * @param string $shape                 Shape name, or a legacy image set.
	 * @param string $image_alt             Text describing the rating.
	 *
	 * @return string
	 */
	public static function ratings_images_comment_author( $ratings_custom, $ratings_max, $comment_author_rating, $shape, $image_alt ) {
		self::request_assets();

		$shape = self::resolve_shape( $shape );

		// An up/down vote is one glyph, not a strip: the author voted one way
		// or the other -- or, at zero, neither.
		if ( WP_PostRatings_Shapes::is_updown( $shape ) || ( $ratings_custom && 2 === (int) $ratings_max ) ) {
			$direction = self::updown_direction( $comment_author_rating );

			return '' === $direction
				? self::undecided_pair( $shape, $image_alt )
				: self::single_glyph( $shape, $direction, $image_alt );
		}

		return self::ratings_images( 0, $ratings_max, $comment_author_rating, $shape, $image_alt );
	}

	/**
	 * Replace the %TOKEN% variables in a template.
	 *
	 * @param string               $template             Template with %TOKEN% placeholders.
	 * @param int|WP_Post|stdClass $post_data            Post id, post object, or a post merged
	 *                                                   with the rating figures. The widget and
	 *                                                   the stats lists pass the merged form,
	 *                                                   which is read in preference to a lookup.
	 * @param stdClass|null        $post_ratings_data    Pre-computed rating figures.
	 * @param int                  $max_post_title_chars Truncate the title to this many characters.
	 * @param bool                 $is_main_loop         Whether this is the main loop, for rich snippets.
	 *
	 * @return string
	 */
	public static function expand( $template, $post_data, $post_ratings_data = null, $max_post_title_chars = 0, $is_main_loop = true ) {
		self::request_assets();

		// Nothing here touches the global $post any more. It used to be
		// reassigned so get_the_content() and friends would read the post the
		// template named, and restored afterwards -- which worked, but meant
		// every early return had to remember to put it back. get_the_content(),
		// get_the_post_thumbnail() and get_post() all take a post, so the
		// template reads another post without the loop ever noticing.
		$options       = WP_PostRatings_Options::get();
		$ratings_image = $options['shape'];
		// Floored, because a zero divides the percentage below and reaches the
		// structured data as bestRating="0". The migration repairs the stored
		// scale of an install that carried one across from 1.x; this covers a row
		// edited by hand or filtered by something else.
		$ratings_max    = max( 1, (int) $options['max'] );
		$ratings_custom = (int) $options['customrating'];

		$post_id = is_object( $post_data ) ? (int) $post_data->ID : (int) $post_data;

		if ( isset( $post_data->ratings_users ) ) {
			// Most likely coming from a widget.
			$post_ratings_users   = (int) $post_data->ratings_users;
			$post_ratings_score   = (int) $post_data->ratings_score;
			$post_ratings_average = (float) $post_data->ratings_average;
		} elseif ( isset( $post_ratings_data->ratings_users ) ) {
			// Most likely coming from the_ratings_vote() or a fresh vote.
			$post_ratings_users   = (int) $post_ratings_data->ratings_users;
			$post_ratings_score   = (int) $post_ratings_data->ratings_score;
			$post_ratings_average = (float) $post_ratings_data->ratings_average;
		} else {
			$meta = get_the_ID() !== $post_id ? get_post_custom( $post_id ) : get_post_custom();

			$post_ratings_users   = is_array( $meta ) && isset( $meta['ratings_users'][0] ) ? (int) $meta['ratings_users'][0] : 0;
			$post_ratings_score   = is_array( $meta ) && isset( $meta['ratings_score'][0] ) ? (int) $meta['ratings_score'][0] : 0;
			$post_ratings_average = is_array( $meta ) && isset( $meta['ratings_average'][0] ) ? (float) $meta['ratings_average'][0] : 0;
		}

		if ( 0 === $post_ratings_score || 0 === $post_ratings_users ) {
			$post_ratings            = 0;
			$post_ratings_average    = 0;
			$post_ratings_percentage = 0;
		} else {
			$post_ratings            = round( $post_ratings_average, 1 );
			$post_ratings_percentage = round( ( ( $post_ratings_score / $post_ratings_users ) / $ratings_max ) * 100, 2 );
		}

		/*
		 * A score a signed pair could not have produced is not a direction.
		 *
		 * Every up/down vote is worth -1 or +1, so a post rated that way always
		 * satisfies abs( score ) <= users. A scale's votes are worth 1 to max, so
		 * a post rated on one breaks that as soon as anybody votes above 1 -- and
		 * the totals stay in the meta when a site changes its rating type, because
		 * they are the site's data and no setting change may throw them away.
		 *
		 * Read as a direction they all say "up": four votes averaging 3.75 on a
		 * five star scale is a positive number, so switching to thumbs showed
		 * every previously rated post as a thumbs up, and a down vote could not
		 * shift it -- 15 - 1 over 5 votes is still positive. That is the report
		 * this exists for. Zeroing it here hands ratings_images() a rating with no
		 * direction, which draws the pair unlit, while %RATINGS_USERS% and
		 * %RATINGS_SCORE% go on reporting the totals exactly as stored.
		 */
		if ( $ratings_custom && 2 === $ratings_max && abs( $post_ratings_score ) > $post_ratings_users ) {
			$post_ratings = 0;
		}

		$post_ratings_text = '<span class="wp-postratings-text" id="wp-postratings-' . $post_id . '-text"></span>';

		if ( $ratings_custom && 2 === $ratings_max ) {
			if ( $post_ratings_score > 0 ) {
				$post_ratings_score = '+' . $post_ratings_score;
			}

			/* translators: %s: number of ratings. */
			$score_text = sprintf( _n( '%s rating', '%s ratings', $post_ratings_score, 'wp-postratings' ), number_format_i18n( $post_ratings_score ) );
			/* translators: %s: number of votes. */
			$votes_text = sprintf( _n( '%s vote', '%s votes', $post_ratings_users, 'wp-postratings' ), number_format_i18n( $post_ratings_users ) );

			$post_ratings_alt_text = esc_html( $score_text . __( ',', 'wp-postratings' ) . ' ' . $votes_text );
		} else {
			$post_ratings_score = number_format_i18n( $post_ratings_score );

			/* translators: %s: number of votes. */
			$votes_text = sprintf( _n( '%s vote', '%s votes', $post_ratings_users, 'wp-postratings' ), number_format_i18n( $post_ratings_users ) );

			$post_ratings_alt_text = esc_html(
				$votes_text . __( ',', 'wp-postratings' ) . ' ' . __( 'average', 'wp-postratings' ) . ': ' .
				number_format_i18n( $post_ratings_average, 2 ) . ' ' . __( 'out of', 'wp-postratings' ) . ' ' .
				number_format_i18n( $ratings_max )
			);
		}

		/*
		 * No verdict to show, so show the reader their own vote instead.
		 *
		 * An up/down post can have votes and still point nowhere: a tie, or
		 * totals a scale left behind. Drawing nothing there is correct about the
		 * post and useless to the person who just voted -- rate a post down, land
		 * on a tie, and the reply looks identical to the control you clicked, as
		 * though the vote went nowhere. That is the report this exists for.
		 *
		 * Their own vote is the only direction anybody can honestly attribute at
		 * that point, so it takes the glyph, and the label says whose it is. The
		 * verdict keeps the glyph whenever there is one: a post 500 to 3 in favour
		 * must not read as a thumbs down to the one visitor who disagreed. Only
		 * the vacancy is filled.
		 *
		 * %RATINGS_USERS%, %RATINGS_SCORE% and %RATINGS_AVERAGE% are untouched
		 * either way -- they report the totals, which have not changed meaning.
		 */
		if ( $ratings_custom && 2 === $ratings_max && 0.0 === (float) $post_ratings ) {
			$own_vote = WP_PostRatings_Rating::own_vote( $post_id );

			if ( ! empty( $own_vote ) ) {
				$post_ratings = $own_vote;

				$post_ratings_alt_text = esc_html(
					$own_vote > 0
						? __( 'You rated this up', 'wp-postratings' )
						: __( 'You rated this down', 'wp-postratings' )
				);
			}
		}

		// Retained only to feed the two rendering calls' signatures; the fill
		// is derived from the rating itself now.
		$insert_half = 0;

		$value = $template;

		if ( false !== strpos( $template, '%RATINGS_IMAGES%' ) ) {
			$images = self::ratings_images( $ratings_custom, $ratings_max, $post_ratings, $ratings_image, $post_ratings_alt_text, $insert_half );
			/**
			 * Filters the read-only rating markup.
			 *
			 * @since 1.80
			 *
			 * @param string $images       Rendered markup.
			 * @param int    $post_id      Post being rendered.
			 * @param float  $post_ratings Average rating.
			 * @param int    $ratings_max  Top of the scale.
			 */
			$images = apply_filters( 'wp_postratings_ratings_images', $images, $post_id, $post_ratings, $ratings_max );
			$value  = str_replace( '%RATINGS_IMAGES%', $images, $value );
		}

		if ( false !== strpos( $template, '%RATINGS_IMAGES_VOTE%' ) ) {
			$ratings_texts = WP_PostRatings_Options::get_nested( 'ratings', 'text' );
			$images        = self::ratings_images_vote( $post_id, $ratings_custom, $ratings_max, $post_ratings, $ratings_image, $post_ratings_alt_text, $insert_half, (array) $ratings_texts );
			/**
			 * Filters the clickable rating control markup.
			 *
			 * @since 1.80
			 *
			 * @param string $images       Rendered markup.
			 * @param int    $post_id      Post being rendered.
			 * @param float  $post_ratings Average rating.
			 * @param int    $ratings_max  Top of the scale.
			 */
			$images = apply_filters( 'wp_postratings_ratings_images_vote', $images, $post_id, $post_ratings, $ratings_max );
			$value  = str_replace( '%RATINGS_IMAGES_VOTE%', $images, $value );
		}

		$value = str_replace(
			array(
				'%RATINGS_ALT_TEXT%',
				'%RATINGS_TEXT%',
				'%RATINGS_MAX%',
				'%RATINGS_SCORE%',
				'%RATINGS_AVERAGE%',
				'%RATINGS_PERCENTAGE%',
				'%RATINGS_USERS%',
				'%RATINGS_PERMISSION%',
			),
			array(
				$post_ratings_alt_text,
				$post_ratings_text,
				number_format_i18n( $ratings_max ),
				$post_ratings_score,
				number_format_i18n( $post_ratings_average, 2 ),
				number_format_i18n( $post_ratings_percentage, 2 ),
				number_format_i18n( $post_ratings_users ),
				WP_PostRatings_Rating::permission_message(),
			),
			$value
		);

		$post_link  = get_permalink( $post_data );
		$post_title = get_the_title( $post_data );

		// Escaped unconditionally: the stock listings put the title in a title=""
		// attribute, and KSES leaves an author quotes inside the tags it allows.
		$title_token = $max_post_title_chars > 0
			? self::snippet( $post_title, $max_post_title_chars )
			: esc_html( $post_title );

		$value = str_replace(
			array( '%POST_ID%', '%POST_TITLE%', '%POST_URL%' ),
			array( (string) $post_id, $title_token, esc_url( (string) $post_link ) ),
			$value
		);

		$post_excerpt  = '';
		$template_post = get_post( $post_id );

		if ( false !== strpos( $template, '%POST_EXCERPT%' ) && $template_post instanceof WP_Post ) {
			$post_excerpt = self::post_excerpt( $post_id, $template_post->post_excerpt, $template_post->post_content );
			$value        = str_replace( '%POST_EXCERPT%', $post_excerpt, $value );
		}

		if ( false !== strpos( $template, '%POST_CONTENT%' ) ) {
			$value = str_replace( '%POST_CONTENT%', get_the_content( null, false, $post_id ), $value );
		}

		if ( false !== strpos( $template, '%POST_THUMBNAIL%' ) ) {
			$value = str_replace( '%POST_THUMBNAIL%', get_the_post_thumbnail( $post_id, 'thumbnail' ), $value );
		}

		$structured_data = self::structured_data(
			$options,
			$post_id,
			$post_title,
			$post_link,
			$post_excerpt,
			$post_ratings_average,
			$post_ratings_users,
			$ratings_max,
			$is_main_loop
		);

		/**
		 * Filters a rating template after its %TOKEN% variables have been expanded.
		 *
		 * @since 1.87
		 *
		 * @param string $value   Expanded markup, structured data included.
		 * @param int    $post_id Post the template was expanded for.
		 */
		return apply_filters( 'wp_postratings_expand_ratings_template', $value . $structured_data, $post_id );
	}

	/**
	 * Build the Google rich snippet markup.
	 *
	 * @param array  $options              Plugin settings.
	 * @param int    $post_id              Post id.
	 * @param string $post_title           Post title.
	 * @param string $post_link            Post permalink.
	 * @param string $post_excerpt         Post excerpt.
	 * @param float  $post_ratings_average Average rating.
	 * @param int    $post_ratings_users   Number of voters.
	 * @param int    $ratings_max          Top of the scale.
	 * @param bool   $is_main_loop         Whether this is the main loop.
	 *
	 * @return string
	 */
	private static function structured_data( $options, $post_id, $post_title, $post_link, $post_excerpt, $post_ratings_average, $post_ratings_users, $ratings_max, $is_main_loop ) {
		global $post;

		/**
		 * Filters whether to suppress the Google rich snippet markup entirely.
		 *
		 * @since 1.88
		 *
		 * @param bool $disable Whether to suppress it.
		 */
		if ( apply_filters( 'wp_postratings_disable_richsnippet', false ) ) {
			return '';
		}

		$schema_type = (string) ( $options['schema_type'] ?? '' );

		if ( '' === $schema_type || ! is_singular() || ! $is_main_loop ) {
			return '';
		}

		/**
		 * Filters the schema.org item type the rating markup declares.
		 *
		 * @since 1.79
		 *
		 * @param string $itemtype The itemscope/itemtype attribute pair.
		 */
		$itemtype = apply_filters(
			'wp_postratings_schema_itemtype',
			'itemscope itemtype="https://schema.org/' . $schema_type . '"'
		);

		if ( empty( $post_excerpt ) && ! empty( $post ) ) {
			$post_excerpt = self::post_excerpt( $post_id, $post->post_excerpt, $post->post_content );
		}

		$post_meta  = '<meta itemprop="name" content="' . esc_attr( $post_title ) . '" />';
		$post_meta .= '<meta itemprop="headline" content="' . esc_attr( $post_title ) . '" />';
		$post_meta .= '<meta itemprop="description" content="' . esc_attr( wp_kses( $post_excerpt, array() ) ) . '" />';
		$post_meta .= '<meta itemprop="datePublished" content="' . esc_attr( mysql2date( 'c', $post->post_date, false ) ) . '" />';
		$post_meta .= '<meta itemprop="dateModified" content="' . esc_attr( mysql2date( 'c', $post->post_modified, false ) ) . '" />';
		$post_meta .= '<meta itemprop="url" content="' . esc_url( $post_link ) . '" />';
		$post_meta .= '<meta itemprop="author" content="' . esc_attr( get_the_author() ) . '" />';
		$post_meta .= '<meta itemprop="mainEntityOfPage" content="' . esc_url( get_permalink() ) . '" />';

		$thumbnail = has_post_thumbnail() ? wp_get_attachment_image_src( get_post_thumbnail_id( null ) ) : '';
		/**
		 * Filters the thumbnail offered to the rich snippet.
		 *
		 * @since 1.85
		 *
		 * @param array|string $thumbnail wp_get_attachment_image_src() result, or ''.
		 * @param int          $post_id   Post being rendered.
		 */
		$thumbnail = apply_filters( 'wp_postratings_post_thumbnail', $thumbnail, $post_id );

		if ( ! empty( $thumbnail ) ) {
			$post_meta .= '<div class="wp-postratings-schema" itemprop="image" itemscope itemtype="https://schema.org/ImageObject">';
			$post_meta .= '<meta itemprop="url" content="' . esc_url( $thumbnail[0] ) . '" />';
			$post_meta .= '<meta itemprop="width" content="' . esc_attr( $thumbnail[1] ) . '" />';
			$post_meta .= '<meta itemprop="height" content="' . esc_attr( $thumbnail[2] ) . '" />';
			$post_meta .= '</div>';
		}

		$site_logo      = '';
		$custom_logo_id = get_theme_mod( 'custom_logo' );

		if ( $custom_logo_id ) {
			$custom_logo = wp_get_attachment_image_src( $custom_logo_id, 'full' );
			$site_logo   = ! empty( $custom_logo[0] ) ? $custom_logo[0] : '';
		}

		if ( empty( $site_logo ) && has_header_image() ) {
			$site_logo = get_header_image();
		}

		/**
		 * Filters the publisher logo offered to the rich snippet.
		 *
		 * @since 1.87
		 *
		 * @param string $site_logo Logo URL.
		 */
		$site_logo = apply_filters( 'wp_postratings_site_logo', $site_logo );

		$post_meta .= '<div class="wp-postratings-schema" itemprop="publisher" itemscope itemtype="https://schema.org/Organization">';
		$post_meta .= '<meta itemprop="name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '" />';
		$post_meta .= '<meta itemprop="url" content="' . esc_url( home_url() ) . '" />';
		$post_meta .= '<div itemprop="logo" itemscope itemtype="https://schema.org/ImageObject">';
		$post_meta .= '<meta itemprop="url" content="' . esc_url( $site_logo ) . '" />';
		$post_meta .= '</div>';
		$post_meta .= '</div>';

		$ratings_meta = '';

		// A one point scale has nothing to say: bestRating would equal
		// worstRating, which Google reads as malformed rather than as a rating.
		if ( $post_ratings_average > 0 && $ratings_max > 1 ) {
			$ratings_meta .= '<div class="wp-postratings-schema" itemprop="aggregateRating" itemscope itemtype="https://schema.org/AggregateRating">';
			$ratings_meta .= '<meta itemprop="bestRating" content="' . esc_attr( $ratings_max ) . '" />';
			$ratings_meta .= '<meta itemprop="worstRating" content="1" />';
			$ratings_meta .= '<meta itemprop="ratingValue" content="' . esc_attr( $post_ratings_average ) . '" />';
			$ratings_meta .= '<meta itemprop="ratingCount" content="' . esc_attr( $post_ratings_users ) . '" />';
			$ratings_meta .= '</div>';
		}

		/**
		 * Filters the whole block of Google structured data.
		 *
		 * @since 1.84
		 *
		 * @param string $structured_data Rendered <meta> markup.
		 */
		return apply_filters(
			'wp_postratings_google_structured_data',
			empty( $itemtype ) ? $ratings_meta : $post_meta . $ratings_meta
		);
	}

	/**
	 * Truncate text to a character count, entity-safely.
	 *
	 * @param string $text   Text to shorten.
	 * @param int    $length Maximum length.
	 *
	 * @return string
	 */
	public static function snippet( $text, $length = 0 ) {
		$charset = get_option( 'blog_charset' );
		$text    = html_entity_decode( $text, ENT_QUOTES, $charset );

		if ( mb_strlen( $text ) > $length ) {
			return htmlentities( mb_substr( $text, 0, $length ), ENT_QUOTES, $charset ) . '...';
		}

		return htmlentities( $text, ENT_QUOTES, $charset );
	}

	/**
	 * The excerpt used by %POST_EXCERPT% and the rich snippet description.
	 *
	 * @param int    $post_id      Post id.
	 * @param string $post_excerpt Stored excerpt.
	 * @param string $post_content Post content.
	 *
	 * @return string
	 */
	public static function post_excerpt( $post_id, $post_excerpt, $post_content ) {
		if ( post_password_required( $post_id ) ) {
			return esc_html__( 'There is no excerpt because this is a protected post.', 'wp-postratings' );
		}

		if ( empty( $post_excerpt ) ) {
			return self::snippet( wp_strip_all_tags( strip_shortcodes( $post_content ) ), 200 );
		}

		return strip_shortcodes( $post_excerpt );
	}
}
