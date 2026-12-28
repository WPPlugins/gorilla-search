<?php
/**
 * File: includes/Core/ControlPlane.php
 * Version: 0.1.40
 * Description: The plugin's side of the connection contract with the Gorilla Search service: connect once with the
 *              licence key, a daily status check, disconnect, and the collection call and alias switch a store's key may not
 *              do itself.
 *              The address is built in (search-control.gorillaplugins.com) unless the constant
 *              GORILLA_SEARCH_CONTROL_PLANE_URL is defined (defined empty: no service, "not available"). Refusals are
 *              told apart by their error code. HTTPS only through HostGuard, no redirects, short timeouts; the
 *              licence key goes in the body only and is never part of an answer. Never in the search path: when it
 *              is down, search works.
 *              Connect and status send the edition (edition(): free, or pro
 *              through the filter gorilla_search_edition that Pro's module fills); limits keeps items_cap, the free plan's cap
 *              on published items (absent or 0: none); a connect the website refused because this site already uses
 *              another free key is its own refusal (FREE_KEY_TAKEN, 403 site_has_free_key from the service's v0.1.23);
 *              a site still connected replaces that old free key by a connect with the new key, the store
 *              token and REPLACE_FIELD (connect()'s $replace); while such a replacement's result is not known here,
 *              the status call sends its key for the stored store (status()'s $licence). A connect that sends the
 *              stored connection's store token with another key than the stored one also sends the stored key as
 *              PREVIOUS_FIELD (plain connect and replace alike), which the service does not read yet: it makes a new
 *              store for the new key; the same key, no token, another store's token or a paid plan's key sends
 *              none. A store whose Disconnect the service never confirmed (PendingRelease) stands for the stored one
 *              when its token is sent. Every refusal's reason (REASONS) and support code (SUPPORT_CODE) are read
 *              from its body, each only of its known shape, and the body's retry_after stands in for a missing
 *              Retry-After (refusal()). A refused not_open may carry the date the plan opens (opens, an ISO date from
 *              the service's v0.1.23), kept only as a valid calendar date (opens_date()).
 *              The service's refusals: 403 site_removed and 402 licence_unknown on the status
 *              call (the store ended after its 7 days: the plugin's site_gone and licence_gone stops), 403 site_not_allowed on the status call too (after licence_elsewhere's 7 days); the reasons of
 *              each code in their own lists (UNAVAILABLE_REASONS, WAIT_REASONS, SITE_REASONS); refusal() keeps the wait
 *              as given for its notice, up to SHOWN_MAX; a connect answered with an error code this version does not
 *              know (a 4xx with a JSON error and a support code) is refused, never "no answer"; note_failure() keeps the
 *              reason and the support code for Copy for support. The reasons licence_pace, network_budget,
 *              local_sites_full and key_not_issued; a hosted connection that names no plan may be paid
 *              (maybe_paid()): its key is never sent to be released.
 *              The control plane's security fixes: the 429 reasons licence_checks and unlisted_budget, and site_address, the
 *              reason of a 400 bad_request on connect (REQUEST_REASONS; the code stays the connect's refused, worded
 *              by its reason in Admin\PlanNotices); the 429 reason refused_budget; not_built, the reason of a 401
 *              unknown_store on the status call (STORE_REASONS). The 429 reason free_pace (a free licence's new
 *              sites at a person's pace). Every request sends the site's address as it is kept (site_of()), never
 *              converted. A Disconnect is confirmed only by the contract's answer, 200 with "disconnected": true
 *              (disconnect(); any other 200 is busy); on it a 4xx but 429 with a JSON error code this version does
 *              not list is refused, a definite answer (post()).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Control plane client.
 */
final class ControlPlane {

	const CONTRACT = 1;

	/** Seconds the connect and the status call wait: the service allows itself 20 to make or hand over keys. */
	const SLOW = 25;

	/**
	 * Connects with a licence key (POST /v1/connect), with the store token held: with it the
	 * service keeps that store; without one (a first connect, a fresh start) it makes a new, empty store.
	 *
	 * @param string $licence  The licence key.
	 * @param string $token    The store token held, or '' for none.
	 * @param string $store_id The store the token belongs to (an answer for another store does not keep it).
	 * @param string $by       Who connects, for a failure's reason: BY_OWNER (the connect form), noted here, or
	 *                         BY_AUTOMATIC, whose code is left in deferred for the caller (Licence::fresh_start()).
	 * @param bool   $replace  True: replace the site's old free key with this one, sent as REPLACE_FIELD; only
	 *                         with the store token held, which proves the site to the service.
	 * @return array{ok:bool,error:string,body:array,connection:array,site:string,lost?:bool,status?:int,code?:string,retry_after?:int,reason?:string,support_code?:string,opens?:string,guard?:array|null,noted?:bool,deferred?:string} guard: the node's HostGuard verdict; null (with ok false, bad_answer and the connection) when its addresses fail HostGuard now. noted: this connect's reason is set (the caller's later one does not replace it); deferred: the reason's code an automatic connect leaves to its caller.
	 */
	public static function connect( $licence, $token = '', $store_id = '', $by = self::BY_OWNER, $replace = false ) {
		// This site as the service knows it: the address of the hosted store stored here (Connect again, the
		// automatic reconnect), so one site is never counted as two; with none stored (a first connect, an own server
		// before, a copy's own Connect or its move), this site's address.
		$stored = Connection::stored();
		if ( ( null === $stored || 'hosted' !== $stored['source'] ) && Connection::is_token( $token ) ) {
			// Disconnected while the service could not confirm it (PendingRelease): its store, when this connect sends
			// that store's token, stands for the stored one (its address, and its key as the previous one).
			$pending = PendingRelease::with_token( $token );
			if ( null !== $pending ) {
				$stored = $pending;
			}
		}
		$site = null !== $stored && 'hosted' === $stored['source'] ? self::site_of( $stored ) : Connection::home();
		$body = self::with_token(
			array(
				'licence_key'    => (string) $licence,
				'site_url'       => $site,
				'plugin_version' => GORILLA_SEARCH_VERSION,
				'wp_version'     => get_bloginfo( 'version' ),
				'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'edition'        => self::edition(),
				'contract'       => array( self::CONTRACT ),
			),
			$token
		);
		if ( $replace && isset( $body['store_token'] ) ) {
			// The replacement of an old free key, asked only with the store token that proves the site.
			$body[ self::REPLACE_FIELD ] = true;
		}
		$previous = self::previous_licence( $stored, $body, $licence );
		if ( '' !== $previous ) {
			// Another key pasted on a site still connected: the old key goes with the token (PREVIOUS_FIELD says what the
			// service does with it). In the body only, as the key itself.
			$body[ self::PREVIOUS_FIELD ] = $previous;
		}
		$answer = self::post(
			'/v1/connect',
			$body,
			self::SLOW,
			// The store this connect is for: the one held (Connect again, a copy's move), with or without a token.
			(string) $store_id
		);
		if ( ! $answer['ok'] ) {
			if ( 'not_available' !== $answer['error'] ) {
				// Not when no service is set at all: no request was made, nothing for support.
				$answer = self::noted( $answer, $answer['error'], $by );
			}
			return $answer;
		}
		$connection = self::connection_from( $answer['body'], $licence, $token, $store_id );
		if ( null === $connection ) {
			$answer['ok']    = false;
			$answer['error'] = 'bad_answer';
			return self::noted( $answer, 'bad_answer', $by );
		}
		// The address this connect was made on stays with the store: every later call for it sends the same one.
		$connection['site_url'] = $site;
		$answer['connection'] = $connection;
		// The node's verdict, for the key test that follows (one lookup of the node per connect).
		$answer['guard'] = self::host_guard( $connection );
		if ( null === $answer['guard'] ) {
			// Sound shape, but its addresses fail HostGuard now: not ok for any caller, while the connection stays in
			// the answer so the connect can treat it as no answer, as the daily check does.
			$answer['ok']    = false;
			$answer['error'] = 'bad_answer';
			// Its own reason for support; the caller's later "service_unreachable" does not replace it (note_once()).
			$answer = self::noted( $answer, 'node_address_refused', $by );
		}
		return $answer;
	}

