<?php
/**
 * File: includes/Admin/SettingsBackup.php
 * Version: 0.1.8
 * Description: The Tools tab's Settings backup, in both editions. Export settings sends a JSON file of the settings a
 *              site owner chooses, as stored (Settings::exported(), never the display read; Settings::importable():
 *              never a key, the connection, the licence, "Delete all data", "Search inside the text of posts and
 *              pages", Pause or an internal key). A site name outside plain letters and digits leaves the file name "gorilla-search-settings-<day>".
 *              Import reads such a file in three steps on one handler: upload (the file is read, checked and its known settings kept ten minutes for this user only,
 *              in a transient; the upload itself stays where PHP put it and is never moved or stored), then the tab's
 *              preview "Setting / Now / In the file", then save (Settings::import(): through the one sanitizer with
 *              the form name import, so only the file's own keys change) or cancel (the kept values are deleted).
 *              Both handlers refuse anyone but an administrator (403), a request that is not a POST (405) and a
 *              missing or wrong nonce (403). A file is refused, with fixed words on the card and nothing kept, when
 *              there is none, when it is larger than MAX_BYTES (or than PHP's post_max_size, which empties the post:
 *              an administrator's POST then gets "too large" before the nonce, post_dropped()), when it is not a .json
 *              file holding a JSON object, when any name in it reads as a key, a secret or the connection (camelCase
 *              names too, secret_name()), or when it is not a settings file of this plugin. A file from a site that
 *              did not offer products (the free edition; the file's "products" false: Pro on the free plan) imports
 *              into a shop that searches them with its products kept.
 *              The preview's "In the file" is what Save writes (Settings::imported(), the same sanitizer): a value the
 *              sanitizer keeps as stored (the products where they are not offered, the grouping while
 *              GORILLA_SEARCH_GROUPED decides) shows no change. The method is read through Core\Request; the step and the
 *              upload's parts by the handler itself after its checks, as every handler reads its own post.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\ControlPlane;
use GorillaSearch\Core\Request;
use GorillaSearch\Core\SearchBox;
use GorillaSearch\Core\Settings;

/**
 * Settings export and import.
 */
final class SettingsBackup {

	/** The export's admin-post action and its nonce's action. */
	const EXPORT = 'gorilla_search_export_settings';

	/** The import's admin-post action and its nonce's action (steps upload, save and cancel). */
	const IMPORT = 'gorilla_search_import_settings';

	/** Who may export and import: administrators (an import changes settings only they may change). */
	const CAPABILITY = 'manage_options';

	/** The largest file read, in bytes: an exported file holds well under 2 KB. */
	const MAX_BYTES = 32768;

	/** How long a file's values wait for Save these settings, in seconds. */
	const WAIT = 600;

	/** The start of the transient that keeps a user's file for its preview; the user's ID ends it. */
	const PENDING = 'gorilla_search_import_';

	/** The upload's form field. */
	const FIELD = 'settings_file';

	/** The address's message code on the Tools tab. */
	const NOTICE = 'gs_backup';

	/** The card's id, where the handlers send the browser back to. */
	const ANCHOR = 'gorilla-search-backup';

	/** What a settings file names as its plugin and its kind. */
	const PLUGIN = 'gorilla-search';
	const KIND   = 'settings';

	/** The codes the card knows; any other reads as none. */
	const CODES = array( 'preview', 'saved', 'cancelled', 'same', 'no_file', 'too_big', 'wrong_type', 'other_file', 'has_keys', 'expired' );

	/**
	 * A name in a file that reads as a key, a secret or the connection: such a file is never read. Matched against the
	 * name in lower case with a camelCase or PascalCase word start split off first (secret_name(): apiKey, authToken,
	 * hostName and APIKey are caught as api_key, auth_token and so on).
	 */
	const SECRET_NAME = '/(^|[^a-z])(key|keys|secret|secrets|token|tokens|password|passwords|pass|host|hosts|node|nodes|connection|licence|license|api|auth|salt)([^a-z]|$)/i';

