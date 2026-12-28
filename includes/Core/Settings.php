<?php
/**
 * File: includes/Core/Settings.php
 * Version: 0.1.51
 * Description: The plugin's one settings option and its schema. One sanitizer for every form and every internal write:
 *              it starts from the stored option, takes only the keys of the form that was sent (an unchecked toggle
 *              saves false), casts each by its type with ! empty() for booleans (so an unchecked toggle can never read
 *              as on), takes no unknown key from a save, and gives the same result when run again on its own output (WordPress
 *              sanitizes twice when the option is first added). Three forms write it: settings, overview (Pause) and
 *              import (a settings file, import(): only its keys among importable() change, an administrator's only,
 *              never from options.php). The searched post types are written as searched when a store connects or
 *              first goes live, so an edition's different defaults never change what is searched.
 *              "Search inside the text of posts and pages" (body_text) is off by default: until an administrator
 *              switches it on, the content index holds no text. Only an administrator changes it, and only from a
 *              form that shows its row (never a settings file's import: importable()). A site whose earlier version searched that text keeps it on (the upgrade step
 *              writes it, keep_body_text()) and is told so once.
 *              "Show how fast search answered" (suggest_time, off by default) adds the dropdown's timing line.
 *              On the free plan (Index\Cap) products are neither offered nor the default (Plugin::products()), and a
 *              stored choice of products only reads with posts and pages, as in the free edition.
 *              "Group the drop-down by type" (suggest_grouped): off by default, so a site that updates
 *              keeps its one list; a new install starts with it on (new_install(), written once by the upgrade step's
 *              first run, when no version was ever recorded). The wp-config.php constant GORILLA_SEARCH_GROUPED wins
 *              when it is true or false (SearchBox::grouped_constant()); a Settings save then keeps the stored choice. "Search box on page not found" (not_found_box)
 *              is on by default, for new installs and updates alike (Core\NotFound).
 *              "Delete all data" (delete_data, off by default) is changed only by an administrator. The connection's
 *              keys are not here: they live in their own option with autoload off. A key the schema no longer has is
 *              dropped by the next save and never read; a post of a form name the plugin no longer has is refused as
 *              out of date.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Settings schema, reads and the sanitizer.
 */
final class Settings {

	const OPTION = 'gorilla_search';

	/**
	 * The hidden field the Settings tab prints beside the row "Search inside the text of posts and pages"
	 * (gorilla_search[_body_text]): only a form that carries it changes body_text. Not a setting.
	 */
	const TEXT_ROW = '_body_text';


	/** The form name of a settings file's import (Admin\SettingsBackup): only the file's own keys change. */
	const IMPORT_FORM = 'import';

	/**
	 * True while Settings::update() writes: the one path allowed to set internal keys.
	 *
	 * @var bool
	 */
	private static $internal = false;

	/**
	 * True while import() or imported() runs: the one path that may use the form name import.
	 *
	 * @var bool
	 */
	private static $importing = false;

	/**
	 * True while imported() runs: the preview, which writes nothing (not the products offer either).
	 *
	 * @var bool
	 */
	private static $previewing = false;

	/**
	 * The sanitizer's last output in this request.
	 *
	 * @var array|null
	 */
	private static $last = null;

	/**
	 * Whether keep_previous_post_types() or keep_body_text() is writing (see previous_write()).
	 *
	 * @var bool
	 */
	private static $previous_write = false;