	/**
	 * The stored connection's licence key when this connect replaces it: the body carries the stored hosted
	 * connection's own store token (which proves the site) and a key that is not the stored one; '' otherwise (no
	 * token, another store's token, the same key in any case, no key stored, or a paid plan's key: the service
	 * replaces free keys only, and a paid key is never sent to be released).
	 *
	 * @param array|null $stored  The stored connection (or the store of a release still pending).
	 * @param array      $body    The connect's body, its token added.
	 * @param string     $licence The key this connect sends.
	 * @return string
	 */
	private static function previous_licence( $stored, array $body, $licence ) {
		if ( null === $stored || 'hosted' !== $stored['source'] || self::maybe_paid( $stored ) || ! isset( $body['store_token'] ) || ! Connection::is_token( $stored['store_token'] ) ) {
			return '';
		}
		$old = trim( (string) $stored['licence_key'] );
		if ( '' === $old || LicenceKeys::same_licence( $old, $licence ) || ! hash_equals( (string) $stored['store_token'], (string) $body['store_token'] ) ) {
			return '';
		}
		return $old;
	}

	/**
	 * Whether a connection is on a paid plan: the service named a plan, and not the free one. A connection that names
	 * none (an own server, an earlier answer) is not counted paid.
	 *
	 * @param array|null $connection A connection.
	 * @return bool
	 */
	public static function paid( $connection ) {
		if ( ! is_array( $connection ) || ! isset( $connection['limits']['plan'] ) || ! is_scalar( $connection['limits']['plan'] ) ) {
			return false;
		}
		$plan = (string) $connection['limits']['plan'];
		return '' !== $plan && ! Index\Cap::free( $connection );
	}

	/**
	 * Whether a hosted connection may be on a paid plan: a paid one, or one that names no plan (an older stored
	 * answer). Its key is never sent to be released (previous_licence()); only a connection that names the free plan
	 * is free.
	 *
	 * @param array|null $connection A connection.
	 * @return bool
	 */
	public static function maybe_paid( $connection ) {
		if ( ! is_array( $connection ) || ! isset( $connection['source'] ) || 'hosted' !== $connection['source'] ) {
			return false;
		}
		$named = isset( $connection['limits']['plan'] ) && is_scalar( $connection['limits']['plan'] ) && '' !== (string) $connection['limits']['plan'];
		return ! $named || self::paid( $connection );
	}

	/**
	 * What a refusal's notice shows beside its words, read from connect()'s answer or the copy kept for the next page:
	 * the service's reason when it is one of REASONS, its support code when it has the shape of one, and the wait it
	 * asked for as given (the answer's shown_wait, else its retry_after; whole seconds above 0, at most SHOWN_MAX).
	 * Only those three, each checked again here; nothing else of an answer is kept.
	 *
	 * @param array $answer connect()'s answer, or the kept copy.
	 * @return array{reason?:string,support_code?:string,retry_after?:int}
	 */
	public static function refusal( array $answer ) {
		$out    = array();
		$reason = isset( $answer['reason'] ) ? self::reason_of( $answer['reason'] ) : '';
		if ( '' !== $reason ) {
			$out['reason'] = $reason;
		}
		$code = isset( $answer['support_code'] ) ? self::support_code_of( $answer['support_code'] ) : '';
		if ( '' !== $code ) {
			$out['support_code'] = $code;
		}
		$wait = isset( $answer['shown_wait'] ) ? $answer['shown_wait'] : ( isset( $answer['retry_after'] ) ? $answer['retry_after'] : 0 );
		if ( is_int( $wait ) && $wait > 0 ) {
			$out['retry_after'] = min( self::SHOWN_MAX, $wait );
		}
		return $out;
	}

	/**
	 * A refusal's reason when it is one this version words (REASONS), else ''.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function reason_of( $value ) {
		return is_string( $value ) && in_array( $value, self::REASONS, true ) ? $value : '';
	}

	/**
	 * A support code when the value has its shape (SUPPORT_CODE: GS-ABC123, GS-7K3F-29QX), else ''. Not a secret: it
	 * names the service's record of the refusal.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function support_code_of( $value ) {
		return is_string( $value ) && 1 === preg_match( self::SUPPORT_CODE, $value ) ? $value : '';
	}

	/**
	 * A connect's own reason: kept now for the owner's connect; left in the answer (deferred) for the automatic one,
	 * whose caller keeps it only while the connection it read is still the stored one. Either way marked noted.
	 *
	 * @param array  $answer The connect's answer.
	 * @param string $error  The plugin's error code for this failure.
	 * @param string $by     BY_OWNER or BY_AUTOMATIC.
	 * @return array The answer, marked.
	 */
	private static function noted( array $answer, $error, $by ) {
		if ( self::BY_AUTOMATIC === $by ) {
			$answer['deferred'] = (string) $error;
		} else {
			self::note_failure( $answer, $error, $by );
		}
		$answer['noted'] = true;
		return $answer;
	}

	/**
	 * The last failed connect's reasons, for support: one option per slot, the owner's connects and the
	 * automatic reconnect (the daily check's fresh start), each the HTTP status, a known code and the time only; not
	 * autoloaded.
	 */
	const FAILED_SLOTS = array(
		self::BY_OWNER     => self::FAILED_OWNER,
		self::BY_AUTOMATIC => self::FAILED_AUTOMATIC,
	);