	/**
	 * Whether the current user sees the card and may use it.
	 *
	 * @return bool
	 */
	public static function shown() {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * The settings file: its name and its body.
	 *
	 * @return array{filename:string,body:string}
	 */
	public static function file() {
		$day = wp_date( 'Y-m-d' );
		// Plain letters, digits and hyphens only: a name in another script would be percent-encoded.
		// The stored name holds entities ("Bob &amp; Sons"): decoded first, so they never reach the name as words.
		$site = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) ) ), '-' );
		$data = array(
			'plugin'   => self::PLUGIN,
			'kind'     => self::KIND,
			'format'   => 1,
			'edition'  => ControlPlane::edition(),
			'exported' => $day,
			// Whether this site offered products to search (Pro with WooCommerce on a plan that has them): a file from
			// a site that did not keeps the products of the site it is imported into.
			'products' => in_array( 'product', Settings::searchable_post_types(), true ),
			'settings' => Settings::exported(),
		);
		return array(
			'filename' => ( '' !== $site ? $site : 'gorilla' ) . '-search-settings-' . $day . '.json',
			'body'     => (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		);
	}

	/**
	 * The handler of Export settings: the capability, POST only, the nonce; then the file. It changes nothing.
	 */
	public static function handle_export() {
		self::guard();
		check_admin_referer( self::EXPORT );
		$file = self::file();
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Cache-Control: no-store' );
		}
		// A file to download, not a page: JSON built above from the settings' own values, never HTML.
		file_put_contents( 'php://output', $file['body'] );
	}

	/**
	 * The handler of the import: the capability, POST only, the nonce; then the step (upload, save or cancel).
	 */
	public static function handle_import() {
		self::guard();
		// A file larger than PHP's post_max_size empties the whole post, the nonce included: for an administrator
		// (guard() asked first) that is the card's fixed "too large" message, not WordPress's expired-link screen. It
		// changes nothing and reads no part of the upload; the upload form names the action in its address, so
		// admin-post.php still reaches this handler.
		if ( self::post_dropped() ) {
			self::back( 'too_big' );
			return;
		}
		check_admin_referer( self::IMPORT );
		$step = isset( $_POST['step'] ) && is_string( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		if ( 'cancel' === $step ) {
			delete_transient( self::key() );
			self::back( 'cancelled' );
			return;
		}
		if ( 'save' === $step ) {
			$pending = self::pending();
			if ( null === $pending ) {
				self::back( 'expired' );
				return;
			}
			delete_transient( self::key() );
			Settings::import( $pending['values'] );
			self::back( 'saved' );
			return;
		}
		if ( 'upload' !== $step ) {
			wp_die( esc_html__( 'Choose a settings file, then Save these settings or Cancel.', 'gorilla-search' ), '', array( 'response' => 400 ) );
		}
		// A new file replaces a preview not saved.
		delete_transient( self::key() );
		// The upload's parts, each read on its own and cast (PHP does not slash $_FILES); the path is only given to
		// is_uploaded_file() and then read. Read here, after the checks, as every handler reads its own post (Core\Request
		// reads no post).
		$error = isset( $_FILES[ self::FIELD ]['error'] ) && is_numeric( $_FILES[ self::FIELD ]['error'] ) ? (int) $_FILES[ self::FIELD ]['error'] : UPLOAD_ERR_NO_FILE;
		$path  = isset( $_FILES[ self::FIELD ]['tmp_name'] ) && is_string( $_FILES[ self::FIELD ]['tmp_name'] ) ? sanitize_text_field( $_FILES[ self::FIELD ]['tmp_name'] ) : '';
		$name  = isset( $_FILES[ self::FIELD ]['name'] ) && is_string( $_FILES[ self::FIELD ]['name'] ) ? sanitize_text_field( wp_unslash( $_FILES[ self::FIELD ]['name'] ) ) : '';
		$read  = self::upload( $error, $path, self::file_name( $name ) );
		if ( '' !== $read['code'] ) {
			self::back( $read['code'] );
			return;
		}
		if ( array() === self::rows( $read['values'] ) ) {
			self::back( 'same' );
			return;
		}
		set_transient(
			self::PENDING . get_current_user_id(),
			array(
				'values' => $read['values'],
				'name'   => $read['name'],
			),
			self::WAIT
		);
		self::back( 'preview' );
	}

	/**
	 * This user's file waiting for Save these settings, or null.
	 *
	 * @return array{values:array,name:string}|null
	 */
	public static function pending() {
		if ( get_current_user_id() < 1 ) {
			return null;
		}
		$kept = get_transient( self::key() );
		if ( ! is_array( $kept ) || ! isset( $kept['values'] ) || ! is_array( $kept['values'] ) ) {
			return null;
		}
		return array(
			'values' => Settings::clean( $kept['values'] ),
			'name'   => isset( $kept['name'] ) && is_string( $kept['name'] ) ? $kept['name'] : '',
		);
	}

	/**
	 * Ends this user's wait for Save these settings: the card found that the waiting file changes nothing any more (the
	 * settings were changed to its values meanwhile).
	 */
	public static function forget_pending() {
		if ( get_current_user_id() > 0 ) {
			delete_transient( self::key() );
		}
	}

	/**
	 * A file's text read: its known settings, or the code of why it is refused.
	 *
	 * @param string $raw What the file holds.
	 * @return array{code:string,values:array}
	 */
	public static function read( $raw ) {
		$refused = array(
			'code'   => 'wrong_type',
			'values' => array(),
		);
		$raw     = (string) $raw;
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			$refused['code'] = 'too_big';
			return $refused;
		}
		// A byte order mark some editors add.
		if ( 0 === strpos( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		$data = json_decode( $raw, true, 16 );
		if ( ! is_array( $data ) ) {
			return $refused;
		}
		if ( self::holds_secrets( $data ) ) {
			$refused['code'] = 'has_keys';
			return $refused;
		}
		if ( ! isset( $data['plugin'], $data['kind'], $data['settings'] ) || self::PLUGIN !== $data['plugin'] || self::KIND !== $data['kind'] || ! is_array( $data['settings'] ) ) {
			$refused['code'] = 'other_file';
			return $refused;
		}
		$values = Settings::clean( $data['settings'] );
		// A file from a site that did not offer products (the free edition, or Pro on the free plan or without
		// WooCommerce, as its "products" says): the products this shop searches stay chosen. A file without "products"
		// is read by its edition alone.
		$free = ( isset( $data['edition'] ) && 'free' === $data['edition'] ) || ( isset( $data['products'] ) && false === $data['products'] );
		if ( $free && isset( $values['post_types'] ) && in_array( 'product', (array) Settings::get( 'post_types' ), true ) && ! in_array( 'product', $values['post_types'], true ) ) {
			$values['post_types'][] = 'product';
		}
		return array(
			'code'   => '',
			'values' => $values,
		);
	}

	/**
	 * The settings a file's values change, in the schema's order: each row's label, its value now and as Save writes
	 * it (Settings::imported()).
	 *
	 * @param array $values The file's values (clean()).
	 * @return array<int,array{label:string,now:string,file:string}>
	 */
	public static function rows( array $values ) {
		$now   = Settings::get();
		$after = Settings::imported( $values );
		$rows  = array();
		foreach ( Settings::importable() as $key ) {
			if ( ! array_key_exists( $key, $values ) || self::same( $now[ $key ], $after[ $key ] ) ) {
				continue;
			}
			$rows[] = array(
				'label' => self::label( $key ),
				'now'   => self::shown_value( $key, $now[ $key ] ),
				'file'  => self::shown_value( $key, $after[ $key ] ),
			);
		}
		return $rows;
	}

	/**
	 * The card's words for a code; '' for none or an unknown one.
	 *
	 * @param string $code A code of CODES.
	 * @return string
	 */
	public static function message( $code ) {
		$words = array(
			'saved'      => __( 'The settings from the file are saved.', 'gorilla-search' ),
			'cancelled'  => __( 'Nothing was saved. Your settings are as they were.', 'gorilla-search' ),
			'same'       => __( 'This file holds the settings this site has now. Nothing to save.', 'gorilla-search' ),
			'no_file'    => __( 'Choose a settings file first.', 'gorilla-search' ),
			'too_big'    => __( 'This file is too large to be a settings file. Choose the file that Export settings made.', 'gorilla-search' ),
			'wrong_type' => __( 'This is not a settings file. Choose the .json file that Export settings made.', 'gorilla-search' ),
			'other_file' => __( 'This file is not a Gorilla Search settings file. Choose the file that Export settings made.', 'gorilla-search' ),
			'has_keys'   => __( 'This file holds keys or connection details, so it was not read. Export settings never puts them in a file.', 'gorilla-search' ),
			'expired'    => __( 'The preview ended before it was saved. Choose the file again.', 'gorilla-search' ),
		);
		return isset( $words[ $code ] ) ? $words[ $code ] : '';
	}

	/**
	 * The code in the address, one of CODES, else ''.
	 *
	 * @return string
	 */
	public static function code() {
		return Request::query_choice( self::NOTICE, self::CODES );
	}

	/**
	 * Refuses anyone but an administrator (403) and a request that is not a POST (405); each handler then checks its
	 * nonce.
	 */
	private static function guard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		if ( 'POST' !== Request::method() ) {
			wp_die( esc_html__( 'This form is sent with POST only.', 'gorilla-search' ), '', array( 'response' => 405 ) );
		}
	}

	/**
	 * Whether PHP dropped this POST's body because it was larger than post_max_size: a Content-Length above the limit
	 * (a limit of 0 is none), which PHP answers with an empty post and no upload, so no field is read to know it. Only
	 * the length is read, as a number, through Core\Request.
	 *
	 * @return bool
	 */
	private static function post_dropped() {
		$length = Request::content_length();
		if ( $length < 1 ) {
			return false;
		}
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		return $limit > 0 && $length > $limit;
	}

	/**
	 * The uploaded file read: its known settings and its name, or the code of why it is refused. Only a file PHP
	 * received with this request is read, and only up to MAX_BYTES.
	 *
	 * @param int    $error The upload's error code (UPLOAD_ERR_*).
	 * @param string $path  Where PHP put the file.
	 * @param string $name  The file's name, as file_name() gives it.
	 * @return array{code:string,values:array,name:string}
	 */
	private static function upload( $error, $path, $name ) {
		$out = array(
			'code'   => 'no_file',
			'values' => array(),
			'name'   => '',
		);
		if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			$out['code'] = 'too_big';
			return $out;
		}
		if ( UPLOAD_ERR_OK !== $error || '' === $path ) {
			return $out;
		}
		if ( '.json' !== strtolower( substr( $name, -5 ) ) ) {
			$out['code'] = 'wrong_type';
			return $out;
		}
		if ( ! is_uploaded_file( $path ) ) {
			return $out;
		}
		$size = filesize( $path );
		if ( false === $size || $size > self::MAX_BYTES ) {
			$out['code'] = 'too_big';
			return $out;
		}
		try {
			$handle = new \SplFileObject( $path, 'rb' );
			$raw    = $handle->fread( self::MAX_BYTES + 1 );
		} catch ( \Exception $e ) {
			return $out;
		}
		if ( ! is_string( $raw ) ) {
			return $out;
		}
		$read = self::read( $raw );
		return array(
			'code'   => $read['code'],
			'values' => $read['values'],
			'name'   => $name,
		);
	}

	/**
	 * Whether any name in the file, at any depth, reads as a key, a secret or the connection.
	 *
	 * @param array $data The decoded file.
	 * @return bool
	 */
	private static function holds_secrets( array $data ) {
		foreach ( $data as $name => $value ) {
			if ( is_string( $name ) && self::secret_name( $name ) ) {
				return true;
			}
			if ( is_array( $value ) && self::holds_secrets( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a name reads as a key, a secret or the connection (SECRET_NAME). A capital that starts a word inside the
	 * name (after a small letter or a digit, or the last capital of a run before a small letter: apiKey, authToken2,
	 * APIKey) counts as a word start, as an underscore or a hyphen does; the match is then made on the lower-case name.
	 *
	 * @param string $name A name in the file.
	 * @return bool
	 */
	public static function secret_name( $name ) {
		$words = preg_replace( array( '/([a-z0-9])([A-Z])/', '/([A-Z])([A-Z][a-z])/' ), '$1_$2', (string) $name );
		return 1 === preg_match( self::SECRET_NAME, strtolower( is_string( $words ) ? $words : (string) $name ) );
	}

	/**
	 * A file's name as shown on the card: its last part, letters, digits, dots, dashes and underscores only.
	 *
	 * @param string $name The name the browser sent.
	 * @return string
	 */
	private static function file_name( $name ) {
		$parts = preg_split( '#[\\\\/]#', $name );
		$name  = (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', is_array( $parts ) ? (string) end( $parts ) : '' );
		return substr( $name, -100 );
	}

	/**
	 * Whether two values of a setting are the same (the post types in any order).
	 *
	 * @param mixed $a One value.
	 * @param mixed $b The other.
	 * @return bool
	 */
	private static function same( $a, $b ) {
		if ( is_array( $a ) || is_array( $b ) ) {
			$a = array_map( 'strval', (array) $a );
			$b = array_map( 'strval', (array) $b );
			sort( $a );
			sort( $b );
		}
		return $a === $b;
	}

	/**
	 * A setting's name as the Settings tab says it.
	 *
	 * @param string $key The setting.
	 * @return string
	 */
	private static function label( $key ) {
		$labels = array(
			'post_types'        => __( 'What to search', 'gorilla-search' ),
			'show_out_of_stock' => __( 'Show out-of-stock products', 'gorilla-search' ),
			'search_box'        => Page::is_store() ? __( "Use Gorilla Search for my shop's search box", 'gorilla-search' ) : __( "Use Gorilla Search for my site's search box", 'gorilla-search' ),
			'not_found_box'     => __( 'Search box on page not found', 'gorilla-search' ),
			'suggest_grouped'   => __( 'Drop-down: Group the drop-down by type', 'gorilla-search' ),
			'suggest_price'     => __( 'Drop-down: Show price', 'gorilla-search' ),
			'suggest_image'     => __( 'Drop-down: Show image', 'gorilla-search' ),
			'suggest_excerpt'   => __( 'Drop-down: Show short description', 'gorilla-search' ),
			'suggest_time'      => __( 'Drop-down: Show how fast search answered', 'gorilla-search' ),
			'placeholder'       => __( 'Placeholder text', 'gorilla-search' ),
			/* translators: %s: the credit line's words, such as "Powered by Gorilla Search". */
			'credit_link'       => sprintf( __( 'Show "%s" under the drop-down', 'gorilla-search' ), SearchBox::credit_words() ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * A setting's value in words: On or Off, the post types' names, the text or "Empty".
	 *
	 * @param string $key   The setting.
	 * @param mixed  $value Its value.
	 * @return string
	 */
	private static function shown_value( $key, $value ) {
		if ( 'post_types' === $key ) {
			$names = array();
			foreach ( (array) $value as $type ) {
				$object  = get_post_type_object( (string) $type );
				$names[] = $object && isset( $object->labels->name ) ? (string) $object->labels->name : (string) $type;
			}
			return implode( ', ', $names );
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'On', 'gorilla-search' ) : __( 'Off', 'gorilla-search' );
		}
		$value = (string) $value;
		return '' === $value ? __( 'Empty', 'gorilla-search' ) : $value;
	}

	/**
	 * The transient of this user's file.
	 *
	 * @return string
	 */
	private static function key() {
		return self::PENDING . get_current_user_id();
	}

	/**
	 * Back to the Tools tab's card with a code.
	 *
	 * @param string $code A code of CODES.
	 */
	private static function back( $code ) {
		wp_safe_redirect( add_query_arg( self::NOTICE, $code, Page::url( 'tools' ) ) . '#' . self::ANCHOR );
		exit;
	}
}
