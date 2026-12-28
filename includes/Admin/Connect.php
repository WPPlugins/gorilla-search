<?php
/**
 * File: includes/Admin/Connect.php
 * Version: 0.1.106
 * Description: The three connection forms' handlers (admin-post): connect with a Gorilla hosting key, connect an
 *              own Typesense server or Typesense Cloud, and disconnect. Each checks that the user may manage the
 *              site's options (an administrator, not a shop manager: the connection decides where every query and
 *              product goes; on a network the own-server connect also needs the network's options), then its own
 *              nonce, then reads its own fields from the request, acts, tests the connection before storing it, and
 *              returns to the page with one notice code. The own-server connect sends only to port 443 or 8108
 *              (the gorilla_search_own_server_ports filter adds more) and answers every failure of the address with
 *              the same notice. Keys go to storage encrypted, exactly as typed, and are never put in a URL, a notice
 *              or a log. What a module does with a license for updates happens at this file's hooks: before a
 *              connection is saved (gorilla_search_connecting, which may stop the connect with a notice code), when it
 *              was not saved (gorilla_search_connect_not_saved) or was (gorilla_search_connected), and around
 *              Disconnect (gorilla_search_disconnecting, gorilla_search_connection_cleared,
 *              gorilla_search_disconnected); the license that serves updates is the one whose fingerprint
 *              gorilla_search_updates_licence answers. A hook is given a connection's source, identity and license
 *              fingerprint only (licence_view()), never its license, keys or store token, so the hooks stop handing the
 *              key to every listener (hygiene, not a boundary against code on the site); the licenses are held while
 *              the hooks run, for the module that acts on them (LicenceKeys::held()). The setup screen's "Connect and
 *              install" also installs and activates the background helper once the connection is stored
 *              and every step after it is done (Helper::install(), which checks the install_plugins capability
 *              itself), then queues what the connect could not queue without it (the index's start or a copy's repair,
 *              the status checks); a refused connect installs nothing, and a failed install leaves the stored
 *              connection as it is. The own-server form's license is read only where Pro's module said it gives the
 *              field (the feature own_licence, which only a loaded module can add) and the form's slot is filled:
 *              another plugin that fills the slot in the free edition never makes it read or store a license.
 *              A refused not_open passes the date the service named (ControlPlane opens) to its notice. A connect
 *              refused because this site already has another free key, while the site is still connected to its
 *              store, keeps the pasted key for this user for ten minutes, encrypted (keep_replace()), and the notice
 *              offers to replace the old key: handle_replace_free_key() (admin-post gorilla_search_replace_free_key,
 *              administrators only, its nonce) sends the same connect with the store token and
 *              ControlPlane::REPLACE_FIELD; the store and its index stay. The kept key is sealed for its user, its
 *              store and the stored connection (Licence::identity()) and forgotten at every connect, disconnect,
 *              successful store and logout; a replace holds a short per-user lock, and only the request whose delete
 *              removes the kept key sends it; an answer with another store is given back; a block of the store held
 *              ends its connection; a busy service keeps the key for another try; a lost answer, or one the service
 *              accepted whose keys failed their test or were not saved, leaves the key for the status check to adopt
 *              (Licence::keep_adopt()) and runs it, and any refusal changes nothing. A successful replace lands on
 *              Overview. An unconfirmed Disconnect keeps its store's token and key (Core\PendingRelease), sent with a key
 *              pasted meanwhile; a free key never replaces a named paid plan the service has not stopped
 *              (paid_plan_active: the free store is given back); a refused connect keeps its reason and support code.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Client;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\ControlPlane;
use GorillaSearch\Core\Crypto;
use GorillaSearch\Core\HostGuard;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Repair;
use GorillaSearch\Core\Index\Tables;
use GorillaSearch\Core\Licence;
use GorillaSearch\Core\LicenceKeys;
use GorillaSearch\Core\PendingRelease;
use GorillaSearch\Core\ScopedKey;
use GorillaSearch\Core\Search\Search;
use GorillaSearch\Core\Settings;
use GorillaSearch\Core\SiteMark;
use GorillaSearch\Plugin;

/**
 * Connection handlers.
 *
 * A hosted connect sends the licence key (exactly 32 hex characters; anything else is refused before it is sent)
 * and the store token held, then tests the keys the service returns on the node (Licence::probe()): a new store
 * whose keys fail is given back, the same store keeps them as a candidate or stops for a reconnect. On a copy of
 * the site only the move button sends the copied connection's token. An own-server connect checks that the admin
 * key can make and delete a collection and an alias under its prefix and read the names <prefix>products and
 * <prefix>content; a module's hook may then act on its license before saving. store() saves, resets or adopts the
 * index at once, does the local writes, then makes the browser key and releases the previous connection's keys.
 * Disconnect asks on the page first and keeps the licence for later updates (Forget licence deletes it). Every
 * refusal returns to the view its form posted.
 *
 * A second site on the same own-server prefix (1.0.1): when <prefix>products or <prefix>content carries another
 * site's mark (Core\SiteMark), the own-server connect stops before anything is changed (no search key made, nothing
 * saved), keeps itself for the choice (PrefixInUse) and opens the page "This prefix is already in use";
 * handle_prefix_choice() (admin-post gorilla_search_prefix_choice, administrators only, its nonce) connects with
 * another prefix, or replaces that index (a new index is built, never the other site's kept as this one's). A
 * reconnect to this site's own index never asks, also when the site's address changed since the index was marked
 * (moved_own_index()). Each choice's form carries the id of the connect it showed; a choice for another connect
 * (a second tab) changes nothing. Once an own-server connection is stored, the names under its prefix that do not
 * carry this site's mark are marked as its own.
 */
final class Connect {

	const CAPABILITY = 'manage_options';

	/** What a network asks for on top of CAPABILITY before a server of the user's own choosing is sent a request. */
	const NETWORK_CAPABILITY = 'manage_network_options';

	/** The ports the own-server connect sends to unless the site allows more: HTTPS's and Typesense's own. */
	const OWN_PORTS = array( 443, 8108 );

	/** The notice codes with which gorilla_search_connecting may stop a connect; any other answer is ignored. */
	const STOP_CODES = array( 'save_failed', 'activation_expired', 'activation_no_sites', 'activation_refused' );

	/**
	 * A search server's key as posted: printable characters, at most 200, kept exactly as typed (the spaces, tabs and
	 * line ends around a pasted key are cut off afterwards). Anything else is no key and goes into no request header.
	 */
	const KEY_SHAPE = array( 'options' => array( 'regexp' => '/^[ \t\r\n]*+[\x20-\x7E]{0,200}+[ \t\r\n]*+$/D' ) );

	/**
	 * The view the form in this request was posted from, cleaned to a key: done() returns a refusal to it. Set by each
	 * handler after its capability and nonce checks.
	 *
	 * @var string
	 */
	private static $view = '';

	/**
	 * Whether this connect also installs the background helper (the setup screen's Connect and install), once the
	 * connection is stored.
	 *
	 * @var bool
	 */
	private static $install_helper = false;

	/** The earlier version's connection option. */
	const EARLIER_OPTION = 'gorilla_search_typesense_settings';

	/**
	 * The views a successful hosted connect returns to instead of Overview: Settings, whose license card (Pro on the
	 * free plan's key, FreeKey) posts view=settings and shows the success line there.
	 */
	const CONNECTED_VIEWS = array( 'settings' );

	/** The admin-post action and nonce action of "Replace and connect" (an old free key replaced). */
	const REPLACE_ACTION = 'gorilla_search_replace_free_key';

	/** The user transient (this prefix and the user's id) that keeps a key refused for another free key. */
	const REPLACE_PENDING = 'gorilla_search_replace_';

	/** The option that holds one user's replace while it runs (its user ID follows), until the time it holds. */
	const REPLACE_LOCK = 'gorilla_search_replace_lock_';

	/** How long a replace holds its lock at most, in seconds: a request that dies lets go by then. */
	const REPLACE_LOCK_FOR = 120;

	/** The end of free_key_replaced's detail when the index is rebuilt (the connection was stopped). */
	const REBUILT = '_rebuilt';

	/** The detail of replace_unknown when the new keys could do more than search and the store was stopped for it. */
	const STOPPED = 'stopped';

	/** How long that key is kept for the replacement: ten minutes. */
	const REPLACE_FOR = 600;

	/** The context the kept key is encrypted with. */
	const REPLACE_CONTEXT = 'replace_free_key';

	/** The transient (per user, a minute) of a refused connect's reason, support code and wait, for its notice. */
	const REFUSAL = 'gorilla_search_refusal_';

	/** The detail of replace_wait when the service asked to wait without saying how long (no answer: none). */
	const ASKED = 'asked';

	/**
	 * Whether this connect replaces the site's old free key (handle_replace_free_key()).
	 *
	 * @var bool
	 */
	private static $replace = false;

	/**
	 * The service's reason and support code of this request's refused connect (ControlPlane::refusal()), kept for
	 * its notice by done().
	 *
	 * @var array
	 */
	private static $refusal = array();

	/**
	 * Whether this request holds its user's replace lock (let go in done()).
	 *
	 * @var bool
	 */
	private static $replace_lock = false;

	/**
	 * The store this request's connect locked against the pending releases' retry (PendingRelease::connecting()), let
	 * go in done(); '' when none.
	 *
	 * @var string
	 */
	private static $busy_store = '';

	/**
	 * The prefix whose other site's index the administrator chose to replace (handle_prefix_choice()); '' otherwise.
	 *
	 * @var string
	 */
	private static $replace_prefix = '';

	/**
	 * The choice this connect was made with, for the connected notice: new_prefix, replaced or ''.
	 *
	 * @var string
	 */
	private static $chosen = '';