	/** The owner's slot. */
	const FAILED_OWNER = 'gorilla_search_connect_failed_owner';

	/** The automatic reconnect's slot. */
	const FAILED_AUTOMATIC = 'gorilla_search_connect_failed_automatic';

	/** How long each reason is shown (Copy for support). */
	const FAILED_FOR = 7 * DAY_IN_SECONDS;

	/** The slot of the owner's connects (the connect form). */
	const BY_OWNER = 'owner';

	/** The slot of the plugin's automatic reconnect (the daily check's fresh start). */
	const BY_AUTOMATIC = 'automatic';

	/**
	 * The plugin's own codes for a connect that tried to reach the service and failed (known_code() adds them to the
	 * refusal table's): no answer or the service's address refused before the request, and the steps after a 200.
	 */
	const CONNECT_CODES = array( 'busy', 'unsafe_host', 'bad_answer', 'node_address_refused', 'service_key', 'service_unreachable', 'save_failed' );

	/**
	 * Whether an error code is one the plugin knows (the refusal table's service codes and CONNECT_CODES): only such a
	 * code is ever kept or shown; a code from an answer that is not one of them could be anything (a key, a licence).
	 *
	 * @param string $code The code.
	 * @return bool
	 */
	public static function known_code( $code ) {
		return isset( self::REFUSALS[ $code ] ) || in_array( $code, self::CONNECT_CODES, true );
	}

	/**
	 * Keeps the reason of a connect that reached, or tried to reach, the service and failed, in its slot: the HTTP
	 * status (0 when nothing was answered or the service's address was refused before the request), the service's code
	 * when it sent a known one (an unknown one is "other"), else, on a 200 or with no answer, the plugin's own code;
	 * and the time. A form's own refusal, which never tries the service, is not one. A stored connection clears both
	 * slots (forget_failure()).
	 *
	 * @param array  $answer The connect's answer (post()'s, with status and code when the service answered).
	 * @param string $error  The plugin's error code for this failure.
	 * @param string $by     BY_OWNER or BY_AUTOMATIC: the slot.
	 */
	public static function note_failure( array $answer, $error, $by = self::BY_OWNER ) {
		$status = isset( $answer['status'] ) ? (int) $answer['status'] : 0;
		$code   = isset( $answer['code'] ) ? (string) $answer['code'] : '';
		if ( '' === $code && ( 0 === $status || 200 === $status ) ) {
			$code = (string) $error;
		}
		if ( '' !== $code && ! self::known_code( $code ) ) {
			$code = 'other';
		}
		$row = array(
			'status' => $status,
			'code'   => $code,
			'at'     => time(),
		);
		// For support: the service's reason and its support code (the reference of its record), each of its known shape.
		$more = self::refusal( $answer );
		foreach ( array( 'reason', 'support_code' ) as $field ) {
			if ( isset( $more[ $field ] ) ) {
				$row[ $field ] = $more[ $field ];
			}
		}
		if ( self::BY_AUTOMATIC === $by ) {
			update_option( self::FAILED_AUTOMATIC, $row, false );
		} else {
			update_option( self::FAILED_OWNER, $row, false );
		}
	}

	/**
	 * A caller's reason for a connect that failed after connect() returned (the key test, the save): kept unless
	 * connect() already kept this connect's own (the node's addresses refused).
	 *
	 * @param array  $answer connect()'s answer.
	 * @param string $error  The plugin's error code for this failure.
	 * @param string $by     BY_OWNER or BY_AUTOMATIC: the slot.
	 */
	public static function note_once( array $answer, $error, $by = self::BY_OWNER ) {
		if ( empty( $answer['noted'] ) ) {
			self::note_failure( $answer, $error, $by );
		}
	}

	/**
	 * The failed connects' reasons while each is at most 7 days old, read back through the same checks: slot (BY_OWNER,
	 * BY_AUTOMATIC) => reason; a slot missing, old or malformed is left out.
	 *
	 * @return array<string,array{status:int,code:string,at:int,reason?:string,support_code?:string}> code: '' when the
	 *                                                 service sent none; reason and support_code when it sent them.
	 */
	public static function last_failures() {
		$out = array();
		foreach ( self::FAILED_SLOTS as $slot => $option ) {
			$one = get_option( $option, null );
			if ( ! is_array( $one ) || ! isset( $one['status'], $one['code'], $one['at'] ) || ! is_int( $one['status'] ) || ! is_int( $one['at'] ) ) {
				continue;
			}
			$age = time() - $one['at'];
			if ( $age < 0 || $age > self::FAILED_FOR || $one['status'] < 0 || $one['status'] > 599 ) {
				continue;
			}
			$code         = (string) $one['code'];
			$out[ $slot ] = array(
				'status' => $one['status'],
				'code'   => '' === $code || self::known_code( $code ) ? $code : 'other',
				'at'     => $one['at'],
			);
			// The reason and the support code, read again through the same checks as the answer's.
			$out[ $slot ] += array_intersect_key( self::refusal( $one ), array_flip( array( 'reason', 'support_code' ) ) );
		}
		return $out;
	}

	/**
	 * The wait a connect's 503 unavailable or 429 too_many_requests asked for, for its notice: Retry-After's whole
	 * seconds (already bounded by post()) as digits, or '' for any other answer or none given.
	 *
	 * @param array $answer connect()'s answer.
	 * @return string
	 */
	public static function wait_detail( array $answer ) {
		if ( ! isset( $answer['error'], $answer['retry_after'] ) || ! in_array( $answer['error'], array( 'unavailable', 'too_many_requests' ), true ) ) {
			return '';
		}
		$seconds = (int) $answer['retry_after'];
		return $seconds > 0 ? (string) $seconds : '';
	}

	/**
	 * Forgets the failed connects' reasons: both (a stored connection, a disconnect, a deactivation, a block that ended
	 * a connection from the status check or the index's calls; a connect's own block keeps them), or one slot (the
	 * automatic one once the status check finds the store working; the owner's when the fresh start's block ended the
	 * connection).
	 *
	 * @param string $slot BY_OWNER, BY_AUTOMATIC, or '' for both.
	 */
	public static function forget_failure( $slot = '' ) {
		foreach ( self::FAILED_SLOTS as $name => $option ) {
			if ( ( '' === $slot || $name === $slot ) && false !== get_option( $option, false ) ) {
				delete_option( $option );
			}
		}
	}

