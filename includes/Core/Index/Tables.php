<?php
/**
 * File: includes/Core/Index/Tables.php
 * Version: 0.1.0
 * Description: Action Scheduler's database tables, made again when they are gone. Action Scheduler makes its tables once
 *              and notes it in two options (schema-ActionScheduler_StoreSchema, schema-ActionScheduler_LoggerSchema).
 *              When a cleanup deletes the tables and leaves the options, it never makes them again: every action a
 *              plugin queues is dropped without an error, also after the plugin is activated again, so an index would
 *              stay "building" for ever. ensure() asks Action Scheduler whether its tables exist and, when one does
 *              not, has it make them: the library's own step, the one its Scheduled Actions screen offers. Tables
 *              that are there, another plugin's old actions in them included, are never touched.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

use GorillaSearch\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Action Scheduler's tables.
 */
final class Tables {

	/** The library's two table makers: its actions, claims and groups; its logs. */
	const MAKERS = array( 'ActionScheduler_StoreSchema', 'ActionScheduler_LoggerSchema' );

	/**
	 * The sites this request looked at already: once a request is enough.
	 *
	 * @var array<int,bool>
	 */
	private static $looked = array();

	/**
	 * Makes Action Scheduler's tables again when one is missing. Called before an index is queued (a connect, a
	 * rebuild), before the steps of an activation and an update schedule anything, and by the recovery, at most every
	 * ten minutes on admin and cron requests; never on a visitor's page.
	 * Nothing while no copy of the library runs, or while it keeps its actions elsewhere (a store of another plugin).
	 *
	 * @return bool Whether the tables were missing and are there now.
	 */
	public static function ensure() {
		$site = get_current_blog_id();
		if ( isset( self::$looked[ $site ] ) || ! Plugin::background() || ! \ActionScheduler::is_initialized() ) {
			return false;
		}
		self::$looked[ $site ] = true;
		$store                 = \ActionScheduler::store();
		if ( ! $store instanceof \ActionScheduler_DBStore && ! $store instanceof \ActionScheduler_HybridStore ) {
			return false;
		}
		$makers = self::makers();
		if ( array() === $makers || self::exist( $makers ) ) {
			return false;
		}
		// As the library's own screen does: the first number of a new actions table stays above the older store's.
		$numbers = null;
		if ( class_exists( 'ActionScheduler_HybridStore' ) ) {
			$numbers = array( $store instanceof \ActionScheduler_HybridStore ? $store : new \ActionScheduler_HybridStore(), 'set_autoincrement' );
			add_action( 'action_scheduler/created_table', $numbers, 10, 2 );
		}
		foreach ( $makers as $maker ) {
			$maker->register_tables( true );
		}
		if ( null !== $numbers ) {
			remove_action( 'action_scheduler/created_table', $numbers, 10 );
		}
		return self::exist( $makers );
	}

	/**
	 * The library's table makers, or none when this copy of the library cannot say whether its tables exist.
	 *
	 * @return object[]
	 */
	private static function makers() {
		$makers = array();
		foreach ( self::MAKERS as $class ) {
			if ( ! class_exists( $class ) || ! method_exists( $class, 'tables_exist' ) || ! method_exists( $class, 'register_tables' ) ) {
				return array();
			}
			$makers[] = new $class();
		}
		return $makers;
	}

	/**
	 * Whether every table is there.
	 *
	 * @param object[] $makers The table makers.
	 * @return bool
	 */
	private static function exist( array $makers ) {
		foreach ( $makers as $maker ) {
			if ( ! $maker->tables_exist() ) {
				return false;
			}
		}
		return true;
	}
}