	/**
	 * Hosted: the licence key is the connection key (admin_post_gorilla_search_connect).
	 */
	public static function handle_hosted() {
		self::administrators_only();
		check_admin_referer( 'gorilla_search_connect' );
		// A plain connect never replaces a free key: only the replace handler asks it. A key kept for an earlier
		// replacement is forgotten: only this connect's own refusal keeps one again.
		self::$replace = false;
		self::forget_replace();
		self::$view = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '';
		$pasted     = isset( $_POST['gorilla_search_key'] ) ? self::cut( sanitize_text_field( wp_unslash( $_POST['gorilla_search_key'] ) ), 200 ) : '';
		$from_copy  = isset( $_POST['gorilla_search_move'] ) && '1' === sanitize_key( wp_unslash( $_POST['gorilla_search_move'] ) );
		// The connect may wait 25 s on the service, then test the keys on the node: it finishes even when the
		// browser gives up, and has time to.
		ignore_user_abort( true );
		Client::extend_time( 90 );
		// The stored connection as read before any network call: a same-store stop or kept handover applies only
		// while it is still the one stored.
		$stored = Connection::stored();
		$hosted = null !== $stored && 'hosted' === $stored['source'];
		// A copy of the site (staging pushed to production, a move): the hosted connection it carries, read only for
		// this Connect; nothing automatic ever sends its token.
		$copied = null === $stored ? Connection::copied() : null;
		// Left empty: Connect again on Status connects with the stored hosted licence (the same store, new keys); after
		// a disconnect the licence kept then connects again; on a copy, the copied connection's licence. Nothing pasted
		// either way.
		if ( '' === self::clean( $pasted ) ) {
			$pasted = $hosted ? (string) $stored['licence_key'] : self::empty_field_licence( $copied );
		}
		list( $licence, $refused ) = self::licence_shape( $pasted );
		if ( null === $licence ) {
			self::done( $refused );
		}
		// "Connect and install": the background helper is installed once the connection is stored (store()), only when
		// the button said so.
		self::$install_helper = isset( $_POST[ Helper::FIELD ] ) && '1' === sanitize_key( wp_unslash( $_POST[ Helper::FIELD ] ) );
		self::hosted( $licence, $stored, $copied, $from_copy );
	}

	/**
	 * Replaces this site's old free key with the one kept from the refused connect (admin-post
	 * gorilla_search_replace_free_key, the confirm step's form): administrators only, then the nonce. Only while the
	 * site is still connected to the store the refusal was for: the connect sends the store token, which proves the
	 * site to the service, and ControlPlane::REPLACE_FIELD; the store and its index stay. The kept key is
	 * used once, whatever the answer.
	 */
	public static function handle_replace_free_key() {
		self::administrators_only();
		check_admin_referer( self::REPLACE_ACTION );
		// Back where the refused connect was made (Overview's license card, Reconnect or Connection).
		self::$view = self::replace_view( self::kept_view() );
		if ( ! self::lock_replace() ) {
			// A second post (a double click, a second tab) while the first one waits on the service: it sends nothing.
			self::done( 'replace_in_progress' );
		}
		$pending = self::pending_replace();
		if ( ! self::claim_replace() && null !== $pending ) {
			// Another request of this user took the kept key between the read and the delete (the lock above is not
			// atomic): that request sends the replacement; this one sends nothing and leaves the lock to it.
			self::$replace_lock = false;
			self::done( 'replace_in_progress' );
		}
		$stored     = Connection::stored();
		self::$view = null !== $pending ? $pending['view'] : self::$view;
		if ( null === $pending || null === $stored || ! self::replace_matches( $stored, $pending['store'], $pending['identity'] ) ) {
			// Nothing kept (ten minutes passed, another user's or none), or the connection is no longer the one refused.
			self::done( 'replace_expired' );
		}
		ignore_user_abort( true );
		Client::extend_time( 90 );
		self::$replace = true;
		self::hosted( $pending['licence'], $stored, null, false );
	}

	/**
	 * Whether a stored connection can replace a free key: on the service, with a store token of the contract's shape,
	 * and (when given) for the store the refusal was for and still the connection it was refused for
	 * (Licence::identity(): another administrator's connect meanwhile makes another one).
	 *
	 * @param array|null  $stored   The stored connection.
	 * @param string|null $store    The store id kept with the refused key, or null for any.
	 * @param string|null $identity Licence::identity() kept with the refused key, or null for any.
	 * @return bool
	 */
	private static function replace_matches( $stored, $store = null, $identity = null ) {
		return is_array( $stored ) && 'hosted' === $stored['source'] && Connection::is_token( $stored['store_token'] )
			&& ( null === $store || hash_equals( (string) $stored['store_id'], (string) $store ) )
			&& ( null === $identity || hash_equals( Licence::identity( $stored ), (string) $identity ) );
	}

	/**
	 * Keeps a key refused for another free key, for this user, encrypted, for REPLACE_FOR seconds, with the store it was
	 * refused for, the stored connection's identity (Licence::identity()) and the view to come back to (replace_view():
	 * Overview's license card, Reconnect or Connection). Nothing kept
	 * when no key can be made (before pluggable functions load).
	 *
	 * @param string $licence The key.
	 * @param array  $stored  The stored connection it was refused for.
	 */
	private static function keep_replace( $licence, array $stored ) {
		$store    = (string) $stored['store_id'];
		$identity = Licence::identity( $stored );
		$sealed   = Crypto::encrypt( $licence, self::replace_context( $store, $identity ) );
		if ( null === $sealed ) {
			return;
		}
		set_transient(
			self::REPLACE_PENDING . get_current_user_id(),
			array(
				'key'      => $sealed,
				'store'    => $store,
				'identity' => $identity,
				'view'     => self::replace_view( self::$view ),
			),
			self::REPLACE_FOR
		);
	}

	/**
	 * The key kept for this user's replacement, while it is: the key, the store, the stored connection's identity and
	 * the view; null for none.
	 *
	 * @return array{licence:string,store:string,identity:string,view:string}|null
	 */
	private static function pending_replace() {
		$kept = get_transient( self::REPLACE_PENDING . get_current_user_id() );
		if ( ! is_array( $kept ) || ! isset( $kept['key'], $kept['store'], $kept['identity'], $kept['view'] ) || ! is_string( $kept['store'] ) || ! is_string( $kept['identity'] ) ) {
			return null;
		}
		$licence = Crypto::decrypt( $kept['key'], self::replace_context( $kept['store'], $kept['identity'] ) );
		if ( null === $licence || 1 !== preg_match( '/^[0-9a-f]{32}\z/i', $licence ) ) {
			return null;
		}
		return array(
			'licence'  => $licence,
			'store'    => $kept['store'],
			'identity' => $kept['identity'],
			'view'     => self::replace_view( $kept['view'] ),
		);
	}

	/**
	 * The view a replacement comes back to: Overview (its license card), Pro's license screen, Reconnect, or else
	 * Connection.
	 *
	 * @param mixed $view The view the refused connect came from.
	 * @return string
	 */
	private static function replace_view( $view ) {
		return in_array( $view, array( 'overview', 'licence', 'reconnect' ), true ) ? (string) $view : 'connection';
	}

	/**
	 * The view kept with this user's key to replace, unread otherwise (nothing decrypted); '' for none.
	 *
	 * @return string
	 */
	private static function kept_view() {
		$kept = get_transient( self::REPLACE_PENDING . get_current_user_id() );
		return is_array( $kept ) && isset( $kept['view'] ) && is_string( $kept['view'] ) ? $kept['view'] : '';
	}

	/**
	 * The context a kept key is sealed with: the replacement, the user, the store it was refused for and the stored
	 * connection's identity, so it opens for nothing else (another user's transient, another store, a connection made
	 * again meanwhile).
	 *
	 * @param string $store    The store id.
	 * @param string $identity Licence::identity() of the stored connection.
	 * @return string
	 */
	private static function replace_context( $store, $identity ) {
		return self::REPLACE_CONTEXT . '|' . get_current_user_id() . '|' . $store . '|' . $identity;
	}

	/**
	 * Takes the key kept for this user's replacement: true only for the request whose delete removed it. Without a
	 * persistent object cache the transient is an options row and delete_option() reports whether its DELETE removed
	 * the row; a persistent cache's delete answers the same from the cache's own delete. So two posts that both read
	 * the key never both send it.
	 *
	 * @return bool
	 */
	private static function claim_replace() {
		return delete_transient( self::REPLACE_PENDING . get_current_user_id() );
	}

	/**
	 * Forgets the key kept for this user's replacement.
	 */
	private static function forget_replace() {
		delete_transient( self::REPLACE_PENDING . get_current_user_id() );
	}

	/**
	 * Forgets the key a user kept for a replacement, and the connect waiting for the choice of a prefix, when the user
	 * logs out (wp_logout).
	 *
	 * @param int $user_id The user's ID (WordPress 5.5 and later pass it), or 0 for the current user.
	 */
	public static function forget_on_logout( $user_id = 0 ) {
		$user_id = (int) $user_id > 0 ? (int) $user_id : get_current_user_id();
		delete_transient( self::REPLACE_PENDING . $user_id );
		PrefixInUse::forget( $user_id );
	}

	/**
	 * Takes this user's replace lock for REPLACE_LOCK_FOR seconds; false while another request of the user holds it,
	 * so a second post while the first waits on the service says so and sends nothing. A lock past its time (a request
	 * that died) is taken over. add_option() is not atomic (two posts in the same instant can both pass it): the kept
	 * key's single use rests on claim_replace(), which only one request wins.
	 *
	 * @return bool
	 */
	private static function lock_replace() {
		$name = self::REPLACE_LOCK . get_current_user_id();
		for ( $try = 0; $try < 2; $try++ ) {
			if ( add_option( $name, time() + self::REPLACE_LOCK_FOR, '', false ) ) {
				self::$replace_lock = true;
				return true;
			}
			if ( (int) get_option( $name, 0 ) > time() ) {
				return false;
			}
			delete_option( $name );
		}
		return false;
	}