	/**
	 * The connection in a full answer (connect, or a status check's rotation, plan change or renewal), or null when
	 * the answer does not have the contract's shape. Its addresses are checked by host_guard(), separately. `limits`
	 * keeps only a scalar plan (at most 40 characters), searches_per_second, memory_mb and items_cap (the
	 * published items the plan indexes, kept only when it is a whole number above 0).
	 *
	 * @param array  $body    The answer.
	 * @param string $licence The licence key it was asked with.
	 * @param string $token    The store token held: kept when the answer carries none and is for
	 *                         the store it belongs to.
	 * @param string $store_id The store the held token belongs to.
	 * @return array|null
	 */
	public static function connection_from( array $body, $licence, $token = '', $store_id = '' ) {
		if ( ! self::answer_is_sound( $body ) ) {
			return null;
		}
		$limits = array();
		if ( isset( $body['limits'] ) && is_array( $body['limits'] ) ) {
			if ( isset( $body['limits']['plan'] ) ) {
				// Cut to 40 characters, whole ones: it is shown on Status.
				$plan           = sanitize_text_field( (string) $body['limits']['plan'] );
				$limits['plan'] = mb_substr( $plan, 0, 40 );
			}
			foreach ( array( 'searches_per_second', 'memory_mb' ) as $field ) {
				if ( isset( $body['limits'][ $field ] ) && is_numeric( $body['limits'][ $field ] ) ) {
					$limits[ $field ] = max( 0, (int) $body['limits'][ $field ] );
				}
			}
			// Absent, 0 or anything but a whole number above 0: no cap; never a cap made up from a
			// string or a fraction.
			if ( isset( $body['limits']['items_cap'] ) && is_int( $body['limits']['items_cap'] ) && $body['limits']['items_cap'] > 0 ) {
				$limits['items_cap'] = min( self::ITEMS_CAP_MAX, $body['limits']['items_cap'] );
			}
		}
		$connection = array(
			'source'            => 'hosted',
			'host'              => $body['host'],
			'port'              => isset( $body['port'] ) ? (int) $body['port'] : 443,
			'protocol'          => isset( $body['protocol'] ) && 'http' === $body['protocol'] ? 'http' : 'https',
			'search_host'       => isset( $body['search_host'] ) && is_string( $body['search_host'] ) ? $body['search_host'] : $body['host'],
			'prefix'            => $body['prefix'],
			'admin_key'         => $body['write_key'],
			'search_key'        => $body['search_key'],
			'licence_key'       => (string) $licence,
			'store_id'          => $body['store_id'],
			'store_token'       => self::token_for( $body, $token, $store_id ),
			'limits'            => $limits,
			'typesense_version' => isset( $body['typesense_version'] ) && is_string( $body['typesense_version'] ) ? substr( $body['typesense_version'], 0, 20 ) : '',
			'node'              => self::node_of( $body ),
		);
		return $connection;
	}

	/**
	 * The highest items_cap kept: the plugin lists the newest items of a capped plan in memory (Index\Capped), so a
	 * larger number from an answer is cut to it.
	 */
	const ITEMS_CAP_MAX = 100000;

	/**
	 * The edition this copy reports in connect and status: free, or pro when Pro's module says so
	 * through the filter gorilla_search_edition. It is told to the service for support and its gate per version; it
	 * never decides what a store may do (the plan does).
	 *
	 * @return string free or pro.
	 */
	public static function edition() {
		return 'pro' === apply_filters( 'gorilla_search_edition', 'free' ) ? 'pro' : 'free';
	}

	/** The shape of a server's short id. */
	const NODE = '/^[a-z0-9][a-z0-9-]{0,31}$/D';

	/**
	 * The server's short id in an answer ("fi1", "de1"), or '' when it is missing or has another
	 * shape: it is only shown (Overview, Help's support information), so a strange one is dropped, never a bad answer.
	 *
	 * @param array $body The answer.
	 * @return string
	 */
	public static function node_of( array $body ) {
		return isset( $body['node'] ) && is_string( $body['node'] ) && preg_match( self::NODE, $body['node'] ) ? $body['node'] : '';
	}


	/**
	 * The store token a sound answer leaves the connection with: the answer's own valid token;
	 * else the token held, only when the answer is for the store it belongs to; else none. Another store's answer
	 * never gets the held token.
	 *
	 * @param array  $body     The answer (its shape already checked).
	 * @param string $token    The store token held, or ''.
	 * @param string $store_id The store the held token belongs to.
	 * @return string
	 */
	public static function token_for( array $body, $token, $store_id ) {
		if ( isset( $body['store_token'] ) && Connection::is_token( $body['store_token'] ) ) {
			return (string) $body['store_token'];
		}
		$same = '' !== (string) $store_id && isset( $body['store_id'] ) && $body['store_id'] === (string) $store_id;
		return $same && Connection::is_token( $token ) ? (string) $token : '';
	}

	/**
	 * HostGuard's verdict for a connection's server when it and the search address pass (public addresses that
	 * resolve now), else null. The verdict is passed on to the key test (Licence::probe()), so the node is looked up
	 * once per check or connect. A full status answer that fails only this is kept and tried again: a DNS blip or a
	 * filtered address is not a wrong answer, and a filtered one is never asked.
	 *
	 * @param array $connection A connection (connection_from()).
	 * @return array|null
	 */
	public static function host_guard( array $connection ) {
		$connection = array_merge( Connection::FIELDS, $connection );
		$guard      = HostGuard::check( Connection::base_url( $connection ) );
		if ( ! $guard['ok'] ) {
			return null;
		}
		if ( (string) $connection['search_host'] !== (string) $connection['host'] && ! HostGuard::check( Connection::base_url( $connection, 'search_host' ) )['ok'] ) {
			return null;
		}
		return $guard;
	}

	/**
	 * Whether a connect answer has the contract's shape: host names, a port, a store number t<digits>, a store
	 * prefix, keys of sane length, and a plan name that is text. The addresses are checked by host_guard().
	 *
	 * @param array $body The answer.
	 * @return bool
	 */
	private static function answer_is_sound( array $body ) {
		$host = '/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/iD';
		if ( empty( $body['host'] ) || ! is_string( $body['host'] ) || ! preg_match( $host, $body['host'] ) ) {
			return false;
		}
		if ( isset( $body['search_host'] ) && ( ! is_string( $body['search_host'] ) || ! preg_match( $host, $body['search_host'] ) ) ) {
			return false;
		}
		if ( isset( $body['port'] ) && ( ! is_int( $body['port'] ) || $body['port'] < 1 || $body['port'] > 65535 ) ) {
			return false;
		}
		if ( empty( $body['prefix'] ) || ! is_string( $body['prefix'] ) || ! preg_match( '/^[a-z0-9_]{2,24}$/D', $body['prefix'] ) ) {
			return false;
		}
		// The status and disconnect calls name the store by it, and it goes into the database; its names start with
		// it (prefix t<id>_).
		if ( ! isset( $body['store_id'] ) || ! is_string( $body['store_id'] ) || ! preg_match( '/^t[0-9]{1,12}$/D', $body['store_id'] ) || $body['store_id'] . '_' !== $body['prefix'] ) {
			return false;
		}
		foreach ( array( 'write_key', 'search_key' ) as $field ) {
			if ( empty( $body[ $field ] ) || ! is_string( $body[ $field ] ) || strlen( $body[ $field ] ) > 200 ) {
				return false;
			}
		}
		// A store token, when the answer carries one, has exactly the agreed shape; a JSON null is
		// no token.
		if ( isset( $body['store_token'] ) && ! Connection::is_token( $body['store_token'] ) ) {
			return false;
		}
		return ! isset( $body['limits']['plan'] ) || is_scalar( $body['limits']['plan'] );
	}