	/**
	 * Every setting: type (bool, int, text, code, post_types), default, the form it belongs to, max length for text,
	 * and min and max for a whole number.
	 *
	 * @return array<string,array>
	 */
	public static function schema() {
		return array(
			'live'              => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'internal',
			),
			'paused'            => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'overview',
			),
			'post_types'        => array(
				'type'    => 'post_types',
				'default' => self::default_post_types(),
				'form'    => 'settings',
			),
			'show_out_of_stock' => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'settings',
			),
			// Whether the text of posts and pages is indexed and searched. Off: the index holds no text, so no key a page
			// prints can find, filter or rebuild it. A change rebuilds the content index (ScopedKey::on_settings_saved()).
			'body_text'         => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'settings',
			),
			'search_box'        => array(
				'type'    => 'bool',
				'default' => true,
				'form'    => 'settings',
			),
			// "Search box on page not found": on a 404 page the theme's box is filled with the words of the missing
			// address, or a small box is added under the theme's message (Core\NotFound). On by default.
			'not_found_box'     => array(
				'type'    => 'bool',
				'default' => true,
				'form'    => 'settings',
			),
			// "Group the drop-down by type": off by default (a site that updates sees no change); a new install writes it on
			// (new_install()). The constant GORILLA_SEARCH_GROUPED wins when it is a boolean (SearchBox::grouped()).
			'suggest_grouped'   => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'settings',
			),
			'suggest_price'     => array(
				'type'    => 'bool',
				'default' => true,
				'form'    => 'settings',
			),
			'suggest_image'     => array(
				'type'    => 'bool',
				'default' => true,
				'form'    => 'settings',
			),
			'suggest_excerpt'   => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'settings',
			),
			// "Show how fast search answered": one quiet line in the dropdown, off by default.
			'suggest_time'      => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'settings',
			),
			'placeholder'       => array(
				'type'    => 'text',
				'default' => '',
				'form'    => 'settings',
				'max'     => 80,
			),
			'credit_link'       => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'settings',
			),
			'welcome_done'      => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'internal',
			),
			// "Gorilla Search Pro is on": set when a paid license key takes the place of the free key in Pro, shown once on
			// the next Overview of someone who may connect, then off (Pro's FreeKey). No form sets it.
			'pro_on_notice'     => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'internal',
			),
			'delete_data'       => array(
				'type'    => 'bool',
				'default' => false,
				'form'    => 'settings',
			),
		);
	}

	/**
	 * Whether the current user may change "Delete all data" and "Search inside the text of posts and pages": an
	 * administrator only.
	 *
	 * @return bool
	 */
	public static function can_delete_data() {
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}


	/**
	 * The default of every setting.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return wp_list_pluck( self::schema(), 'default' );
	}

	/**
	 * Stored values over the defaults; one setting when a key is given.
	 *
	 * @param string|null $key Setting name.
	 * @return mixed
	 */
	public static function get( $key = null ) {
		$values = self::read( get_option( self::OPTION, array() ) );
		if ( null === $key ) {
			return $values;
		}
		return array_key_exists( $key, $values ) ? $values[ $key ] : null;
	}

	/**
	 * A row's values over the defaults, as get() reads the stored row.
	 *
	 * @param mixed $stored The row.
	 * @return array<string,mixed>
	 */
	private static function read( $stored ) {
		$values = array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::schema() ) : array() );
		// The free edition, or Pro on the free plan (no products there), read only: a stored choice with no content type
		// (a Pro shop that searched products only) would leave it nothing to search while saying search is live, so its
		// defaults join the choice as read. Nothing is stored, so back on Pro or a paid plan the site owner's choice is
		// exactly as it was.
		if ( array() === array_diff( (array) $values['post_types'], array( 'product' ) ) && class_exists( Plugin::class ) && ( ! Plugin::pro() || Cap::free_plan() ) ) {
			$values['post_types'] = array_values( array_unique( array_merge( (array) $values['post_types'], array( 'post', 'page' ) ) ) );
		}
		return $values;
	}

	/**
	 * An internal write of some settings (also from cron, where the Settings API is not registered): sanitized here,
	 * then stored. Only this path may set the internal keys.
	 *
	 * @param array $values Settings to change.
	 * @return bool Whether the option changed.
	 */
	public static function update( array $values ) {
		unset( $values['_form'] );
		if ( ! empty( $values['live'] ) && ! isset( $values['post_types'] ) ) {
			// Going live pins what is searched: a row without post_types reads the edition's defaults, which differ.
			$stored = Options::fresh( self::OPTION, array() );
			if ( ! is_array( $stored ) || ! isset( $stored['post_types'] ) ) {
				$values['post_types'] = self::get( 'post_types' );
			}
		}
		self::$last     = null;
		self::$internal = true;
		$clean          = self::sanitize( $values );
		self::$internal = false;
		return update_option( self::OPTION, $clean, false );
	}

	/**
	 * Writes the post types searched now into a row that holds none (a connect): the defaults differ by
	 * edition, so the stored choice keeps a later switch of edition from changing what is searched.
	 */
	public static function keep_post_types() {
		$stored = Options::fresh( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['post_types'] ) ) {
			self::update( array( 'post_types' => self::get( 'post_types' ) ) );
		}
	}

	/**
	 * Writes the post types the previous edition searched into a row that holds none, as they are (the upgrade step on
	 * a change of edition): not through the sanitizer, which in the free edition refuses product. The free edition
	 * then searches only the content types among them (none when Pro searched products only, Content::post_types()),
	 * and a shop back on Pro searches its products again without a save.
	 *
	 * @param string[] $types The previous edition's post types.
	 */
	public static function keep_previous_post_types( array $types ) {
		$stored = Options::fresh( self::OPTION, array() );
		// Every key as stored: one the other edition stored stays for it, as in sanitize().
		$stored = is_array( $stored ) ? $stored : array();
		if ( isset( $stored['post_types'] ) ) {
			return;
		}
		$stored['post_types'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
		// The sanitizer returns its own last output as it is (its first rule), so a registered setting keeps the row.
		self::$last = $stored;
		// What the previous edition searched, written down: nothing it indexed changes, so no rebuild is queued
		// (Indexer::on_settings_saved() asks previous_write()).
		self::$previous_write = true;
		update_option( self::OPTION, $stored, false );
		self::$previous_write = false;
	}

	/**
	 * What a new install starts with that a site which updates does not: "Group the drop-down by type" on. The upgrade
	 * step calls it on its first run when no version was ever recorded (Upgrade::OPTION missing: a fresh install, or
	 * a reinstall after "Delete all data"); a site that updates has a version recorded and keeps the default, off.
	 * Only an empty row counts as new (activation adds it empty): settings already stored, kept by a delete without
	 * "Delete all data" or carried over from the other edition, are a returning site's and stay as they are.
	 *
	 * @return bool Whether it was written.
	 */
	public static function new_install() {
		$stored = Options::fresh( self::OPTION, array() );
		if ( ! is_array( $stored ) || array() !== $stored ) {
			return false;
		}
		self::update( array( 'suggest_grouped' => true ) );
		return true;
	}

	/**
	 * Writes "Search inside the text of posts and pages" as on into a row that never held the switch: the upgrade
	 * step's, for a site whose earlier version searched that text. What is indexed stays as it is, so no rebuild is
	 * queued for it (previous_write()).
	 *
	 * @return bool Whether it was written (false: the row already holds the site owner's choice).
	 */
	public static function keep_body_text() {
		$stored = Options::fresh( self::OPTION, array() );
		if ( is_array( $stored ) && array_key_exists( 'body_text', $stored ) ) {
			return false;
		}
		self::$previous_write = true;
		self::update( array( 'body_text' => true ) );
		self::$previous_write = false;
		return true;
	}

	/**
	 * Whether the write under way records what an earlier edition or version searched (keep_previous_post_types(),
	 * keep_body_text()): it changes nothing that was indexed.
	 *
	 * @return bool
	 */
	public static function previous_write() {
		return self::$previous_write;
	}

	/**
	 * The settings row added anew (add_option_gorilla_search: a row deleted meanwhile, then saved): kept off autoload,
	 * so the sanitizer's fresh read sees another request's write.
	 */
	public static function not_autoloaded() {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::OPTION, false );
		}
	}

	/**
	 * The settings a settings file carries and an import may change: the Settings tab's choices, but "Delete all data"
	 * (what deleting the plugin removes) and "Search inside the text of posts and pages" (body_text: it changes only
	 * from a form that shows its row with its explanation, so a file's value is ignored and the stored one kept). Never
	 * an internal key or Pause.
	 *
	 * @return string[]
	 */
	public static function importable() {
		$keys  = array();
		$never = array( 'delete_data', 'body_text' );
		foreach ( self::schema() as $key => $field ) {
			if ( 'settings' === $field['form'] && ! in_array( $key, $never, true ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * The importable settings as stored (Export settings): the stored row over the defaults, each value cast as a save
	 * casts it, never get()'s read, which adds posts and pages to a choice of products only where products are not
	 * offered. Products stay chosen as the sanitizer keeps them there; a value the cast refuses reads as its default.
	 *
	 * @return array<string,mixed>
	 */
	public static function exported() {
		$schema = self::schema();
		$stored = Options::fresh( self::OPTION, array() );
		$stored = is_array( $stored ) ? array_intersect_key( $stored, $schema ) : array();
		$out    = array();
		foreach ( self::importable() as $key ) {
			$value = array_key_exists( $key, $stored ) ? self::cast( $schema[ $key ], $stored[ $key ] ) : null;
			if ( 'post_types' === $key && array_key_exists( $key, $stored ) ) {
				$given = array_map( 'strval', array_filter( (array) $stored[ $key ], 'is_scalar' ) );
				$keep  = array_merge( (array) $value, array( 'product' ) );
				$types = array_values( array_unique( array_intersect( $given, $keep ) ) );
				$value = array() !== $types ? $types : null;
			}
			$out[ $key ] = null !== $value ? $value : $schema[ $key ]['default'];
		}
		return $out;
	}

	/**
	 * The importable values among $values, each cast as a save casts it; unknown keys and refused values are dropped.
	 *
	 * @param array $values Values read from a settings file.
	 * @return array<string,mixed>
	 */
	public static function clean( array $values ) {
		$schema = self::schema();
		$out    = array();
		foreach ( self::importable() as $key ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			// A switch is a switch only as JSON or a form writes one: "no", "yes", 2 or a list is dropped, never read
			// by ! empty() as on.
			if ( 'bool' === $schema[ $key ]['type'] && ! in_array( $values[ $key ], array( true, false, 0, 1, '0', '1' ), true ) ) {
				continue;
			}
			$value = self::cast( $schema[ $key ], $values[ $key ] );
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Saves a settings file's values (the import form): only the keys given among importable() change; the stored row
	 * keeps every other key. The sanitizer's output is stored as it is (its second pass returns it unchanged).
	 *
	 * @param array $values The file's values, as clean() gave them.
	 * @return bool Whether the option changed.
	 */
	public static function import( array $values ) {
		$values['_form'] = self::IMPORT_FORM;
		self::$last      = null;
		self::$importing = true;
		$clean           = self::sanitize( $values );
		$saved           = update_option( self::OPTION, $clean, false );
		self::$importing = false;
		return $saved;
	}

	/**
	 * The settings as they would read after import() of $values, written nowhere: the same sanitizer (so the
	 * products kept where this edition or plan does not offer them, and "Group the drop-down by type" kept while
	 * GORILLA_SEARCH_GROUPED decides), then read as get() reads the row. The preview shows exactly what Save writes.
	 *
	 * @param array $values The file's values, as clean() gave them.
	 * @return array<string,mixed>
	 */
	public static function imported( array $values ) {
		$values['_form']  = self::IMPORT_FORM;
		self::$last       = null;
		self::$importing  = true;
		self::$previewing = true;
		$row              = self::sanitize( $values );
		self::$importing  = false;
		self::$previewing = false;
		// The output is not stored: WordPress's second pass must not take a later save's input for it.
		self::$last = null;
		return self::read( $row );
	}

	/**
	 * Registers the option with the Settings API, so every save of it is sanitized.
	 */
	public static function register() {
		register_setting(
			self::OPTION,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				// No 'default': with one, WordPress's update_option() treats the empty row Activation::add_rows() keeps
				// as missing and re-adds it autoloaded on the first save.
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * The one sanitizer. A form post carries _form and changes only that form's keys (a missing toggle is an
	 * unchecked one); Settings::update() changes only the keys it is given; anything else changes nothing. Only
	 * values that were set are stored: defaults stay defaults until someone chooses.
	 *
	 * @param mixed $input A form post (with _form), or an internal write from update().
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		if ( ! self::$internal && null !== self::$last && $input === self::$last ) {
			// WordPress sanitizes again when it first adds the option: our own output stays as it is.
			return $input;
		}
		// Only today's three forms (settings, overview, import): an old form name (a tab left open across the update)
		// changes nothing, never mapped onto a current form, where its missing toggles would read as unchecked.
		$schema = self::schema();
		// As stored now, past this request's cache: a connect that waited on the network must not write back the
		// copy it loaded at its start over a save or a go-live made meanwhile. The row
		// is not autoloaded (Activation::add_rows()): without a persistent object cache every request reads it once by
		// its primary key (0.063 ms measured), and this save reads it once more.
		$stored = Options::fresh( self::OPTION, array() );
		// A key stored by the other edition stays as it is, unread here, so nothing is lost when that edition runs again.
		$out = is_array( $stored ) ? $stored : array();
		$input = is_array( $input ) ? $input : array();
		$form  = isset( $input['_form'] ) && is_string( $input['_form'] ) ? $input['_form'] : '';
		// The form name import only from import() and imported(): a post to options.php that names it is an unknown form.
		$import  = self::IMPORT_FORM === $form && self::$importing;
		$is_form = $import || in_array( $form, array( 'settings', 'overview' ), true );

		if ( ! $is_form && ! self::$internal ) {
			if ( '' !== $form && function_exists( 'add_settings_error' ) ) {
				// A form of an earlier version (a tab left open across the update): nothing saved, and the page says
				// so rather than WordPress's "Settings saved".
				add_settings_error( self::OPTION, 'stale_form', __( 'This page was out of date, so nothing was saved. Make your changes again here and save.', 'gorilla-search' ) );
			}
			return self::remember( $out );
		}
		// An import is an administrator's: anyone else's keeps every key as stored.
		if ( $import && ! self::$internal && ! self::can_delete_data() ) {
			return self::remember( $out );
		}
		$importable = $import ? self::importable() : array();

		foreach ( $schema as $key => $field ) {
			if ( $import ? ! in_array( $key, $importable, true ) : ( $is_form && $field['form'] !== $form ) ) {
				continue;
			}
			if ( ! array_key_exists( $key, $input ) ) {
				// A file's import changes only what the file holds: a switch it lacks keeps its value.
				if ( $import ) {
					continue;
				}
				if ( $is_form && 'bool' === $field['type'] ) {
					$out[ $key ] = false;
				} elseif ( $is_form && 'int' === $field['type'] && ! isset( $out[ $key ] ) ) {
					// A number its form did not post (a page that lacks the field): what is used now is written down.
					$out[ $key ] = $field['default'];
				}
				continue;
			}
			$value = self::cast( $field, $input[ $key ] );
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		// Whether the text of posts is in the index is an administrator's choice, and only a form that shows its row
		// carries it (the row prints the marker _body_text): anyone else's save, and a form from before the row existed
		// (a tab left open across an update, which has no such checkbox), keep it as stored.
		if ( 'settings' === $form && ! self::$internal && ( ! self::can_delete_data() || empty( $input[ self::TEXT_ROW ] ) ) ) {
			if ( is_array( $stored ) && array_key_exists( 'body_text', $stored ) ) {
				$out['body_text'] = ! empty( $stored['body_text'] );
			} else {
				unset( $out['body_text'] );
			}
		}
		// "Group the drop-down by type" while wp-config.php's GORILLA_SEARCH_GROUPED decides: the switch is drawn disabled
		// (never posted), so a Settings save keeps the stored choice for the day the constant goes.
		if ( ( 'settings' === $form || $import ) && ! self::$internal && class_exists( SearchBox::class ) && null !== SearchBox::grouped_constant() ) {
			if ( is_array( $stored ) && array_key_exists( 'suggest_grouped', $stored ) ) {
				$out['suggest_grouped'] = ! empty( $stored['suggest_grouped'] );
			} else {
				unset( $out['suggest_grouped'] );
			}
		}
		// "Delete all data" decides whether deleting the plugin gives the connection back: an administrator's choice, as
		// Connect and Disconnect are. Anyone else's save of the settings form keeps it as stored.
		if ( 'settings' === $form && ! self::$internal && ! self::can_delete_data() ) {
			if ( is_array( $stored ) && array_key_exists( 'delete_data', $stored ) ) {
				$out['delete_data'] = (bool) $stored['delete_data'];
			} else {
				unset( $out['delete_data'] );
			}
		}
		// Products stay chosen while this edition does not offer them (the free edition): the choice is Pro's, and a shop
		// that returns to Pro searches its products again (settings carry over between editions).
		if ( isset( $input['post_types'], $out['post_types'] ) && is_array( $stored ) && isset( $stored['post_types'] ) ) {
			$kept = array_intersect( array_diff( (array) $stored['post_types'], self::searchable_post_types() ), array( 'product' ) );
			if ( array() !== $kept ) {
				$out['post_types'] = array_values( array_unique( array_merge( (array) $out['post_types'], $kept ) ) );
			}
		}

		if ( ( 'settings' === $form || ( $import && ! self::$previewing ) ) && class_exists( Plugin::class ) && Plugin::pro() && in_array( 'product', (array) ( isset( $out['post_types'] ) ? $out['post_types'] : array() ), true ) && false !== get_option( Upgrade::PRODUCTS_OFFER, false ) ) {
			// Products chosen, on the Settings form or by an imported file (not its preview): Overview's offer of them
			// (after a switch from the free edition) ends; any other save keeps it. It changes no search.
			delete_option( Upgrade::PRODUCTS_OFFER );
		}
		if ( 'settings' === $form && ( ! isset( $input['post_types'] ) || null === self::cast( $schema['post_types'], $input['post_types'] ) ) && function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, 'post_types', __( 'Choose at least one thing to search. The earlier choice is kept; your other settings are saved.', 'gorilla-search' ) );
		}

		return self::remember( $out );
	}

	/**
	 * Keeps the sanitizer's last output, so WordPress's second pass recognizes it.
	 *
	 * @param array $out Sanitized settings.
	 * @return array
	 */
	private static function remember( array $out ) {
		self::$last = $out;
		return $out;
	}

	/**
	 * One value cast to its field's type, or null when it is refused (the stored value then stays).
	 *
	 * @param array $field Schema entry.
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	private static function cast( array $field, $value ) {
		switch ( $field['type'] ) {
			case 'bool':
				return ! empty( $value );
			case 'int':
				// A whole number within the field's range; anything that is not a number is refused (the stored one
				// stays). Bounded as a float first, so a huge number never overflows an integer.
				if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( trim( $value ) ) ) ) {
					return null;
				}
				$number = floor( (float) ( is_string( $value ) ? trim( $value ) : $value ) );
				return (int) max( (float) $field['min'], min( (float) $field['max'], $number ) );
			case 'text':
				$text = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
				// Control characters too, which sanitize_text_field() keeps.
				$text = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $text );
				return mb_substr( $text, 0, $field['max'] );
			case 'post_types':
				$given = array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) );
				$types = array_values( array_unique( array_intersect( $given, self::searchable_post_types() ) ) );
				return $types ? $types : null;
		}
		return null;
	}

	/**
	 * The public post types a store owner may search (attachments never; products only in Pro).
	 *
	 * @return string[]
	 */
	public static function searchable_post_types() {
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		// Products are Pro's: the free edition neither offers nor saves them (a choice there would do nothing).
		$never = class_exists( Plugin::class ) && Plugin::products() ? array( 'attachment' ) : array( 'attachment', 'product' );
		return array_values( array_diff( $types, $never ) );
	}

	/**
	 * Products on a store that searches them (Pro), posts and pages otherwise. Uninstall loads this class without the
	 * plugin's loader, so Plugin may not be there: then posts and pages.
	 *
	 * @return string[]
	 */
	private static function default_post_types() {
		return class_exists( Plugin::class ) && Plugin::products() ? array( 'product' ) : array( 'post', 'page' );
	}
}