	/**
	 * What the notice of another free key offers this user: the kept key, masked (Page::masked_key_of()), while the
	 * replacement can be asked (an administrator, a key kept, the site still connected to the store it was refused for); '' when
	 * the site cannot replace it (the words then send it to support).
	 *
	 * @return string
	 */
	public static function replace_offer() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return '';
		}
		$pending = self::pending_replace();
		return null !== $pending && self::replace_matches( Connection::stored(), $pending['store'], $pending['identity'] ) ? Page::masked_key_of( $pending['licence'] ) : '';
	}

	/**
	 * The hosted connect once the key is known: sends it with the store token held (or a copy's for the move), tests
	 * the keys the service returns, and stores the connection (store()).
	 *
	 * @param string     $licence   The licence key, of its shape.
	 * @param array|null $stored    The stored connection as read before any network call.
	 * @param array|null $copied    The copied connection on a copy of the site, or null.
	 * @param bool       $from_copy Whether the move button was pressed.
	 */
	private static function hosted( $licence, $stored, $copied, $from_copy ) {
		$hosted = null !== $stored && 'hosted' === $stored['source'];
		$read   = null === $stored ? '' : Licence::identity( $stored );
		// The store token held is sent, so the service keeps that store; on a copy, the copied
		// one's for its own licence only, so the service moves the store here when the old address no longer uses it
		// (a store in use never moves; the copy then gets a store of its own or site_not_allowed).
		// Only the move button sends it: the plain Connect on a copy makes a store of its own, so a staging copy never
		// takes production's store by a Connect pressed in passing.
		if ( $from_copy && null === $copied ) {
			// The move was asked, but this site no longer carries a copied connection to move (it was replaced or can no
			// longer be read since the page was shown): nothing is moved and nothing made.
			self::done( 'move_unavailable' );
		}
		if ( $from_copy && ! LicenceKeys::same_licence( (string) $copied['licence_key'], $licence ) ) {
			// The move is the copied connection's, with its own licence: another key pasted moves nothing, and says so
			// rather than connecting as a new site.
			self::done( 'move_other_licence' );
		}
		$held = $hosted ? $stored : ( $from_copy ? $copied : null );
		if ( null === $held && ! $from_copy ) {
			// Disconnected while the service could not confirm it: its store is still this site's there, so the connect
			// sends its token: with the same key the service keeps that store; with another key it makes a new one.
			$held = PendingRelease::get();
		}
		if ( self::$replace && is_array( $stored ) ) {
			// Written ahead: a request that dies while the service replaces (a server's time limit, a restart) still
			// leaves the key for the status check. Every definite "not done" below forgets it; a success stores the
			// connection, which forgets it too.
			Licence::keep_adopt( $licence, $stored, false );
		}
		if ( null !== $held ) {
			// The service may take 25 s to answer: meanwhile no retry of the kept releases (WP-Cron, another request)
			// gives this store back, which could delete the keys the service is handing over. done() lets it go.
			self::$busy_store = (string) $held['store_id'];
			PendingRelease::connecting( self::$busy_store );
		}
		$answer = ControlPlane::connect( $licence, null !== $held ? (string) $held['store_token'] : '', null !== $held ? (string) $held['store_id'] : '', ControlPlane::BY_OWNER, self::$replace );
		// A refused answer that still carries a connection failed only its node's host check: handled below as no
		// answer. Any other refusal (a shape failure included) ends here.
		if ( ! $answer['ok'] && empty( $answer['connection'] ) ) {
			// The service's reason and support code, for the notice (done()).
			self::$refusal = ControlPlane::refusal( $answer );
			if ( 'blocked' === $answer['error'] ) {
				// The licence is blocked and its keys revoked: its connection goes here, and only its own:
				// a hosted one stored with this licence (still the one read), a copy's of this licence, or none at all.
				// Anything else (another licence's connection, an own server, one that no longer decrypts) is left as it
				// is; the refusal's notice says it once. A replacement's block names the store held (ControlPlane::post()
				// answers blocked only then): that store's connection goes, though the key sent was the new one.
				$acted = false;
				if ( $hosted && ( self::$replace || LicenceKeys::same_licence( (string) $stored['licence_key'], $licence ) ) ) {
					$acted = Licence::block( $read, '', Licence::FLAG_NONE, true );
				} elseif ( null === $stored && $from_copy ) {
					$acted = Licence::block( Licence::NO_CONNECTION, $licence, Licence::FLAG_NONE, true );
				}
				if ( ! $acted ) {
					// Whatever else stays, a blocked key is never offered again for an empty field.
					Licence::forget_blocked_key( $licence );
					if ( self::$replace ) {
						// A blocked replacement was not done: the key written ahead goes.
						Licence::forget_adopt();
					}
					// Nothing of this site's search changed (another licence's connection, or one made meanwhile): the key
					// alone is blocked.
					self::done( 'blocked_key' );
				}
			}
			if ( self::$replace && 'blocked' !== $answer['error'] && is_array( $stored ) ) {
				// After the block above: a replacement answered blocked ends as blocked, never as a refusal.
				self::replace_failed( $answer, $licence, $stored );
			}
			if ( 'blocked_key' === $answer['error'] ) {
				// A block not for the store held (a first connect, another licence, a copy's plain Connect): the key alone
				// is blocked, and is never offered again for an empty field.
				Licence::forget_blocked_key( $licence );
			}
			if ( ControlPlane::FREE_KEY_TAKEN === $answer['error'] ) {
				if ( $hosted && self::replace_matches( $stored ) ) {
					// Still connected: the notice can offer to replace the old free key with this one.
					self::keep_replace( $licence, $stored );
				}
			}
			if ( 'not_open' === $answer['error'] ) {
				// The date the plan opens, when the service named a valid one: the notice's detail.
				self::done( 'not_open', isset( $answer['opens'] ) ? (string) $answer['opens'] : '' );
			}
			// The service's wait answers say how long it asked to wait, when it said: the notice's detail.
			$wait = ControlPlane::wait_detail( $answer );
			self::done( $answer['error'], '' !== $wait ? $wait : $answer['site'] );
		}
		$connection = $answer['connection'];
		$same_store = null !== $stored && 'hosted' === $stored['source'] && $stored['store_id'] === $connection['store_id'];
		if ( ! self::$replace && $hosted && ! $same_store && ControlPlane::paid( $stored ) && ! in_array( Connection::stop_reason( $stored ), Connection::SERVICE_STOPS, true ) && Cap::free( $connection ) && ! LicenceKeys::same_licence( (string) $stored['licence_key'], $licence ) ) {
			// A free key pasted on a site connected on a paid plan never replaces the plan by itself: the free store the
			// service just made is given back (with the free key's own site), and the paid connection, its store and
			// its key stay as they are. Nothing releases the paid key. A give-back the service did not confirm is kept
			// and sent again (PendingRelease). The notice says how to use the free key here. Not while the service has
			// stopped the stored connection (its licence ended, no search plan, the store or site gone): that plan is
			// not in force, so the free key connects. A stored connection that names no plan (an older answer) is not
			// called paid: the plan is not known here, so the connect goes on and the service decides.
			if ( ! PendingRelease::settles( ControlPlane::disconnect( $connection ) ) ) {
				PendingRelease::keep( $connection, true );
			}
			self::done( 'paid_plan_active' );
		}
		if ( self::$replace && ! $same_store ) {
			// A replacement keeps the store it was asked for: an answer with another store is given back at once, and
			// the stored connection, its index and its store stay as they are. A give-back the service did not confirm is
			// kept and sent again (PendingRelease).
			if ( ! PendingRelease::settles( ControlPlane::disconnect( $connection ) ) ) {
				PendingRelease::keep( $connection, true );
			}
			Licence::forget_adopt();
			self::done( 'replace_refused' );
		}
		// The copied connection's store, moved here: the same store and index, so it is kept like a stored one.
		$moved = $from_copy && $copied['store_id'] === $connection['store_id'];
		// Both keys must work on the node, and the search key must be search-only (it goes to every shopper).
		// The node's verdict from the answer's own check is reused: one lookup of the node per connect.
		// An answer of sound shape whose node fails its host check now (a DNS blip, a filtered address) is no answer:
		// never asked, and handled like a silent node.
		$problem = isset( $answer['guard'] ) ? Licence::probe( $connection, $answer['guard'] ) : 'no_answer';
		if ( '' !== $problem ) {
			if ( $moved ) {
				// The copied store, moved here, its new keys not shown to work: nothing stored and nothing released (the
				// store is this site's now); Connect again tries once more.
				$failed = 'bad_answer' === $problem ? 'service_key' : 'service_unreachable';
				ControlPlane::note_once( $answer, $failed );
				self::done( $failed );
			} elseif ( ! $same_store ) {
				// A new store's keys that were not shown to work are not kept: they are released, whatever the
				// failure; a release the service did not confirm is kept and sent again (PendingRelease), marked as a
				// store never used here, so a store saved next under the same license does not make it moot.
				if ( ! PendingRelease::settles( ControlPlane::disconnect( $connection ) ) ) {
					PendingRelease::keep( $connection, true );
				}
			} elseif ( 'bad_answer' !== $problem ) {
				// The same store, its node silent or refusing the new keys: they are kept as a candidate and tried
				// again hourly, as the daily check does with a handover; nothing released.
				Licence::keep_handover( $connection, $read );
			} else {
				// The same store, its new search key able to do more: nothing stored or released, but the service
				// has retired the stored keys: the store needs a reconnect, and says so. A candidate kept earlier goes
				// first, so its retry can never store it over the stop.
				Licence::forget_candidate();
				Licence::stop( Connection::RECONNECT, $read );
			}
			// A search key that can do more than search this store is the service's fault, not this version's.
			$failed = 'bad_answer' === $problem ? 'service_key' : 'service_unreachable';
			ControlPlane::note_once( $answer, $failed );
			if ( self::$replace ) {
				// The service did the replacement (the same store, new keys) but its keys were not stored: the old key no
				// longer holds the store, so the status check tries the new one. Never "nothing was changed".
				self::replace_unsure( $licence, $stored, 'bad_answer' === $problem ? self::STOPPED : '' );
			}
			// The same store stopped (its keys retired at the service): the notice says search is stopped, never that
			// the site keeps the search it had.
			self::done( $failed, 'bad_answer' === $problem && $same_store ? self::STOPPED : '' );
		}
		self::store( $connection, $moved ? $copied : null, $from_copy && ! $moved );
	}

	/**
	 * Ends a replacement the service did not do: a busy service (a wait asked, or an error page) keeps the key for
	 * another try from the confirm step; an answer lost on the way (a timeout) may have been done (replace_unsure());
	 * any refusal (the old free key's own, an older service's that does not know the field, any other) changes
	 * nothing.
	 *
	 * @param array  $answer  ControlPlane::connect()'s answer.
	 * @param string $licence The key the replacement sent.
	 * @param array  $stored  The stored connection it was for.
	 */
	private static function replace_failed( array $answer, $licence, array $stored ) {
		$lost = 'busy' === $answer['error'] && ! empty( $answer['lost'] );
		if ( $lost ) {
			self::replace_unsure( $licence, $stored );
		}
		// Not done (a wait asked, a page, a refusal): the key written ahead goes; the confirm step may send it again.
		Licence::forget_adopt();
		if ( in_array( $answer['error'], array( 'busy', 'unavailable', 'too_many_requests' ), true ) ) {
			self::keep_replace( $licence, $stored );
			self::$view = 'replace';
			// The service's own wait answer says so with its wait (never "busy"); no answer at all stays busy.
			$wait = ControlPlane::wait_detail( $answer );
			self::done( 'replace_wait', 'busy' === $answer['error'] ? '' : ( '' !== $wait ? $wait : self::ASKED ) );
		}
		self::done( 'replace_refused' );
	}

	/**
	 * Ends a replacement whose result is not known here: its answer was lost, or the service did it and its new keys
	 * failed their test or were not saved. The key is kept for the status check (Licence::keep_adopt(): sealed for the
	 * store and the stored connection), which sends it first and adopts it when the service answers for the store
	 * under it; the check runs now in the background. The notice says the result is unknown, or with STOPPED that
	 * search is stopped until the site connects again.
	 *
	 * @param string     $licence The key the replacement sent.
	 * @param array|null $stored  The stored connection it was for (none: nothing is kept).
	 * @param string     $detail  '' or STOPPED.
	 */
	private static function replace_unsure( $licence, $stored, $detail = '' ) {
		if ( is_array( $stored ) ) {
			Licence::keep_adopt( $licence, $stored );
		}
		// The status call only: no fresh-start stamp, the store is not new.
		Licence::new_store( false );
		self::done( 'replace_unknown', $detail );
	}

	/**
	 * The empty key field as the welcome screen shows it (one rule with the handler): the licence it connects with,
	 * whether that is a copy's, and the help's words ('' when the field must be filled).
	 *
	 * @return array{licence:string,copy:bool,words:string}
	 */
	public static function empty_field() {
		$source  = self::empty_field_source();
		$licence = $source['licence'];
		// A copy's words only when the licence is the copy's (one rule with the handler).
		$copy  = $source['copy'];
		$words = '';
		if ( '' !== $licence ) {
			// The edition's word for the key (Texts).
			$words = sprintf( Texts::get( $copy ? 'empty_copy' : 'empty_kept' ), Page::masked_key_of( $licence ) );
		}
		return array(
			'licence' => $licence,
			'copy'    => $copy,
			'words'   => $words,
		);
	}

	/**
	 * The licence an empty key field connects with while no usable connection is stored: on a copy of the site, the
	 * copied hosted connection's; else the one kept after a disconnect; else ''. The welcome
	 * screen asks the same, so the field is optional exactly when the handler has a licence to use.
	 *
	 * @param array|null|false $copied Connection::copied() when already read; false to read it here.
	 * @return string
	 */
	public static function empty_field_licence( $copied = false ) {
		return self::empty_field_source( $copied )['licence'];
	}

	/**
	 * The one rule for an empty field: the licence and whether it is the copy's, so the help's words and the handler
	 * never part.
	 *
	 * @param array|null|false $copied Connection::copied() when already read; false to read it here.
	 * @return array{licence:string,copy:bool}
	 */
	private static function empty_field_source( $copied = false ) {
		$copied = false === $copied ? Connection::copied() : $copied;
		if ( is_array( $copied ) && '' !== (string) $copied['licence_key'] ) {
			return array(
				'licence' => (string) $copied['licence_key'],
				'copy'    => true,
			);
		}
		return array(
			'licence' => LicenceKeys::reconnect_licence(),
			'copy'    => false,
		);
	}

	/**
	 * The pasted key as a licence key, or the notice code that refuses it before anything is sent. Every
	 * whitespace and invisible format character (zero-width space, byte order mark, soft hyphen: \p{Cf}) is removed.
	 * A licence key is exactly 32 hex characters in either case (the store's licence keys), sent as pasted; anything
	 * else is not_a_licence_key (one notice: the key's shape, and that a search server's key goes under "I run my
	 * own server").
	 *
	 * @param string $pasted What was pasted.
	 * @return array{0:string|null,1:string} The licence key and '', or null and key_missing or not_a_licence_key.
	 */
	private static function licence_shape( $pasted ) {
		$cleaned = self::clean( $pasted );
		if ( null === $cleaned ) {
			// Not valid UTF-8: no licence key.
			return array( null, 'not_a_licence_key' );
		}
		if ( '' === $cleaned ) {
			return array( null, 'key_missing' );
		}
		return 1 === preg_match( '/^[0-9a-f]{32}\z/i', $cleaned ) ? array( $cleaned, '' ) : array( null, 'not_a_licence_key' );
	}

	/**
	 * A pasted value without white space and invisible format characters (\p{Cf}); null when it is not valid UTF-8.
	 *
	 * @param string $pasted What was pasted.
	 * @return string|null
	 */
	private static function clean( $pasted ) {
		return preg_replace( '/[\s\p{Cf}]+/u', '', (string) $pasted );
	}

	/**
	 * Own server or Typesense Cloud (admin_post_gorilla_search_connect_own).
	 */
	public static function handle_own() {
		self::administrators_only();
		if ( ! self::can_connect_own() ) {
			// The form names any address: on a network that is the network administrator's to do.
			self::refuse();
		}
		check_admin_referer( 'gorilla_search_connect_own' );
		// A key kept for a replacement belongs to the hosted connection this form replaces or changes, and a connect
		// that waited for the choice of a prefix is replaced by this one.
		self::forget_replace();
		PrefixInUse::forget();
		// The form never replaces another site's index: only the choice on its own page does.
		self::$replace_prefix = '';
		self::$chosen         = '';

		self::$view = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '';
		$url        = isset( $_POST['server_url'] ) ? self::cut( sanitize_text_field( wp_unslash( $_POST['server_url'] ) ), 255 ) : '';
		$typed      = isset( $_POST['prefix'] ) ? self::cut( sanitize_text_field( wp_unslash( $_POST['prefix'] ) ), 40 ) : '';
		// The license field is only in a form whose slot an edition's module fills (gorilla_search_own_fields, Pro's): the
		// free edition's form has none, so a license posted to it is ignored, never stored. The slot alone is not enough
		// (any plugin can fill an action): the module that gives the field says so with its feature.
		$licence = isset( $_POST['licence_key'] ) && Plugin::has_feature( 'own_licence' ) && has_action( 'gorilla_search_own_fields' ) ? self::cut( sanitize_text_field( wp_unslash( $_POST['licence_key'] ) ), 200 ) : '';
		// The two keys are validated, never cleaned: a key changed on the way in is another key.
		$admin_key = isset( $_POST['admin_key'] ) ? filter_var( wp_unslash( $_POST['admin_key'] ), FILTER_VALIDATE_REGEXP, self::KEY_SHAPE ) : '';
		$pasted    = isset( $_POST['search_key'] ) ? filter_var( wp_unslash( $_POST['search_key'] ), FILTER_VALIDATE_REGEXP, self::KEY_SHAPE ) : '';
		self::own_connect( $url, $typed, $admin_key, $pasted, $licence );
	}

	/**
	 * The own-server connect once its fields are read (the form, or the connect that waited for the choice of a
	 * prefix): checks the address and the keys on the server, asks first when the prefix holds another site's
	 * index, then stores the connection (store()).
	 *
	 * @param string       $url       The server's address, cleaned.
	 * @param string       $typed     The prefix typed, cleaned, or ''.
	 * @param string|false $admin_key The admin key as posted, or false when it is not a key's shape.
	 * @param string|false $pasted    The search-only key as posted, or false when it is not a key's shape.
	 * @param string       $licence   The license key typed, or ''.
	 */
	private static function own_connect( $url, $typed, $admin_key, $pasted, $licence ) {
		// The server's checks, then what a module does with the license: it finishes even when the browser gives
		// up, and has time to.
		ignore_user_abort( true );
		Client::extend_time( 120 );
		// Kept for the form if this fails (never a key): the site owner does not type them again.
		set_transient(
			'gorilla_search_form_' . get_current_user_id(),
			array(
				'server_url' => $url,
				'prefix'     => $typed,
				'view'       => 'cloud' === self::$view ? 'cloud' : 'own',
			),
			600
		);
		if ( ! is_string( $admin_key ) ) {
			// Not a key's shape: answered as a key the server refuses, and sent nowhere.
			self::done( 'key_refused' );
		}
		if ( ! is_string( $pasted ) ) {
			self::done( 'search_key_refused' );
		}
		$admin_key = trim( $admin_key );
		$pasted    = trim( $pasted );
		// The earlier version printed its key into the shop's pages, so it is treated as public and never reused.
		if ( '' === $url || '' === $admin_key ) {
			self::done( 'fields_missing' );
		}
		$guard = HostGuard::check( $url );
		if ( $guard['ok'] && false !== strpos( $guard['host'], ':' ) ) {
			// WordPress sends no request to an IPv6 address written as numbers.
			self::done( 'ipv6_literal' );
		}
		if ( ! $guard['ok'] || ! self::port_allowed( $guard ) ) {
			// One notice for every address the connect refuses or cannot reach (not https, a private address, a name
			// that is not found, a port not allowed, and below a server that does not answer): it tells nothing about
			// what is behind a port. Only an IPv6 address written as numbers has its own, read off the text typed.
			self::done( 'unreachable' );
		}
		// Left empty, the prefix of the own server stored now stays: its collections carry it, and one made again from
		// the site's address could differ from the one an earlier version made. Only a first connect makes one.
		$stored = Connection::stored();
		$prefix = '' === $typed && null !== $stored && 'own' === $stored['source'] && '' !== (string) $stored['prefix'] ? (string) $stored['prefix'] : self::prefix( $typed );
		// Cleaned as the hosted form cleans it (white space and invisible format characters); empty, store() takes the
		// licence kept after a disconnect.
		$licence = (string) self::clean( $licence );
		if ( '' !== $licence && null === self::licence_shape( $licence )[0] ) {
			// Only a licence key's shape goes to gorillaplugins.com: a server key pasted in this field is sent nowhere,
			// as in the hosted form.
			self::done( 'not_a_licence_key_own' );
		}
		$connection = array(
			'source'      => 'own',
			'host'        => $guard['host'],
			'port'        => $guard['port'],
			'protocol'    => $guard['scheme'],
			'search_host' => $guard['host'],
			'prefix'      => $prefix,
			'admin_key'   => $admin_key,
			'licence_key' => $licence,
		);

		// The key must be able to create and delete collections named with the prefix.
		$client = new Client( $connection );
		$check  = $prefix . 'products_' . wp_rand( 100000000, 999999999 );
		$made   = $client->create_collection(
			array(
				'name'   => $check,
				'fields' => array(
					array(
						'name' => 'title',
						'type' => 'string',
					),
				),
			)
		);
		if ( ! $made['ok'] && 'unauthorized' === $made['error'] && $client->list_collections()['ok'] ) {
			// Typesense says 401 both for a wrong key and for a right key outside its prefix; a key that may list
			// collections is a right key.
			self::done( 'prefix_refused' );
		}
		if ( ! $made['ok'] ) {
			$map = array(
				'unauthorized' => 'key_refused',
				'forbidden'    => 'prefix_refused',
			);
			self::done( isset( $map[ $made['error'] ] ) ? $map[ $made['error'] ] : 'unreachable' );
		}
		// Every rebuild switches an alias: the key must be able to make and delete one. A short-lived alias on
		// the check collection, named like the plugin's own dated names (<prefix>products_<digits>, other digits than
		// the collection), never one a search reads; deleted at once, the delete sent once more when its answer was
		// lost (a 404 then means the first went through).
		do {
			$alias = $prefix . 'products_' . wp_rand( 100000000, 999999999 );
		} while ( $alias === $check );
		$error = self::try_alias( $client, $alias, $check );
		// Searches, the fields read and the daily check read through the names <prefix>products and <prefix>content,
		// and Typesense 30.2 checks a key's collection list on those reads (not on alias changes): a key scoped to
		// <prefix>products_.* makes and switches collections but cannot read its own index (measured 2026-11-23). A read of each name: found or not found means the key reaches it.
		$reads = array();
		if ( '' === $error ) {
			foreach ( array( $prefix . 'products', $prefix . 'content' ) as $name ) {
				$read           = $client->get_collection( $name );
				$reads[ $name ] = $read;
				if ( ! $read['ok'] && 'not_found' !== $read['error'] ) {
					$error = Client::refused( $read['error'] ) ? 'names' : (string) $read['error'];
					break;
				}
			}
		}
		$client->delete_collection( $check );
		if ( 'names' === $error ) {
			self::done( 'names_refused' );
		}
		if ( '' !== $error ) {
			self::done( Client::refused( $error ) ? 'alias_refused' : 'unreachable' );
		}
		// Another site's index under this prefix (its mark in the metadata): asked first, before anything is changed,
		// unless the administrator chose to replace it for this very prefix, or it is this site's own index marked
		// under the address the site had before (moved_own_index()).
		// With no name there yet, another site's first build may be running (its dated collections, no alias yet):
		// one list of the collections, read for their marks too. A replace reads them as well, so the other site's
		// dated collections are marked as this site's and its own clean-up can delete them.
		$replacing = '' !== self::$replace_prefix && self::$replace_prefix === $prefix;
		$looked    = $reads;
		if ( $replacing || ! self::any_found( $reads ) ) {
			$looked = array_merge( $reads, self::dated_reads( $client, $prefix ) );
		}
		if ( 'other' === SiteMark::verdict( $looked ) && ! $replacing && ! self::moved_own_index( $stored, $connection, $looked ) ) {
			self::ask_prefix( $client, $connection, $url, $pasted );
		}
		$claim = SiteMark::unmarked( $replacing ? $looked : $reads );

		$search = self::search_key( $connection, $pasted, $guard );
		if ( '' === $search['value'] ) {
			self::done( '' !== $pasted ? $search['error'] : 'search_key_needed' );
		}
		$connection['search_key']    = $search['value'];
		$connection['search_key_id'] = $search['id'];
		self::store( $connection, null, false, $claim );
	}

	/**
	 * Whether any of the reads found a collection.
	 *
	 * @param array<string,mixed> $reads Client::get_collection() answers by name.
	 * @return bool
	 */
	private static function any_found( array $reads ) {
		foreach ( $reads as $read ) {
			if ( is_array( $read ) && ! empty( $read['ok'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The plugin's dated collections under the prefix (<prefix>products_<digits>, <prefix>content_<digits>), as
	 * found reads by name, from one list of the node's collections; none when the list is refused or fails.
	 *
	 * @param Client $client The admin key's client.
	 * @param string $prefix The prefix.
	 * @return array<string,array{ok:bool,body:array,error:string}>
	 */
	private static function dated_reads( Client $client, $prefix ) {
		$answer = $client->list_collections();
		$out    = array();
		if ( ! $answer['ok'] || ! is_array( $answer['body'] ) ) {
			return $out;
		}
		$shape = '/^' . preg_quote( (string) $prefix, '/' ) . '(?:' . implode( '|', SiteMark::NAMES ) . ')_[0-9]+$/D';
		foreach ( $answer['body'] as $collection ) {
			$dated = is_array( $collection ) && isset( $collection['name'] ) && is_string( $collection['name'] ) ? $collection['name'] : '';
			if ( '' !== $dated && 1 === preg_match( $shape, $dated ) ) {
				$out[ $dated ] = array(
					'ok'    => true,
					'body'  => $collection,
					'error' => '',
				);
			}
		}
		return $out;
	}

	/**
	 * Whether the index under the prefix that carries another address's mark is this site's own, marked before its
	 * address changed (a development or www address moved to the live domain by a search and replace): the stored
	 * connection is an own server's at the same protocol, host, port and prefix, and every name with another mark
	 * points to a collection this site built (its index state's collection, or the one before it). Then the names are
	 * marked again as this site's once the connection is stored (SiteMark::unmarked(), claim()). A name another site
	 * has since pointed elsewhere is not this site's, and is asked about.
	 *
	 * @param array|null          $stored     The connection stored before this connect, or null.
	 * @param array               $connection The connection being made.
	 * @param array<string,mixed> $reads      Client::get_collection() answers by name.
	 * @return bool
	 */
	private static function moved_own_index( $stored, array $connection, array $reads ) {
		if ( ! is_array( $stored ) || 'own' !== $stored['source'] ) {
			return false;
		}
		foreach ( array( 'protocol', 'host', 'port', 'prefix' ) as $field ) {
			if ( ! isset( $stored[ $field ], $connection[ $field ] ) || (string) $stored[ $field ] !== (string) $connection[ $field ] ) {
				return false;
			}
		}
		$state = Indexer::state( true );
		$mark  = SiteMark::mark();
		foreach ( $reads as $name => $read ) {
			$found = is_array( $read ) && ! empty( $read['ok'] ) ? SiteMark::of( isset( $read['body'] ) ? $read['body'] : null ) : '';
			if ( '' === $found || hash_equals( $mark, $found ) ) {
				continue;
			}
			$source = substr( (string) $name, strlen( (string) $connection['prefix'] ) );
			$built  = isset( $state[ $source ] ) ? $state[ $source ] : array();
			$points = isset( $read['body']['name'] ) && is_string( $read['body']['name'] ) ? $read['body']['name'] : '';
			$ours   = array_filter( array( isset( $built['collection'] ) ? (string) $built['collection'] : '', isset( $built['previous'] ) ? (string) $built['previous'] : '' ) );
			if ( '' === $points || ! in_array( $points, $ours, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Keeps the connect for the choice of a prefix (PrefixInUse) and opens the page that asks it. Nothing is
	 * changed: no search key was made and nothing is saved; the check collection is gone already.
	 *
	 * @param Client $client     The admin key's client.
	 * @param array  $connection The connection being made (its prefix, keys and license).
	 * @param string $url        The server's address as typed.
	 * @param string $pasted     The search-only key pasted, or ''.
	 */
	private static function ask_prefix( Client $client, array $connection, $url, $pasted ) {
		$kept = PrefixInUse::keep(
			array(
				'server_url'  => $url,
				'prefix'      => (string) $connection['prefix'],
				'admin_key'   => (string) $connection['admin_key'],
				'search_key'  => (string) $pasted,
				'licence_key' => (string) $connection['licence_key'],
				'view'        => 'cloud' === self::$view ? 'cloud' : 'own',
			),
			PrefixInUse::suggest( $client, (string) $connection['prefix'] )
		);
		if ( ! $kept ) {
			// Nothing could be kept for the choice: the form again, with nothing changed.
			self::done( 'save_failed' );
		}
		wp_safe_redirect( Page::url( PrefixInUse::VIEW ) );
		exit;
	}

	/**
	 * The choice on the page "This prefix is already in use" (admin_post_gorilla_search_prefix_choice): administrators
	 * only (on a network, who may connect an own server), then the nonce. The form carries the id of the connect the
	 * page showed: a choice for another connect (one a second tab made since) changes nothing, before and after the
	 * take. The connect that waited is taken once (PrefixInUse::take()); "prefix" connects with the prefix in the field (the suggestion, or one typed, cleaned as
	 * the form cleans it; another site's again asks again), "replace" connects with the same prefix and replaces that
	 * index. Anything else, or nothing waiting, changes nothing.
	 */
	public static function handle_prefix_choice() {
		self::administrators_only();
		if ( ! self::can_connect_own() ) {
			self::refuse();
		}
		check_admin_referer( 'gorilla_search_prefix_choice' );
		self::$view           = 'own';
		self::$replace_prefix = '';
		self::$chosen         = '';
		$choice               = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		$typed                = isset( $_POST['prefix'] ) ? self::cut( sanitize_text_field( wp_unslash( $_POST['prefix'] ) ), 40 ) : '';
		$shown                = isset( $_POST['connect_id'] ) ? sanitize_key( wp_unslash( $_POST['connect_id'] ) ) : '';
		$waiting              = PrefixInUse::waiting();
		if ( 'prefix' === $choice && '' === $typed && null !== $waiting && '' === $waiting['suggestion'] && PrefixInUse::matches( $waiting['id'], $shown ) ) {
			// No prefix typed and none suggested: the page again, the connect still waiting.
			wp_safe_redirect( Page::url( PrefixInUse::VIEW ) );
			exit;
		}
		$kept = in_array( $choice, array( 'prefix', 'replace' ), true ) && null !== $waiting && PrefixInUse::matches( $waiting['id'], $shown ) ? PrefixInUse::take() : null;
		if ( null === $kept || ! PrefixInUse::matches( $kept['id'], $shown ) ) {
			self::done( 'prefix_choice_expired' );
		}
		self::$view = $kept['view'];
		if ( 'replace' === $choice ) {
			self::$replace_prefix = $kept['prefix'];
			self::$chosen         = 'replaced';
			$prefix               = $kept['prefix'];
		} else {
			self::$chosen = 'new_prefix';
			$prefix       = '' !== $typed ? self::prefix( $typed ) : $kept['suggestion'];
		}
		self::own_connect( $kept['server_url'], $prefix, $kept['admin_key'], $kept['search_key'], $kept['licence_key'] );
	}


	/**
	 * Whether the key may make and delete an alias: the check alias is made on the check collection and
	 * deleted; a lost answer on the delete (no answer, or a proxy's 5xx) is sent once more, and a 404 then counts as
	 * deleted.
	 *
	 * @param Client $client The admin key's client.
	 * @param string $alias  The check alias.
	 * @param string $check  The check collection.
	 * @return string '' when it may, else the client's error code.
	 */
	private static function try_alias( Client $client, $alias, $check ) {
		$made = $client->upsert_alias( $alias, $check );
		if ( ! $made['ok'] ) {
			if ( in_array( $made['error'], Client::LOST, true ) ) {
				// The alias may have been made with its answer lost: removed at best effort, so none is left behind.
				$client->delete_alias( $alias );
			}
			return (string) $made['error'];
		}
		$gone = $client->delete_alias( $alias );
		if ( ! $gone['ok'] && 'not_found' === $gone['error'] ) {
			// Gone already (a proxy resent the delete and passed on the second answer): deleted.
			return '';
		}
		if ( ! $gone['ok'] && in_array( $gone['error'], Client::LOST, true ) ) {
			$gone = $client->delete_alias( $alias );
			if ( ! $gone['ok'] && 'not_found' === $gone['error'] ) {
				return '';
			}
		}
		return $gone['ok'] ? '' : (string) $gone['error'];
	}

	/**
	 * Disconnect (admin_post_gorilla_search_disconnect). The index on the server stays; the queued index work and its
	 * state are dropped.
	 */
	public static function handle_disconnect() {
		self::administrators_only();
		check_admin_referer( 'gorilla_search_disconnect' );
		self::forget_replace();
		self::$view = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '';
		if ( ! isset( $_POST['confirm'] ) || '1' !== sanitize_key( wp_unslash( $_POST['confirm'] ) ) ) {
			// Asked first on the page (the Connection tab's confirm card posts confirm=1), never by a JavaScript dialog.
			wp_safe_redirect( add_query_arg( 'gs_confirm', 'disconnect', Page::url( 'connection' ) ) );
			exit;
		}
		// The service's give-back, or a module's, may wait; the disconnect still finishes.
		ignore_user_abort( true );
		Client::extend_time( 60 );
		$connection = Connection::stored();
		$held       = false;
		$blocked    = false;
		if ( null !== $connection && 'hosted' === $connection['source'] ) {
			// Its failure does not keep the store connected; a blocked licence is not kept for a later
			// connect, and its notice shows.
			$released = ControlPlane::disconnect();
			$blocked  = 'blocked' === $released['error'];
			if ( ! PendingRelease::settles( $released ) ) {
				// Not confirmed (no answer, an error page): the store's token and key are kept, sealed, and the release
				// is sent again later; a key pasted meanwhile goes with that token and replaces the old one there.
				PendingRelease::keep( $connection );
			}
		}
		// The license is held while these hooks run, and let go whatever happens (a callback that throws included).
		try {
			// What a module reads about the connection's license before it goes (gorilla_search_disconnected gets it back).
			$licence_state = apply_filters( 'gorilla_search_disconnecting', array(), self::licence_view( $connection ) );
			if ( null !== $connection ) {
				self::release_own_key( $connection );
				// The license is kept, encrypted, until "Forget license", so connecting again needs nothing pasted; the
				// rows Gorilla Search Pro kept with it go now (LicenceKeys::forget_update_cache(): their download
				// addresses carry the license).
				if ( $blocked ) {
					// Not kept, the update cache and the lasting notice as for any block (one place).
					Licence::mark_blocked( (string) $connection['licence_key'] );
				} else {
					LicenceKeys::keep_licence( (string) $connection['licence_key'] );
				}
				if ( ! $blocked && '' !== (string) $connection['licence_key'] && '' === LicenceKeys::licence_without_connection() ) {
					LicenceKeys::forget_update_cache();
				}
			}
			// The connection goes first, then what a module does about its license: a check running meanwhile reads no
			// connection and writes nothing.
			Connection::clear();
			ControlPlane::forget_failure();
			do_action( 'gorilla_search_connection_cleared' );
			// True when this site may still count under the license (a module could not give its activation back): the
			// notice then says so.
			$held = (bool) apply_filters( 'gorilla_search_disconnected', $held, $licence_state );
		} finally {
			LicenceKeys::let_go();
		}
		// The one local teardown, shared with a blocked licence (Licence::end_locally()).
		Licence::end_locally();
		$hosted = null !== $connection && 'hosted' === $connection['source'];
		self::done( $blocked ? 'blocked' : 'disconnected', $held ? 'held' : ( $hosted && ! $blocked ? 'hosted' : '' ) );
	}

	/**
	 * Forget licence (admin_post_gorilla_search_forget_licence, Help): deletes the licence kept after a disconnect, so
	 * this site asks for no more updates with it. A connection's licence is never touched; nothing is sent anywhere.
	 */
	public static function handle_forget_licence() {
		self::administrators_only();
		check_admin_referer( 'gorilla_search_forget_licence' );
		if ( ! LicenceKeys::kept_in_use() ) {
			// Nothing kept to forget (a stale form after a reconnect): back to Help, no notice.
			wp_safe_redirect( Page::url( 'help' ) );
			exit;
		}
		if ( ! isset( $_POST['confirm'] ) || '1' !== sanitize_key( wp_unslash( $_POST['confirm'] ) ) ) {
			// Asked first on the page (Help's confirm card posts confirm=1), never by a JavaScript dialog.
			wp_safe_redirect( add_query_arg( 'gs_confirm', 'forget_licence', Page::url( 'help' ) ) );
			exit;
		}
		LicenceKeys::forget_kept_licence();
		// Another licence may still serve updates (the wp-config constant, or a network's earlier licence on
		// multisite): the notice says so rather than "no updates". Without a module that takes updates from the
		// store, none does.
		if ( '' !== (string) apply_filters( 'gorilla_search_updates_licence', '' ) ) {
			$code = 'licence_other_used';
		} else {
			$code = Setup::is_own() ? 'licence_forgotten_own' : 'licence_forgotten';
		}
		wp_safe_redirect( add_query_arg( 'gs_notice', $code, Page::url( 'help' ) ) );
		exit;
	}

	/**
	 * The search key: the one pasted when it is search-only, else one created with the admin key when it may. A
	 * pasted key goes through the shared probe (Licence::probe(), the own-server prefix rule): it must get "not found"
	 * for a name of the store's that does not exist and must fail to list, write or reach the outside name and
	 * <prefix without its _>0_; a step without a verdict (a 5xx, a 429, no answer) never passes it.
	 *
	 * @param array  $connection The connection being made.
	 * @param string $pasted     The pasted search key, or ''.
	 * @param array  $guard      HostGuard's verdict for the server, already made.
	 * @return array{value:string,id:int,error:string}
	 */
	private static function search_key( array $connection, $pasted, array $guard ) {
		if ( '' !== $pasted ) {
			$connection['search_key'] = $pasted;
			$problem                  = Licence::probe( $connection, $guard, Licence::RULE_OWN );
			$errors                   = array(
				'bad_answer' => 'search_key_too_strong',
				'refused'    => 'search_key_refused',
				'no_answer'  => 'unreachable',
			);
			return array(
				'value' => '' === $problem ? $pasted : '',
				'id'    => 0,
				'error' => '' === $problem ? '' : ( isset( $errors[ $problem ] ) ? $errors[ $problem ] : 'unreachable' ),
			);
		}
		$made = ( new Client( $connection ) )->create_key(
			array(
				'description' => 'Gorilla Search search-only key for ' . wp_parse_url( Connection::home(), PHP_URL_HOST ),
				'actions'     => array( 'documents:search' ),
				// Only this store's own collections, so "shop_" never reaches "shop_eu_" on a shared server.
				'collections' => array( self::names_pattern( $connection['prefix'] ) ),
			)
		);
		$ok = $made['ok'] && isset( $made['body']['value'] ) && is_string( $made['body']['value'] );
		return array(
			'value' => $ok ? $made['body']['value'] : '',
			'id'    => $ok && isset( $made['body']['id'] ) ? (int) $made['body']['id'] : 0,
			'error' => $ok ? '' : 'search_key_needed',
		);
	}

	/**
	 * Deletes the search key this plugin created on an own server, so no old browser key keeps working.
	 *
	 * @param array      $connection The connection the key belongs to.
	 * @param array|null $kept       The connection that stays stored, whose own key is never deleted; null for none.
	 */
	private static function release_own_key( array $connection, $kept = null ) {
		if ( 'own' !== $connection['source'] || empty( $connection['search_key_id'] ) ) {
			return;
		}
		if ( is_array( $kept ) && (int) $kept['search_key_id'] === (int) $connection['search_key_id'] && Connection::same_place( $kept, $connection ) ) {
			// The connection that stays stored searches with this very key (only its license was to change).
			return;
		}
		( new Client( $connection ) )->delete_key( (int) $connection['search_key_id'] );
	}

	/**
	 * Stores a tested connection, makes the scoped key, forgets the earlier version's connection, and returns.
	 *
	 * @param array         $connection The connection.
	 * @param array|null    $copied     The copied connection whose store the service moved here (a copy of the site),
	 *                                  taken as the one before, so its index is kept; null otherwise.
	 * @param bool          $not_moved  The move was asked and the service made a new store instead (the old address
	 *                                  still uses its index): the notice says so.
	 * @param string[]|null $claim      The names under the own server's prefix that exist without this site's mark,
	 *                                  read by this own connect: marked once the connection is stored
	 *                                  (SiteMark::claim()); null when this request read none (a hosted connect, a
	 *                                  license added alone).
	 */
	private static function store( array $connection, $copied = null, $not_moved = false, $claim = null ) {
		$connection = array_merge( Connection::FIELDS, $connection );
		// Read fresh: another request may have stored a connection while this one waited on the network; that one is
		// the one released below. On a copy none is readable: the copied store's connection stands for it.
		$previous = Connection::fresh();
		$previous = null === $previous && is_array( $copied ) ? $copied : $previous;
		$connection['connected_at'] = time();
		// Pasted now (own-server form), as against the stored or kept licence an empty field takes below.
		$pasted = '' !== (string) $connection['licence_key'];
		if ( '' === (string) $connection['licence_key'] && null !== $previous && '' !== (string) $previous['licence_key'] ) {
			// The own-server form's licence field is never filled in again: left empty, the stored licence stays, so a
			// re-save or a move from the service to an own server never stops updates.
			$connection['licence_key'] = (string) $previous['licence_key'];
		} elseif ( '' === (string) $connection['licence_key'] ) {
			// Left empty while no connection holds a licence: the one kept after a disconnect, if any, as on the welcome
			// screen.
			$connection['licence_key'] = LicenceKeys::kept_licence();
		}
		$licence = (string) $connection['licence_key'];
		$old     = null !== $previous ? (string) $previous['licence_key'] : '';
		// The stored licence typed again is not a new one: it never blocks a change the empty field would save.
		$pasted = $pasted && ! LicenceKeys::same_licence( '' !== $old ? $old : LicenceKeys::kept_licence(), $licence );
		// Their licenses are held while the hooks below run, and let go whatever happens (a callback that throws
		// included; done() ends the request).
		try {
			// What a hook sees of the two connections: source, identity and license fingerprint, never a key.
			$new_view      = self::licence_view( $connection );
			$previous_view = self::licence_view( $previous );
			// A module acts on the connection's license before it is saved; its answer goes
			// to the later hooks, and one of STOP_CODES in 'stop' ends the connect here with nothing saved and the search
			// key this connect made deleted (after the module gave back what it activated).
			$licence_step = apply_filters( 'gorilla_search_connecting', array( 'stop' => '' ), $new_view, $previous_view, $pasted );
			$stop         = is_array( $licence_step ) && isset( $licence_step['stop'] ) && is_string( $licence_step['stop'] ) ? $licence_step['stop'] : '';
			if ( in_array( $stop, self::STOP_CODES, true ) ) {
				self::release_own_key( $connection, $previous );
				// done() exits, and exit skips the finally below: the license is let go first.
				LicenceKeys::let_go();
				if ( self::$replace ) {
					// The service did the replacement: its key is left for the status check, never "not changed".
					self::replace_unsure( (string) $connection['licence_key'], $previous );
				}
				self::done( $stop );
			}
			if ( ! Connection::save( $connection ) ) {
				// The previous connection stays as it was, keys included; the new search key is not kept, nor an
				// activation made for it now.
				self::release_own_key( $connection, $previous );
				// A new store the service made for this connect is given back, as when its keys fail the probe: it would hold
				// the plan's site until the service lapsed it. Not yet while the kept connection holds the same licence, on
				// the service or an own server (its updates): this path still sends nothing then, and the service lapses
				// the store after 8 days. The failed key test sends such a store's release (relying on the service's rule
				// that gives back no activation while another store of the licence on the site is in use, section 2.3 of
				// the connection contract); this path follows it later (FEATURE_BACKLOG.md). A give-back the service did
				// not confirm is kept and sent again (PendingRelease).
				$kept_same = null !== $previous && LicenceKeys::same_licence( (string) $previous['licence_key'], (string) $connection['licence_key'] );
				if ( 'hosted' === $connection['source'] && ! $kept_same && ( null === $previous || 'hosted' !== $previous['source'] || $previous['store_id'] !== $connection['store_id'] ) ) {
					if ( ! PendingRelease::settles( ControlPlane::disconnect( $connection ) ) ) {
						PendingRelease::keep( $connection, true );
					}
				}
				// What a module did for this connect's license is undone or kept.
				do_action( 'gorilla_search_connect_not_saved', $licence_step, $new_view, $previous_view );
				if ( 'hosted' === $connection['source'] ) {
					// The service answered, then the save failed here: its reason for support.
					ControlPlane::note_failure( array( 'status' => 200 ), 'save_failed' );
				}
				LicenceKeys::let_go();
				if ( self::$replace ) {
					// The service did the replacement and the save failed here: its key is left for the status check.
					self::replace_unsure( (string) $connection['licence_key'], $previous );
				}
				self::done( 'save_failed' );
			}
			// Saved: the own-server form's address and prefix, kept for a refusal, go.
			delete_transient( 'gorilla_search_form_' . get_current_user_id() );
			// And a key kept for a replacement: the connection it was for is no longer the one stored.
			self::forget_replace();
			// A connection works again: the blocked notice, if any, no longer applies, nor the last failed
			// connect's reason.
			delete_option( Licence::BLOCKED );
			ControlPlane::forget_failure();
			// A new connection starts its first index; the old one's queue and state mean nothing here. Queued,
			// so this request sends nothing more. The same place again (a new key, the form saved again) keeps the index.
			// A connection the service had stopped starts a new index too: what changed meanwhile was not sent.
			// Done at once after the save, before any network call below: a request
			// killed during the old key's release, the licence's give-back or the browser key's refresh must never leave
			// the shop live on a store with no index and no build queued.
			// Another site's index replaced by choice is never kept as this site's: a new one is built.
			$keeps = '' === self::$replace_prefix && Licence::keeps_index( $previous, $connection );
			// A stop of the stored store ends here, through the licence code, before the start is queued and the browser's
			// key is made (get() is null while a stop applies): a runner that takes the start at once must find the
			// connection usable.
			Licence::clear_stop();
			// What searches learned of the connection before is not this one's, nor, in another place, its found-nothing
			// count and phrases: forgotten before the start is queued, so nothing the new build records at once is wiped
			// afterwards.
			Search::forget_connection_answers();
			Search::forget_found_nothing_elsewhere( $previous, $connection );
			$saved = Connection::stored();
			// The browser key's settings hook reads the new node (its product fields): held back while the index is reset
			// and the settings written, so nothing waits on the network before the start is queued; the key is made once,
			// explicitly, just after. Released whatever happens.
			ScopedKey::hold();
			try {
				$adopted = null !== $saved && $keeps;
				if ( $adopted ) {
					Indexer::adopt( $saved );
				} else {
					Indexer::reset();
				}
				self::queue_index( $adopted, $copied );
				// Another plan: products set aside on the free plan, a kept index rebuilt behind the alias under a new cap.
				// Local only here (nothing waits on the network inside the hold): its requests follow the local writes.
				Licence::plan_changed( $previous, $connection, $adopted, false );
				// The settings are written now too, before the waits below.
				Settings::update( array( 'welcome_done' => true ) );
				// What is searched is written as it stands, so a later switch of edition never changes it; here, inside the
				// hold, so its settings hook never reaches the node before the start is queued.
				Settings::keep_post_types();
			} finally {
				ScopedKey::release();
			}
			// Local writes too, before the waits below: nothing kept from the connection before stays (the next status
			// check may call at once). Licence::sync() and a new store's first check wait for the activation's answer
			// below (sync() schedules from it, and the first check after it).
			Licence::forget();
			delete_option( self::EARLIER_OPTION );
			// The plan change's requests, now that every local write is done: the owed deletion of the products
			// collection (to the free plan on the same server) and the cut-off past a new cap.
			Licence::plan_sent( $previous, $connection, $adopted );
			// The browser key last: it reads the new node, so it comes after the local writes, not before them.
			ScopedKey::refresh();
			// The names under the prefix now this site's: marked, so a second site on this prefix is asked first.
			// Called with no names too, once they were read: then nothing is sent and only an earlier refusal's line
			// goes.
			if ( null !== $claim && null !== $saved && 'own' === $saved['source'] ) {
				SiteMark::claim( new Client( $saved ), $claim );
			} elseif ( null !== $saved && 'own' !== $saved['source'] ) {
				// The service's stores are not marked: an own server's refused mark no longer concerns this site.
				Queue::forget_source( SiteMark::PROBLEM_SOURCE );
			}
			// Only now the previous connection's keys are released: a hosted store that moves to its own server, an own
			// server's created key replaced by a new one, or a hosted store that got another store id.
			if ( null !== $previous ) {
				$same_hosted = 'hosted' === $previous['source'] && 'hosted' === $connection['source'] && $previous['store_id'] === $connection['store_id'];
				if ( 'hosted' === $previous['source'] && ! $same_hosted ) {
					// A give-back the service did not confirm is kept and sent again (PendingRelease), unless this
					// connection makes it moot (the same licence on this address): then it is dropped, a problem for
					// Status as after_connect() records one.
					$released = ControlPlane::disconnect( $previous );
					if ( ! PendingRelease::settles( $released ) ) {
						if ( PendingRelease::moot( $previous, $connection ) ) {
							PendingRelease::dropped_moot( $previous, $connection );
						} else {
							PendingRelease::keep( $previous );
						}
					}
				}
				// Another key, or the same id on another server (ids are each server's own).
				if ( (int) $previous['search_key_id'] !== (int) $connection['search_key_id'] || ! Connection::same_place( $previous, $connection ) ) {
					self::release_own_key( $previous );
				}
				if ( '' !== $old && ! LicenceKeys::same_licence( $old, $licence ) ) {
					// Another license now: the rows Gorilla Search Pro kept carry the old one in their download addresses
					// (a site that is free now may hold them from Pro or an earlier version).
					LicenceKeys::forget_update_cache();
				}
			}
			// A release still pending from a Disconnect the service did not confirm: moot when this connection is on its
			// store again, else sent now.
			PendingRelease::after_connect( $connection );
			// Saved, and the previous connection's keys released: a module finishes what it does about the license (gives an
			// earlier one back, activates one moved from the service, records the answer).
			do_action( 'gorilla_search_connected', $licence_step, $new_view, $previous_view );
			// Changes kept from an outage while the store could not send them (no connection, or one the service
			// stopped) get their resend; a connection to another place forgot them with its index (Indexer::reset()).
			Queue::resend_kept();
		} finally {
			LicenceKeys::let_go();
		}
		// The daily status check while connected by licence (its own group: the reset above leaves it), and the
		// activation check from the answer just written; a licence is now stored encrypted, whatever the source, so
		// sync() deletes the earlier version's plain-text copy.
		Licence::sync();
		// A new store: the status check runs once now, in the background (the control plane expects a
		// check soon after a connect), and the day's
		// fresh-start stamp is set. After sync(): queued before it, Action Scheduler refuses the daily check as a
		// duplicate of this one.
		$old_token = null !== $previous ? (string) $previous['store_token'] : '';
		// A copy's store moved here counts as new to this address: the service hears from it at once.
		$new_store = null !== $saved && Connection::is_token( $saved['store_token'] ) && ( is_array( $copied ) || ! hash_equals( $old_token, (string) $saved['store_token'] ) );
		if ( $new_store ) {
			// A moved store is not a new one: no fresh-start stamp.
			Licence::new_store( ! is_array( $copied ) );
		}
		// "Connect and install": the background helper last, with its own time allowance, once everything above is
		// written (a request cut off in the install loses nothing of the connect; a failed install leaves the connection
		// as it is, and the Action Scheduler notice then offers WordPress's own install screen). Once it is installed,
		// what the steps above could not queue without it is queued now: a new index's leftover actions from an earlier
		// copy of the library cancelled first (reset() could not), then the index's start or a copy's repair, the daily
		// status check and a new store's first check (each queued once, whoever asks twice).
		if ( self::$install_helper && ! Plugin::background() && Helper::install() ) {
			if ( ! $adopted && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( '', array(), Queue::GROUP );
			}
			self::queue_index( $adopted, $copied );
			if ( $adopted && is_array( $previous ) && ! Cap::free( $previous ) && Cap::free( $connection ) ) {
				// To the free plan with the index kept: the products' queued work, which plan_changed() could not cancel
				// without the library, is cancelled now.
				Indexer::set_aside( 'products', 'plan' );
			}
			Licence::sync();
			if ( $new_store ) {
				Licence::new_store( ! is_array( $copied ) );
			}
		}
		if ( self::$replace ) {
			// The old free key replaced: its own notice, with the new key's last four characters, and whether the index
			// is rebuilt (a connection the service had stopped starts a new one).
			self::done( 'free_key_replaced', substr( $licence, -4 ) . ( $keeps ? '' : self::REBUILT ) );
		}
		// The notice says whether this connect kept the index, once: the detail is read once.
		// After the choice of a prefix (handle_prefix_choice()) the notice says which.
		self::done( 'connected', $keeps ? 'kept' : ( '' !== self::$chosen ? self::$chosen : ( $not_moved ? 'not_moved' : '' ) ) );
	}

	/**
	 * Queues the index's background work for a connection just stored: a new index's start, or for an index kept from
	 * a copy of the site whose store moved here, the daily repair and its one-off run now (the database and the index
	 * parted when the site was copied). Without Action Scheduler nothing is queued (every admin screen says it is
	 * needed); store() asks again once "Connect and install" has installed it.
	 *
	 * @param bool       $adopted Whether the index was kept (Indexer::adopt()), not reset.
	 * @param array|null $copied  The copied connection whose store moved here, or null.
	 */
	private static function queue_index( $adopted, $copied ) {
		if ( ! $adopted ) {
			Indexer::queue_start();
			return;
		}
		if ( is_array( $copied ) && Plugin::background() ) {
			// Its daily run first, which a copy made without the scheduler's tables would lack (schedule() looks for any
			// repair action, so the one-off run comes after it).
			Tables::ensure();
			Repair::schedule();
			as_enqueue_async_action( Repair::HOOK, array(), Queue::GROUP, false, Repair::PRIORITY );
		}
	}

	/**
	 * What the license hooks are given of a connection: its source, its identity (Licence::identity(), a hash, so a
	 * hook can ask Licence::still() whether it is still the stored one) and its license's fingerprint
	 * (LicenceKeys::fingerprint()). Never its license, keys or store token: the license is held while the hooks run
	 * (LicenceKeys::hold()), and the module that acts on it reads it back (LicenceKeys::held()).
	 *
	 * @param array|null $connection A connection, or null.
	 * @return array{source:string,identity:string,fingerprint:string}|null
	 */
	private static function licence_view( $connection ) {
		if ( ! is_array( $connection ) ) {
			return null;
		}
		return array(
			'source'      => (string) $connection['source'],
			'identity'    => Licence::identity( $connection ),
			'fingerprint' => LicenceKeys::hold( (string) $connection['licence_key'] ),
		);
	}

	/**
	 * The name prefix: the one given, cleaned, or one made from the site's address (letters, digits and _, at most
	 * 24 characters, ending in _).
	 *
	 * @param string $given The prefix typed, or ''.
	 * @return string
	 */
	public static function prefix( $given ) {
		if ( '' !== $given ) {
			$base   = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $given ) ), '_' );
			$prefix = substr( '' === $base ? 'store' : $base, 0, 23 ) . '_';
		} else {
			// From the site's address, with a short hash of the whole address, so two sites whose names differ
			// only after the cut (or by their ending) never share a prefix.
			$home   = Connection::home();
			$host   = (string) wp_parse_url( $home, PHP_URL_HOST );
			$base   = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $host ) ), '_' );
			$prefix = substr( '' === $base ? 'store' : $base, 0, 18 ) . '_' . substr( md5( $home ), 0, 4 ) . '_';
		}
		// One underscore at a time, so a prefix shown in the form comes back unchanged when it is sent again.
		return (string) preg_replace( '/_+/', '_', $prefix );
	}

	/**
	 * The collections a store's keys may reach: its own products and content collections and nothing else
	 * (Typesense matches the whole name, so "shop_" never reaches "shop_eu_").
	 *
	 * @param string $prefix The store's prefix.
	 * @return string
	 */
	public static function names_pattern( $prefix ) {
		return $prefix . '(products|content)(_[0-9]+)?';
	}

	/**
	 * Whether the earlier version's connection is still stored (its key was printed into the shop's pages).
	 *
	 * @return bool
	 */
	public static function had_earlier_version() {
		$old = get_option( self::EARLIER_OPTION, array() );
		return is_array( $old ) && ! empty( $old['api_key'] );
	}

	/**
	 * The capability every handler here asks for first; its own nonce follows in the handler itself.
	 *
	 * @param string $refusal The words of a refusal for want of the capability, or '' for the connect's.
	 */
	private static function administrators_only( $refusal = '' ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			self::refuse( $refusal );
		}
	}

	/**
	 * Ends the request with a 403 for a user who may not do this.
	 *
	 * @param string $refusal The words of the refusal, or '' for the connect's.
	 * @return never
	 */
	private static function refuse( $refusal = '' ) {
		wp_die( esc_html( '' !== $refusal ? $refusal : __( 'Only an administrator can connect Gorilla Search.', 'gorilla-search' ) ), '', array( 'response' => 403 ) );
	}

	/**
	 * Whether this user may connect a server of their own choosing: an administrator, and on a network one who may
	 * manage the network's options too (the form makes the web server send requests to the address typed).
	 *
	 * @return bool
	 */
	public static function can_connect_own() {
		return current_user_can( self::CAPABILITY ) && ( ! is_multisite() || current_user_can( self::NETWORK_CAPABILITY ) );
	}

	/**
	 * Whether the own-server connect may send to the port of a checked address: one of OWN_PORTS or of those the
	 * site adds. This computer on a local or development site (HostGuard's own exception) is not held to the list.
	 *
	 * @param array $guard HostGuard::check() of the address typed.
	 * @return bool
	 */
	private static function port_allowed( array $guard ) {
		if ( ! empty( $guard['loopback_dev'] ) ) {
			return true;
		}
		return in_array( (int) $guard['port'], self::own_ports(), true );
	}

	/**
	 * The ports the own-server connect may send a request to: OWN_PORTS, or the site's own list. The address notice
	 * names the same list.
	 *
	 * @return int[]
	 */
	public static function own_ports() {
		/**
		 * Filters the ports the own-server connect may send a request to.
		 *
		 * @param int[] $ports The ports allowed: 443 and 8108.
		 */
		$ports = apply_filters( 'gorilla_search_own_server_ports', self::OWN_PORTS );
		return array_values( array_unique( array_map( 'intval', (array) $ports ) ) );
	}

	/**
	 * A posted text field, already cleaned, without the white space around it and cut to a length.
	 *
	 * @param string $value The cleaned value.
	 * @param int    $max   Longest value kept, in characters.
	 * @return string
	 */
	private static function cut( $value, $max ) {
		return mb_substr( trim( (string) $value ), 0, (int) $max );
	}

	/**
	 * "Not now" on the switch offer (admin_post_gorilla_search_dismiss_switch): the offer never shows again on this
	 * site. An administrator only, as the switch itself.
	 */
	public static function handle_dismiss_switch() {
		self::administrators_only( __( 'Only an administrator can change this.', 'gorilla-search' ) );
		check_admin_referer( Setup::DISMISS_ACTION );
		// Autoloaded: Status reads it on every view, and it is one short word.
		update_option( Setup::OFFER_OPTION, 'dismissed', true );
		wp_safe_redirect( Page::url( 'connection' ) );
		exit;
	}

	/**
	 * Back to the page with a notice, by one rule: a connect, replacement or disconnect that succeeded
	 * goes to Overview; anything else goes back to the view its form posted, when that is one of the page's own
	 * (Page::TABS, Page::VIEWS), else to the setup wizard. Every form that can be refused posts its view.
	 *
	 * @param string $code   Notice code.
	 * @param string $detail A detail to show with it (the other site's address), kept for this user for a minute.
	 */
	private static function done( $code, $detail = '' ) {
		if ( '' !== self::$busy_store ) {
			// The connect is done (stored or refused): the kept releases may be sent again.
			PendingRelease::connect_done( self::$busy_store );
			self::$busy_store = '';
		}
		if ( self::$replace_lock ) {
			delete_option( self::REPLACE_LOCK . get_current_user_id() );
			self::$replace_lock = false;
		}
		if ( array() !== self::$refusal && ! in_array( $code, array( 'connected', 'free_key_replaced', 'disconnected' ), true ) ) {
			// The refusal's reason and support code, read once by the page with the notice.
			set_transient( self::REFUSAL . get_current_user_id(), self::$refusal, 60 );
		} elseif ( false !== get_transient( self::REFUSAL . get_current_user_id() ) ) {
			delete_transient( self::REFUSAL . get_current_user_id() );
		}
		if ( '' !== $detail ) {
			set_transient( 'gorilla_search_notice_' . get_current_user_id(), $detail, 60 );
		} else {
			// One notice's detail never shows with another's (a "kept" left by a redirect the browser gave up on).
			delete_transient( 'gorilla_search_notice_' . get_current_user_id() );
		}
		$view = self::$view;
		if ( in_array( $code, array( 'connected', 'free_key_replaced', 'disconnected' ), true ) ) {
			// A hosted connect sent from an allowed view (the license card on Settings) lands where it was sent from;
			// every other connect, a replaced key and a disconnect on Overview.
			$stored = 'connected' === $code && in_array( $view, self::CONNECTED_VIEWS, true ) ? Connection::fresh() : null;
			$tab    = null !== $stored && 'hosted' === $stored['source'] ? $view : 'overview';
		} else {
			// A form of an earlier version left open across the update (view=status) returns to its new tab.
			$view = isset( Page::OLD_TABS[ $view ] ) ? Page::OLD_TABS[ $view ] : $view;
			$tab  = in_array( $view, array_merge( Page::TABS, Page::VIEWS ), true ) ? $view : '';
		}
		wp_safe_redirect( add_query_arg( 'gs_notice', rawurlencode( $code ), Page::url( $tab ) ) );
		exit;
	}
}