	/**
	 * The daily check (POST /v1/status), with key_hint: the first 12 hex characters of SHA-256 of the write key in
	 * use, so a rotation whose answer was lost is handed over again. Never a key.
	 *
	 * @param int    $documents Documents in the store's collections.
	 * @param string $licence   The key to send in place of the stored one, or '' for the stored one: the key a
	 *                          replacement of an old free key sent when its result is not known here
	 *                          (Licence::keep_adopt()), with the store's own token and key_hint, so the service answers
	 *                          for the store under that key or refuses it.
	 * @return array
	 */
	public static function status( $documents = 0, $licence = '' ) {
		$connection = Connection::stored();
		if ( null === $connection ) {
			return self::failure( 'not_connected' );
		}
		return self::post(
			'/v1/status',
			self::with_token(
				array(
					'licence_key'    => '' !== (string) $licence ? (string) $licence : $connection['licence_key'],
					'site_url'       => self::site_of( $connection ),
					'store_id'       => $connection['store_id'],
					'documents'      => max( 0, (int) $documents ),
					'plugin_version' => GORILLA_SEARCH_VERSION,
					'edition'        => self::edition(),
					'key_hint'       => self::key_hint( (string) $connection['admin_key'] ),
				),
				$connection['store_token']
			),
			self::SLOW
		);
	}

	/**
	 * A write key's fingerprint for the status call: it names the key without revealing it.
	 *
	 * @param string $write_key The write key.
	 * @return string 12 lowercase hex characters.
	 */
	public static function key_hint( $write_key ) {
		return substr( hash( 'sha256', (string) $write_key ), 0, 12 );
	}

	/**
	 * Disconnects (POST /v1/disconnect): the control plane deletes the store's keys. Confirmed only by the contract's
	 * answer, 200 with "disconnected": true; any other 200 (a page in front of the service, another body) is busy,
	 * so a kept release is sent again (PendingRelease).
	 *
	 * @param array|null $connection The connection to release (one not stored yet), or null for the stored one.
	 * @param int        $timeout    Seconds to wait (uninstall waits 5 at most).
	 * @return array
	 */
	public static function disconnect( $connection = null, $timeout = 10 ) {
		$connection = null === $connection ? Connection::stored() : array_merge( Connection::FIELDS, $connection );
		if ( null === $connection ) {
			return self::failure( 'not_connected' );
		}
		$answer = self::post( '/v1/disconnect', self::store_body( $connection ), $timeout );
		if ( $answer['ok'] && ( ! isset( $answer['body']['disconnected'] ) || true !== $answer['body']['disconnected'] ) ) {
			$busy           = self::failure( 'busy' );
			$busy['status'] = 200;
			return $busy;
		}
		return $answer;
	}

	/**
	 * Asks the control plane to point an alias at a collection (POST /v1/alias).
	 *
	 * @param string     $alias         Alias (with the store's prefix).
	 * @param string     $collection    Collection (with the store's prefix).
	 * @param bool       $drop_previous Delete the collection the alias pointed at before.
	 * @param bool       $is_empty      The collection is meant to be empty: its source
	 *                                  counted 0 documents and it holds 0. Sent as "empty": true only then.
	 * @param array|null $built_for     The connection the alias was built for (Indexer); null for the usable one. Either
	 *                                  way it is sent only while it is still the usable one, with the token stored now,
	 *                                  as the collection call does.
	 * @return array
	 */
	public static function alias( $alias, $collection, $drop_previous = true, $is_empty = false, $built_for = null ) {
		// A stopped store sends nothing; read past this request's caches (another request may have stored meanwhile).
		$connection = Connection::fresh();
		if ( null === $connection || '' !== Connection::stop_reason( $connection, true ) ) {
			return self::failure( 'not_connected' );
		}
		if ( is_array( $built_for ) && ( $connection['store_id'] !== $built_for['store_id'] || ! LicenceKeys::same_licence( $connection['licence_key'], $built_for['licence_key'] ) ) ) {
			// Another store or licence now: this alias is not its to point.
			return self::failure( 'not_connected' );
		}
		$more = array(
			'alias'         => (string) $alias,
			'collection'    => (string) $collection,
			'drop_previous' => (bool) $drop_previous,
		);
		if ( true === $is_empty ) {
			$more['empty'] = true;
		}
		return self::post( '/v1/alias', self::store_body( $connection, $more ) );
	}

	/** The collection call's body bound (256 KiB; the other calls keep 16 KiB). */
	const COLLECTION_BODY = 262144;

	/**
	 * Makes a hosted store's collection (POST /v1/collection): the store's write key may not create or
	 * change collections (a rule of the service), so the service makes it in the store's prefix from the schema
	 * the plugin used to send Typesense itself. The same name and schema sent again answer 200 again, so a lost answer
	 * is safe to repeat. Sent only from the usable connection: a stopped store sends nothing.
	 *
	 * @param array      $schema     name, fields and token_separators.
	 * @param array|null $connection The connection the name was made for (Indexer::start()); null reads the usable one.
	 *                               Either way it is sent only while it is still the usable connection.
	 * @return array ok when the service made (or had made) exactly this name.
	 */
	public static function collection( array $schema, $connection = null ) {
		$connection = null === $connection ? Connection::get() : $connection;
		// Read past this request's caches: another request may have connected something else since the start read it,
		// and a stopped store sends nothing.
		$usable = Connection::fresh();
		if ( null === $usable || null === $connection || '' !== Connection::stop_reason( $usable, true ) || $usable['store_id'] !== $connection['store_id'] || ! LicenceKeys::same_licence( $usable['licence_key'], $connection['licence_key'] ) ) {
			// Nothing usable, or another connection now: the name carries the other one's prefix.
			return self::failure( 'not_connected' );
		}
		$name = isset( $schema['name'] ) ? (string) $schema['name'] : '';
		// The same store: its token as stored now (a status check may have stored its first one meanwhile).
		$body = self::store_body(
			$usable,
			array(
				'contract' => array( self::CONTRACT ),
				'schema'   => $schema,
			)
		);
		if ( strlen( (string) wp_json_encode( $body ) ) > self::COLLECTION_BODY ) {
			// Over the service's bound it would answer 413: not sent at all. Its own code: Client's too_large is an answer
			// over its limit, a different thing.
			return self::failure( 'schema_too_large' );
		}
		$answer = self::post( '/v1/collection', $body, self::SLOW );
		if ( $answer['ok'] && ( ! isset( $answer['body']['name'] ) || $name !== $answer['body']['name'] ) ) {
			// Another name, or none: not the collection asked for.
			return self::failure( 'bad_answer' );
		}
		return $answer;
	}

