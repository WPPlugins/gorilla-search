<?php
/**
 * File: includes/Admin/Setup.php
 * Version: 0.1.22
 * Description: What the setup wizard and the switch to a plan need: the site's item count for
 *              the wizard's second step, the plan names (Overview names the connected plan), the product page's
 *              address for a plan, the line that says what connecting sends, and whether a
 *              site on its own Typesense is offered the switch (an own connection, an administrator, not dismissed).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Index\Countable_Source;
use GorillaSearch\Core\Index\Sources;
use GorillaSearch\Core\Links;

defined( 'ABSPATH' ) || exit;

/**
 * The setup wizard's facts.
 */
final class Setup {

	/** The item count, cached for an hour: a COUNT over a large shop is not run on every view of the wizard. */
	const ITEM_COUNT = 'gorilla_search_item_count';

	/** The switch offer's state: 'dismissed' once "Not now" was pressed (for good). State, not a setting. */
	const OFFER_OPTION = 'gorilla_search_switch_offer';

	/** The plans' ids, in order (as limits.plan in the service's answers): the free plan, then the paid ones. */
	const PLAN_IDS = array( 'free', 'starter', 'growth', 'scale', 'scale_plus' );

	/** The admin-post action and nonce action of "Not now". */
	const DISMISS_ACTION = 'gorilla_search_dismiss_switch';

	/**
	 * The chosen sources' items (products and content), or -1 when a count cannot be made.
	 *
	 * @return int
	 */
	public static function item_count() {
		$chosen = Sources::chosen();
		$basis  = implode( ',', array_keys( $chosen ) ) . '|' . implode( ',', Content::post_types() );
		$cached = get_transient( self::ITEM_COUNT );
		if ( is_array( $cached ) && isset( $cached['basis'], $cached['count'] ) && $basis === $cached['basis'] ) {
			return (int) $cached['count'];
		}
		// Each source through Status's own count. A source that cannot count (one a filter added) makes the figure
		// unknown, for an hour (it will not change); a count that failed, for a minute.
		$total  = 0;
		$failed = false;
		foreach ( $chosen as $source ) {
			if ( ! $source instanceof Countable_Source ) {
				$total = -1;
				break;
			}
			$count = Status::shop_count( $source );
			if ( $count < 0 ) {
				$total  = -1;
				$failed = true;
				break;
			}
			$total += $count;
		}
		set_transient(
			self::ITEM_COUNT,
			array(
				'basis' => $basis,
				'count' => $total,
			),
			// A failed count, or none yet (a shop importing its catalogue), is asked again in a minute.
			$failed || 0 === $total ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS
		);
		return $total;
	}

	/**
	 * What connecting to the Gorilla Search service sends, for the line under the setup screen's button: posts and pages,
	 * the custom types too once one is chosen (a choice kept from an earlier connection), and products on a shop that
	 * searches them. Never less than what is sent: the text inside a post goes only with its switch on (Settings).
	 *
	 * @param bool $products Whether the products go along whatever the plan now (Pro's license screen: a paid plan comes).
	 * @return string
	 */
	public static function sends( $products = false ) {
		$custom = array() !== array_diff( Content::post_types(), array( 'post', 'page' ) );
		return $custom
			? __( 'Connecting sends a copy of your published posts, pages and custom posts to the Gorilla Search service, and your visitors\' search words to find results.', 'gorilla-search' )
			: __( 'Connecting sends a copy of your published posts and pages to the Gorilla Search service, and your visitors\' search words to find results.', 'gorilla-search' );
	}

	/**
	 * The setup wizard's three steps: activated and the site scanned (with its item count for a user who may connect;
	 * the count is not run for anyone else), both done, and the current one.
	 *
	 * @param string $current The current step's words.
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function steps( $current ) {
		$store = Page::is_store();
		$count = current_user_can( Connect::CAPABILITY ) ? self::item_count() : -1;
		if ( $count >= 0 ) {
			$scanned = $store
				/* translators: %s: the number of products, posts and pages found, for example 7,483. */
				? sprintf( _n( 'Shop scanned: %s item', 'Shop scanned: %s items', $count, 'gorilla-search' ), number_format_i18n( $count ) )
				/* translators: %s: the number of posts and pages found, for example 678. */
				: sprintf( _n( 'Site scanned: %s item', 'Site scanned: %s items', $count, 'gorilla-search' ), number_format_i18n( $count ) );
		} else {
			$scanned = $store ? __( 'Shop scanned', 'gorilla-search' ) : __( 'Site scanned', 'gorilla-search' );
		}
		return array(
			array( __( 'Activated', 'gorilla-search' ), 'done' ),
			array( $scanned, 'done' ),
			array( $current, 'current' ),
		);
	}

	/**
	 * Every plan's name by its id, the free plan's included: Small, Medium, Large, Extra Large and the own servers;
	 * the ids stay the service's.
	 *
	 * @return array<string,string>
	 */
	private static function names() {
		return array(
			'free'       => __( 'Free', 'gorilla-search' ),
			'starter'    => __( 'Small', 'gorilla-search' ),
			'growth'     => __( 'Medium', 'gorilla-search' ),
			'scale'      => __( 'Large', 'gorilla-search' ),
			'scale_plus' => __( 'Extra Large', 'gorilla-search' ),
			'own_2'      => self::own_server_name( 2 ),
			'own_4'      => self::own_server_name( 4 ),
			'own_6'      => self::own_server_name( 6 ),
		);
	}

	/**
	 * The name of a plan with a server of its own: "Own server, 2 CPU". It reads as a name, never before the word "plan":
	 * is_own_server() picks the sentence.
	 *
	 * @param int $cpus The server's processors.
	 * @return string
	 */
	private static function own_server_name( $cpus ) {
		/* translators: %s: how many processors (CPU) the plan's own server has, such as 2. */
		return sprintf( __( 'Own server, %s CPU', 'gorilla-search' ), number_format_i18n( $cpus ) );
	}

	/**
	 * Whether a plan id is one with a server of its own (own_2, own_4, own_6).
	 *
	 * @param string $id The plan id the service sent.
	 * @return bool
	 */
	public static function is_own_server( $id ) {
		return 0 === strpos( (string) $id, 'own_' ) && '' !== self::plan_name( $id );
	}

	/**
	 * A plan's name for its id, the free plan's included, or '' for an id this version does not know (Overview's
	 * Connection card, 2b-3).
	 *
	 * @param string $id The plan id the service sent.
	 * @return string
	 */
	public static function plan_name( $id ) {
		$names = self::names();
		return isset( $names[ (string) $id ] ) ? $names[ (string) $id ] : '';
	}


	/**
	 * Whether this request may switch the stored connection to a plan: a connection to the site's own Typesense
	 * (Typesense Cloud or its own server) and a user who may connect.
	 *
	 * @return bool
	 */
	public static function can_switch() {
		return self::is_own() && current_user_can( Connect::CAPABILITY );
	}

	/**
	 * Whether the stored connection is to the site's own Typesense (Typesense Cloud or its own server): the one rule the
	 * switch, its offer and the reconnect view share.
	 *
	 * @return bool
	 */
	public static function is_own() {
		$connection = Connection::public_view();
		return isset( $connection['source'] ) && 'own' === $connection['source'];
	}

	/**
	 * Whether the switch offer shows: can_switch() and "Not now" never pressed.
	 *
	 * @return bool
	 */
	public static function offers_switch() {
		return self::can_switch() && 'dismissed' !== get_option( self::OFFER_OPTION, '' );
	}
}