	/**
	 * The body of a call for a store the service knows (disconnect, alias, collection): the licence, the address the
	 * store was connected on (site_of(), the same on every request, whatever a filter makes of home_url()), the store
	 * and its token when held, then the call's own fields, built in one place.
	 *
	 * @param array $connection The connection the call is for.
	 * @param array $more       The call's own fields.
	 * @return array
	 */
	private static function store_body( array $connection, array $more = array() ) {
		return self::with_token(
			array_merge(
				array(
					'licence_key' => $connection['licence_key'],
					'site_url'    => self::site_of( $connection ),
					'store_id'    => $connection['store_id'],
				),
				$more
			),
			$connection['store_token']
		);
	}

	/**
	 * The address the service knows a connection's store by: the site_url kept with the connection since its connect,
	 * sent as it is (the service matches a store by it, so a call that named another address, such as a language
	 * folder more or less, would not find the store). A connection that holds none is on this site's address.
	 *
	 * @param array $connection A connection.
	 * @return string
	 */
	private static function site_of( array $connection ) {
		return isset( $connection['site_url'] ) && is_string( $connection['site_url'] ) && '' !== $connection['site_url'] ? $connection['site_url'] : Connection::home();
	}

	/**
	 * A request body with the store token added when one of the contract's shape is held: in
	 * the JSON body only, never in a URL.
	 *
	 * @param array $body  The request body.
	 * @param mixed $token The store token held, or ''.
	 * @return array
	 */
	private static function with_token( array $body, $token ) {
		if ( Connection::is_token( $token ) ) {
			$body['store_token'] = (string) $token;
		}
		return $body;
	}

	/** The control plane's address when wp-config.php sets none (the built-in address of the licence plan). */
	const DEFAULT_URL = 'https://search-control.gorillaplugins.com';

	/**
	 * The control plane's address: GORILLA_SEARCH_CONTROL_PLANE_URL when defined (tests, staging; defined empty, no
	 * control plane at all), else the built-in one.
	 *
	 * @return string
	 */
	public static function base_url() {
		if ( ! self::built_in() ) {
			$url = constant( 'GORILLA_SEARCH_CONTROL_PLANE_URL' );
			return is_string( $url ) ? untrailingslashit( $url ) : '';
		}
		return self::DEFAULT_URL;
	}

	/**
	 * Whether the address is the built-in one (no GORILLA_SEARCH_CONTROL_PLANE_URL in wp-config.php).
	 *
	 * @return bool
	 */
	public static function built_in() {
		return ! defined( 'GORILLA_SEARCH_CONTROL_PLANE_URL' );
	}

	/**
	 * The collection call's own refusals; REFUSALS lists them for that call alone (a test ties the two). Unknown
	 * at the alias switch, so a build there is tried again rather than stopped.
	 */
	const COLLECTION_CODES = array( 'bad_request', 'collection_exists', 'too_many_collections' );

	/** Every call the plugin makes to the service, by its path's last part. */
	const CALLS = array( 'connect', 'status', 'disconnect', 'alias', 'collection' );

	/** Every call but connect: the calls made for a store the service knows. */
	const STORE_CALLS = array( 'status', 'disconnect', 'alias', 'collection' );

	/**
	 * The control plane's refusal codes: its code => [ the status it comes with,
	 * the plugin's error, the calls it applies to ]. Anything else (a page from the network in front, a code this
	 * version does not know, a known code on another call or with another status) is the service not answering.
	 */
	const REFUSALS = array(
		'unknown_licence'      => array( 401, 'licence_unknown', array( 'connect' ) ),
		'unknown_store'        => array( 401, 'store_unknown', self::STORE_CALLS ),
		'licence_ended'        => array( 402, 'licence_ended', self::CALLS ),
		'no_search_plan'       => array( 402, 'no_search_plan', self::CALLS ),
		// On the status call too: the store ended after the 7 days of licence_elsewhere (a stop).
		'site_not_allowed'     => array( 403, 'site_not_allowed', array( 'connect', 'status' ) ),
		// The store ended after the 7 days of site_removed or licence_unknown (stops; the plugin's own
		// names, so neither reads as the connect's unknown key). On the status call only: at the alias switch they stay
		// no verdict, so the build is tried again, and the daily check writes the stop.
		'site_removed'         => array( 403, 'site_gone', array( 'status' ) ),
		'licence_unknown'      => array( 402, 'licence_gone', array( 'status' ) ),
		'forbidden'            => array( 403, 'forbidden', self::STORE_CALLS ),
		'contract_unsupported' => array( 409, 'contract', self::CALLS ),
		'collection_empty'     => array( 409, 'collection_empty', self::STORE_CALLS ),
		// The collection call's own refusals, the connect gate, a blocked licence.
		'bad_request'          => array( 400, 'bad_request', array( 'collection' ) ),
		'collection_exists'    => array( 409, 'collection_exists', array( 'collection' ) ),
		'too_many_collections' => array( 429, 'too_many_collections', array( 'collection' ) ),
		'not_open'             => array( 403, 'not_open', array( 'connect' ) ),
		// The website refused a second free key on one site (403 from the service's v0.1.23; before it, 401
		// unknown_licence).
		self::FREE_KEY_TAKEN   => array( 403, self::FREE_KEY_TAKEN, array( 'connect' ) ),
		'blocked'              => array( 403, 'blocked', self::CALLS ),
		// On connect the service's own wait answers have their own words; on every other call they stay busy.
		'unavailable'          => array( 503, 'unavailable', array( 'connect' ) ),
		'too_many_requests'    => array( 429, 'too_many_requests', array( 'connect' ) ),
	);

	/**
	 * The code of a connect refused because this site already uses another free key: the website's licence error
	 * site_has_free_key, mapped to its own words (Admin\PlanNotices). The
	 * service passes it on as 403 site_has_free_key from its v0.1.23; until then it answers 401
	 * unknown_licence.
	 */
	const FREE_KEY_TAKEN = 'site_has_free_key';

	/**
	 * The connect body's field that asks the service to replace the site's old free key with the one sent (the
	 * service's agreed shape: a connect with the new key, this field true and the store token). The name is the
	 * shape agreed, not the final one: it waits for the contract text that comes with the service's v0.1.23, and
	 * changes here only.
	 */
	const REPLACE_FIELD = 'replace';

	/**
	 * The connect body's field that carries the stored connection's key when another key is sent with its store token
	 * (previous_licence_key). The service does not read it yet: it finds a store by its key and token together, so for a
	 * paid key in place of a free one it makes a new store, and the plugin gives the free store back once the new
	 * connection is saved (Connect::store()).
	 */
	const PREVIOUS_FIELD = 'previous_licence_key';

	/**
	 * The date a refused not_open names for the plan's opening (the service's optional opens, v0.1.23): an ISO date
	 * YYYY-MM-DD that is a real calendar date between 2020 and 2099, else ''. Read again before it is shown.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function opens_date( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(20[2-9][0-9])-([01][0-9])-([0-3][0-9])$/D', $value, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : '';
	}

	/**
	 * The reasons of a 429 too_many_requests (every 429 on connect names one), each worded by
	 * Admin\PlanNotices: the site's lock busy (retry_now), 30 connects of one store in an hour (store_hourly), a key's
	 * new stores on one site at a person's pace (key_pace), the key's stores on this site all in use
	 * (site_stores_in_use), the service's own budget of licence checks a minute (licence_budget, never the caller's
	 * key), unknown keys for one site from one network (bad_attempts: a shared network's other tenants may cause
	 * it), one address's connects in a minute (address_rate, nginx), a licence's new sites faster than any rollout
	 * (licence_pace: 200 in 10 minutes, 500 a day), the first checks of unknown keys from one network this minute
	 * (network_budget, issued keys included); and an older service's site_daily, licence_hourly and
	 * licence_daily. key_pace is 30 new stores in 10 minutes or 120 in an hour; one key's checks with the
	 * licence server over all its sites (licence_checks: 30 in a minute, 300 in an hour); the share of the licence
	 * server's minute for keys not on the issued list (unlisted_budget: never a verdict on the key); the licence
	 * server could not check this key right now (refused_budget: never a refusal kept from before); a free licence
	 * connected on many new sites in a short time (free_pace: 10 in an hour, 30 a day, local and staging copies not
	 * counted). The plugin never presses again by itself: each wait is shown to the person.
	 */
	const WAIT_REASONS = array( 'retry_now', 'store_hourly', 'key_pace', 'site_stores_in_use', 'licence_budget', 'bad_attempts', 'address_rate', 'licence_pace', 'network_budget', 'licence_checks', 'unlisted_budget', 'refused_budget', 'free_pace', 'site_daily', 'licence_hourly', 'licence_daily' );

	/**
	 * The reasons of a 503 unavailable, each with its short wait: the licence server down (licence_server_down, 60 s),
	 * the licence calls' slots full (licence_slots, 5 s), no node with room (no_room, 5 min), a wrong setting
	 * (misconfigured, 5 min), a key hand-over within the hour (keys_recent, status), a fault of ours (service_fault,
	 * 30 s). None of them says anything about the key: a working connection keeps working.
	 */
	const UNAVAILABLE_REASONS = array( 'licence_server_down', 'licence_slots', 'no_room', 'misconfigured', 'keys_recent', 'service_fault' );

	/**
	 * The reasons of a 403 site_not_allowed and of the status call's ends: the key active on its limit of other sites
	 * (active_elsewhere, with the site), this store's token sent while the store is in use at its own site
	 * (token_store_in_use, with the site and its wait), the site removed from the key (not_active_on_this_site,
	 * site_removed) and a key the licence server no longer knows (key_not_known, licence_unknown);
	 * local_sites_full (the licence's development and staging sites all in use, with the one used longest ago as
	 * site; a silent one makes room by itself, so it comes only when every one is in use) and, on a 401
	 * unknown_licence, key_not_issued (a key not on the website's list of issued keys yet).
	 */
	const SITE_REASONS = array( 'active_elsewhere', 'token_store_in_use', 'local_sites_full', 'not_active_on_this_site', 'key_not_known', 'key_not_issued' );

	/**
	 * The reasons of a 400 bad_request on connect: the site's address holds a character the licence server
	 * would read differently a second time (site_address). The code is listed for the collection call only, so on
	 * connect it is the refused answer (post()), worded by this reason.
	 */
	const REQUEST_REASONS = array( 'site_address' );

	/**
	 * The reasons of a 401 unknown_store on the status call: a free store that never built its search index within a
	 * day of being made, released so its site is free for its owner (not_built). The daily check's fresh start
	 * connects again, as for any unknown store; its notice, when that cannot be done, says why.
	 */
	const STORE_REASONS = array( 'not_built' );

	/** Every reason this version words: any other is not kept, and the code's own words stand. */
	const REASONS = array( ...self::WAIT_REASONS, ...self::UNAVAILABLE_REASONS, ...self::SITE_REASONS, ...self::REQUEST_REASONS, ...self::STORE_REASONS );

	/**
	 * The longest wait a refusal's notice says, in seconds: a week (token_store_in_use asks up to 48 hours). The
	 * daily check's own wait stays at most RETRY_MAX.
	 */
	const SHOWN_MAX = 7 * DAY_IN_SECONDS;

	/** The shape of a support code: GS- and one or two groups of 3 to 8 capitals and digits. */
	const SUPPORT_CODE = '/^GS-[A-Z0-9]{3,8}(?:-[A-Z0-9]{3,8})?$/D';

	/** The service's own wait answers on connect: its codes, listed for connect only. */
	const WAIT_CODES = array( 'unavailable', 'too_many_requests' );

	/**
	 * The longest Retry-After taken from the service, in seconds: 23 hours. The daily check's wait is cut further to
	 * end before the next scheduled run (Licence::next_run()), so it never swallows that run.
	 */
	const RETRY_MAX = 23 * HOUR_IN_SECONDS;

	/**
	 * One POST with the contract's answers mapped to error codes.
	 *
	 * @param string      $path    Path.
	 * @param array       $body    JSON body.
	 * @param int         $timeout Seconds to wait.
	 * @param string|null $store   The store the call is made for (null: the body's store_id; connect names it).
	 * @return array{ok:bool,error:string,body:array,connection:array,site:string,lost?:bool,status?:int,code?:string,retry_after?:int,shown_wait?:int,reason?:string,support_code?:string,opens?:string} status: the HTTP status (0 for no answer; absent when no request was made); code: the service's error code when the refusal table lists it, '' for none, else other; retry_after: whole seconds, at most RETRY_MAX; shown_wait: the same, at most SHOWN_MAX.
	 */
	private static function post( $path, array $body, $timeout = 10, $store = null ) {
		$base = self::base_url();
		if ( '' === $base ) {
			return self::failure( 'not_available' );
		}
		$guard = HostGuard::check( $base );
		if ( ! $guard['ok'] ) {
			// The built-in address failing its checks (DNS down, a split-horizon resolver) is the service not
			// answering, not an address the admin typed; one set in wp-config.php is the admin's to fix.
			return self::failure( self::built_in() ? 'busy' : 'unsafe_host' );
		}
		$response = Client::send(
			$base . $path,
			array(
				'method'              => 'POST',
				'timeout'             => max( 1, min( self::SLOW, (int) $timeout ) ),
				'redirection'         => 0,
				'limit_response_size' => 65536,
				'headers'             => array( 'Content-Type' => 'application/json' ),
				'body'                => wp_json_encode( $body ),
			),
			$guard
		);
		if ( is_wp_error( $response ) ) {
			// No answer at all (a timeout, a dropped connection): the request may have been done, so the caller may send
			// it again at once where that is safe (the collection call).
			$lost           = self::failure( 'busy' );
			$lost['lost']   = true;
			$lost['status'] = 0;
			return $lost;
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		if ( 200 === $status ) {
			$answer           = self::failure( '' );
			$answer['ok']     = true;
			$answer['body']   = $decoded;
			$answer['status'] = 200;
			return $answer;
		}
		$error   = isset( $decoded['error'] ) && is_string( $decoded['error'] ) ? $decoded['error'] : '';
		$refusal = isset( self::REFUSALS[ $error ] ) ? self::REFUSALS[ $error ] : null;
		$applies = null !== $refusal && $refusal[0] === $status && in_array( substr( $path, 4 ), $refusal[2], true );
		// At the alias switch a refusal this version does not know is a refusal: the build stops and Status says so,
		// rather than trying again as if the service were busy. Only the answers a service gives to a request
		// it understood and turned down (400, 409, 422) with an error code it does not list; a timeout, a 404 (a
		// gateway or a deploy may say not found), a proxy's or firewall's answer, or a known code at an unexpected
		// status stays busy, so the built collection is kept and the switch tried again.
		// The collection call's own codes and the connect's two wait codes count as unknown here; any other listed
		// code at an unexpected status stays busy.
		$unknown = '/v1/alias' === $path && in_array( $status, array( 400, 409, 422 ), true ) && '' !== $error && ( null === $refusal || in_array( $error, self::COLLECTION_CODES, true ) || in_array( $error, self::WAIT_CODES, true ) );
		// On connect, the service's own refusal (a 4xx but 429, with a JSON error code and a support code) that this
		// version does not list for connect is a refusal: its notice says so, never that the service did not answer.
		// A page in front of the service carries no support code, so it stays busy.
		$unknown = $unknown || ( ! $applies && '/v1/connect' === $path && $status >= 400 && $status < 500 && 429 !== $status && '' !== $error && '' !== self::support_code_of( isset( $decoded['support_code'] ) ? $decoded['support_code'] : '' ) );
		// On Disconnect, any 4xx but 429 with a JSON error code this version does not list for it is the service's own
		// answer (the live service sends no support code): the store or its key is gone or refused there for good, so
		// a kept release is settled. A wait (429), a 5xx, no answer or a page without a code stays busy.
		$unknown = $unknown || ( ! $applies && '/v1/disconnect' === $path && $status >= 400 && $status < 500 && 429 !== $status && '' !== $error );
		if ( $applies && 'blocked' === $error ) {
			// A block ends the connection only when it names the store the call was made for (the control plane puts
			// store_id in every blocked answer). Another store, none (a connect that sent no token, or a page
			// from something in front of the service with that body): its words are shown, nothing is ended.
			if ( null === $store ) {
				$store = isset( $body['store_id'] ) ? (string) $body['store_id'] : '';
			}
			$named = isset( $decoded['store_id'] ) && is_string( $decoded['store_id'] ) ? $decoded['store_id'] : '';
			if ( '' === $store || $named !== $store ) {
				$refusal[1] = 'blocked_key';
			}
		}
		$answer = self::failure( $applies ? $refusal[1] : ( $unknown ? 'refused' : 'busy' ) );
		// For support and the daily check's wait only: the status, the service's code when the refusal table lists it
		// (none: '', else 'other'; the plugin's own connect codes are never taken from an answer), and Retry-After
		// in whole seconds, bounded (0 when absent or not a number).
		$answer['status']     = $status;
		$answer['code']       = '' === $error ? '' : ( isset( self::REFUSALS[ $error ] ) ? $error : 'other' );
		$answer['shown_wait'] = self::retry_after( $response, self::SHOWN_MAX );
		if ( 0 === $answer['shown_wait'] && isset( $decoded['retry_after'] ) && is_int( $decoded['retry_after'] ) && $decoded['retry_after'] > 0 ) {
			// The body's wait when no header came through (a proxy that drops it), bounded as the header's.
			$answer['shown_wait'] = (int) min( self::SHOWN_MAX, $decoded['retry_after'] );
		}
		// The daily check's wait: the same, at most RETRY_MAX; the notice says the wait as given (refusal()).
		$answer['retry_after'] = (int) min( self::RETRY_MAX, $answer['shown_wait'] );
		// The reason and the support code every refusal carries (the service's support record), each only of its known
		// shape: shown with the refusal's words, never anything else of the answer.
		$answer['reason']       = self::reason_of( isset( $decoded['reason'] ) ? $decoded['reason'] : '' );
		$answer['support_code'] = self::support_code_of( isset( $decoded['support_code'] ) ? $decoded['support_code'] : '' );
		if ( in_array( $status, array( 502, 504 ), true ) ) {
			// A gateway that lost the service's answer: the same as no answer.
			$answer['lost'] = true;
		}
		if ( $applies && 'site_not_allowed' === $error && isset( $decoded['site'] ) && is_string( $decoded['site'] ) ) {
			// At most 255 characters: it is shown in a notice and kept a minute.
			$answer['site'] = mb_substr( sanitize_text_field( $decoded['site'] ), 0, 255 );
		}
		if ( $applies && 'not_open' === $error ) {
			// The date the plan opens, when the service names one (v0.1.23); '' for none or anything but a date.
			$answer['opens'] = self::opens_date( isset( $decoded['opens'] ) ? $decoded['opens'] : '' );
		}
		return $answer;
	}

	/**
	 * An answer's Retry-After in seconds, at most $max; 0 when it is missing, a date or anything but digits.
	 *
	 * @param array $response The HTTP response.
	 * @param int   $max      The most it may be.
	 * @return int
	 */
	private static function retry_after( $response, $max = self::RETRY_MAX ) {
		$value = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( ! is_string( $value ) || ! preg_match( '/^\s*([0-9]{1,10})\s*$/D', $value, $m ) ) {
			return 0;
		}
		return (int) min( $max, (int) $m[1] );
	}

	/**
	 * A failed answer.
	 *
	 * @param string $error Error code.
	 * @return array
	 */
	private static function failure( $error ) {
		return array(
			'ok'         => false,
			'error'      => $error,
			'body'       => array(),
			'connection' => array(),
			'site'       => '',
		);
	}
}
