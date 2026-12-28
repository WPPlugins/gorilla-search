<?php
/**
 * File: includes/Core/Client.php
 * Version: 0.1.23
 * Description: The only code that talks to Typesense. Every request passes HostGuard first, sends the key only to
 *              the connection's own host, verifies the server's certificate whatever another plugin's filters say,
 *              follows no redirect, reads at most 5 MB and waits 2 s for a search, 10 s for writes. Every method
 *              answers array( ok, status, body, error ) with one error code per failure (unreachable, timeout,
 *              unauthorized, forbidden, not_found, conflict, rate_limited, server_error, redirect, too_large,
 *              bad_answer, unsafe_host); the key is never part of an answer, an error or a log. The results page's
 *              client (for_page()) sends the page key and uses HostGuard's kept verdict (HostGuard::cached()): where the
 *              request is pinned to its address (HostGuard::pinned()) the background makes it again before it runs
 *              out, so a search waits for no DNS lookup; where it is not, a verdict serves the check for a minute. with_guard() reuses one verdict for several requests where they are
 *              pinned, and checks each request again where they are not; REFUSED (refused()) names the errors that
 *              are the server refusing the key. send() numbers each request and fires gorilla_search_request_start
 *              before it (the host, port and address HostGuard approved) and gorilla_search_request_end after it,
 *              however it ends, so an edition can hold the connection to the approved address; this file sets no
 *              transport option itself. WordPress's own address check (reject_unsafe_urls) stays on for these
 *              requests whatever another plugin's filter says.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Typesense client.
 */
final class Client {

	/** The errors that may hide an answer the server gave (no answer, or a 5xx): a step worth sending again. */
	const LOST = array( 'timeout', 'unreachable', 'server_error' );


	/** Errors that mean the server refused the key (401, 403). */
	const REFUSED = array( 'unauthorized', 'forbidden' );

	/**
	 * Whether an error code is one of REFUSED.
	 *
	 * @param string $error An error code of this class.
	 * @return bool
	 */
	public static function refused( $error ) {
		return in_array( (string) $error, self::REFUSED, true );
	}

	const MAX_ANSWER = 5242880;

	/**
	 * The number of the last request send() made in this process (each request's own, named in both actions).
	 *
	 * @var int
	 */
	private static $requests = 0;

	/**
	 * The connection.
	 *
	 * @var array
	 */
	private $connection;

	/**
	 * The key this client sends.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Whether HostGuard's cached verdict is used (the results page).
	 *
	 * @var bool
	 */
	private $cached_guard = false;

	/**
	 * Whether request() tells FailureRun its outcome (not for the results page's client: Search::send() does).
	 *
	 * @var bool
	 */
	private $counts = true;

	/**
	 * A verdict to use for every request instead of a lookup, where the requests are pinned to it (with_guard(): the
	 * licence probe resolves once).
	 *
	 * @var array|null
	 */
	private $guard = null;

	/**
	 * A client for a connection.
	 *
	 * @param array  $connection A connection (Connection::get()).
	 * @param string $key_kind   'admin' (writes) or 'search'.
	 */
	public function __construct( array $connection, $key_kind = 'admin' ) {
		$this->connection = array_merge( Connection::FIELDS, $connection );
		$this->key        = (string) ( 'search' === $key_kind ? $this->connection['search_key'] : $this->connection['admin_key'] );
	}

	/**
	 * The results page's client: the page key (ScopedKey::for_page()) and HostGuard's cached verdict.
	 *
	 * @param array $connection A connection (Connection::get()).
	 * @return self
	 */
	public static function for_page( array $connection ) {
		$client               = new self( $connection, 'search' );
		$client->key          = ScopedKey::for_page( $client->connection );
		$client->cached_guard = true;
		// The page's searches tell FailureRun themselves (Search::send()), past the page's own time budget, which is not
		// the server's fault.
		$client->counts = false;
		return $client;
	}

	/**
	 * This client with a HostGuard verdict already made for its server, used for every request instead of a lookup
	 * of its own (the licence probe resolves the node once). Only where the requests are pinned to its address
	 * (HostGuard::pinned()): otherwise each request checks again, since the name may answer differently by then.
	 *
	 * @param array $guard HostGuard::check() of Connection::base_url() of this client's connection.
	 * @return self
	 */
	public function with_guard( array $guard ) {
		$this->guard = $guard;
		return $this;
	}

	/**
	 * Whether the server answers.
	 *
	 * @return array
	 */
	public function health() {
		return $this->request( 'GET', '/health', null, 3 );
	}

	/**
	 * The collections this key may see (Typesense lists only those within the key's own collection limit).
	 *
	 * @return array
	 */
	public function list_collections() {
		return $this->request( 'GET', '/collections', null, 5 );
	}

	/**
	 * One collection.
	 *
	 * @param string $name    Collection or alias.
	 * @param int    $timeout Seconds.
	 * @return array
	 */
	public function get_collection( $name, $timeout = 5 ) {
		return $this->request( 'GET', '/collections/' . rawurlencode( $name ), null, max( 1, (int) $timeout ) );
	}

	/**
	 * Creates a collection.
	 *
	 * @param array $schema Schema with its name.
	 * @return array
	 */
	public function create_collection( array $schema ) {
		return $this->request( 'POST', '/collections', $schema, 10 );
	}

	/**
	 * Deletes a collection.
	 *
	 * @param string $name Collection.
	 * @return array
	 */
	public function delete_collection( $name ) {
		return $this->request( 'DELETE', '/collections/' . rawurlencode( $name ), null, 10 );
	}

	/**
	 * Changes a collection's settings that may change once it is made (Typesense 30: synonym_sets, PATCH
	 * /collections/<name or alias>, which replaces the collection's whole list of linked sets).
	 *
	 * @param string $name    Collection or alias.
	 * @param array  $changes The settings to change.
	 * @param int    $timeout Seconds.
	 * @return array
	 */
	public function update_collection( $name, array $changes, $timeout = 10 ) {
		return $this->request( 'PATCH', '/collections/' . rawurlencode( $name ), $changes, max( 1, (int) $timeout ) );
	}

	/**
	 * Upserts documents in one request.
	 *
	 * @param string $collection Collection or alias.
	 * @param array  $docs       Documents.
	 * @return array Body: one result per document.
	 */
	public function import( $collection, array $docs ) {
		$lines = array();
		foreach ( $docs as $doc ) {
			$lines[] = wp_json_encode( $doc );
		}
		$answer = $this->request( 'POST', '/collections/' . rawurlencode( $collection ) . '/documents/import?action=upsert', implode( "\n", $lines ), 10, 'text/plain', false );
		if ( $answer['ok'] ) {
			$results = array();
			foreach ( explode( "\n", (string) $answer['raw'] ) as $line ) {
				$results[] = json_decode( $line, true );
			}
			$answer['body'] = $results;
		}
		unset( $answer['raw'] );
		return $answer;
	}

	/**
	 * Deletes the documents a filter matches (by id).
	 *
	 * @param string $collection Collection or alias.
	 * @param string $filter     filter_by, such as id:[1,2].
	 * @return array Body holds num_deleted.
	 */
	public function delete_documents( $collection, $filter ) {
		return $this->request( 'DELETE', '/collections/' . rawurlencode( $collection ) . '/documents?' . http_build_query( array( 'filter_by' => (string) $filter ), '', '&', PHP_QUERY_RFC3986 ), null, 10 );
	}

	/**
	 * Exports the documents a filter matches, only the fields asked for.
	 *
	 * @param string   $collection Collection or alias.
	 * @param string   $filter     filter_by, such as wp_id:[0..9999].
	 * @param string[] $fields     Fields to include.
	 * @return array Body: the documents, one array each.
	 */
	public function export( $collection, $filter, array $fields ) {
		$query  = http_build_query(
			array(
				'filter_by'      => (string) $filter,
				'include_fields' => implode( ',', $fields ),
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$answer = $this->request( 'GET', '/collections/' . rawurlencode( $collection ) . '/documents/export?' . $query, null, 30, 'application/json', false );
		if ( $answer['ok'] ) {
			$docs = array();
			foreach ( explode( "\n", (string) $answer['raw'] ) as $line ) {
				$doc = json_decode( $line, true );
				if ( is_array( $doc ) ) {
					$docs[] = $doc;
				}
			}
			$answer['body'] = $docs;
		}
		unset( $answer['raw'] );
		return $answer;
	}

	/**
	 * One search.
	 *
	 * @param string $collection Collection or alias.
	 * @param array  $params     Search parameters (encoded here, never by the caller).
	 * @return array
	 */
	public function search( $collection, array $params ) {
		return $this->request( 'GET', '/collections/' . rawurlencode( $collection ) . '/documents/search?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ), null, 2 );
	}

	/**
	 * Several searches in one request.
	 *
	 * @param array     $searches Search parameter sets, each with its collection.
	 * @param int|float $timeout  Seconds (a float is kept: a results page's request gets what is left of its budget).
	 * @return array
	 */
	public function multi_search( array $searches, $timeout = 2 ) {
		return $this->request( 'POST', '/multi_search', array( 'searches' => array_values( $searches ) ), $timeout );
	}

	/**
	 * Points an alias at a collection.
	 *
	 * @param string $alias      Alias.
	 * @param string $collection Collection.
	 * @return array
	 */
	public function upsert_alias( $alias, $collection ) {
		return $this->request( 'PUT', '/aliases/' . rawurlencode( $alias ), array( 'collection_name' => $collection ), 10 );
	}

	/**
	 * Raises the request's time limit to $seconds when it is lower and the host allows it: a connect waits up to 25 s on
	 * the service, then tests the keys on the node (Admin\Connect, Core\Licence's fresh start).
	 *
	 * @param int $seconds Seconds.
	 */
	public static function extend_time( $seconds ) {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 && $limit < (int) $seconds && function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			set_time_limit( (int) $seconds ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- raised only, only when the host allows it, for a connect that waits on the service.
		}
	}

	/**
	 * Deletes an alias (the own-server connect's alias check).
	 *
	 * @param string $alias Alias.
	 * @return array
	 */
	public function delete_alias( $alias ) {
		return $this->request( 'DELETE', '/aliases/' . rawurlencode( $alias ), null, 10 );
	}

	/**
	 * Deletes a key.
	 *
	 * @param int $id      Key id.
	 * @param int $timeout Seconds (uninstall's budget; 10 otherwise).
	 * @return array
	 */
	public function delete_key( $id, $timeout = 10 ) {
		return $this->request( 'DELETE', '/keys/' . (int) $id, null, max( 1, (int) $timeout ) );
	}

	/**
	 * Creates a key (own server only: on a shared node no store key may).
	 *
	 * @param array $spec Key description, actions and collections.
	 * @return array Body holds the new key's value once.
	 */
	public function create_key( array $spec ) {
		return $this->request( 'POST', '/keys', $spec, 10 );
	}

	/**
	 * Sends through wp_safe_remote_request(), opening for this host and this request only the connection's port
	 * and, on a local or development site, WordPress's external-host check for this computer (HostGuard allowed
	 * both). The server's certificate is verified for this request, no redirect is followed and the answer's size
	 * limit is never above the request's (a smaller one a filter set is kept), whatever a filter of another plugin
	 * says (the request may carry a key); every other request keeps what that plugin chose, and so does the
	 * certificate check of a request to this computer on a local or development site. The actions
	 * gorilla_search_request_start and gorilla_search_request_end bracket the request.
	 *
	 * @param string $url   Address.
	 * @param array  $args  Request arguments.
	 * @param array  $guard HostGuard::check() result.
	 * @return array|\WP_Error
	 */
	public static function send( $url, array $args, array $guard ) {
		$host    = strtolower( rtrim( (string) $guard['host'], '.' ) );
		$port    = (int) $guard['port'];
		$address = isset( $guard['address'] ) ? (string) $guard['address'] : '';
		// wp_safe_remote_request() allows ports 80, 443 and 8080 only; Typesense often listens on 8108.
		$ports    = function ( $allowed, $request_host ) use ( $host, $port ) {
			return strtolower( rtrim( (string) $request_host, '.' ) ) === $host ? array_merge( (array) $allowed, array( $port ) ) : $allowed;
		};
		$external = function ( $is_external, $request_host ) use ( $host ) {
			return strtolower( rtrim( (string) $request_host, '.' ) ) === $host ? true : $is_external;
		};
		// This computer on a local or development site (HostGuard's own exception) keeps what the site chose: a search
		// server there may show a certificate the developer made. Every other request is strict.
		$strict  = empty( $guard['loopback_dev'] );
		$request = ++self::$requests;
		// The request leaves as it was made: no filter on its arguments switches certificate checks off or lets it
		// follow a redirect (the key would go to the address a redirect names). A certificate bundle another callback
		// chose is kept; switched off, WordPress's own bundle is used again.
		$bundle   = true;
		$redirect = isset( $args['redirection'] ) ? (int) $args['redirection'] : 0;
		$limit    = isset( $args['limit_response_size'] ) ? (int) $args['limit_response_size'] : null;
		$verified = function ( $request_args, $request_url = '' ) use ( $url, $strict, $redirect, $limit, &$bundle ) {
			if ( $request_url !== $url || ! is_array( $request_args ) ) {
				return $request_args;
			}
			$request_args['redirection'] = $redirect;
			// WordPress's own address and port check (wp_http_validate_url()) is never switched off for this request;
			// this computer on a local or development site passes it through http_request_host_is_external below.
			$request_args['reject_unsafe_urls'] = true;
			if ( null !== $limit && $limit > 0 ) {
				// The answer's size limit: the request's, or a smaller one a filter set; no filter raises or removes it.
				$filtered                            = isset( $request_args['limit_response_size'] ) ? (int) $request_args['limit_response_size'] : 0;
				$request_args['limit_response_size'] = $filtered > 0 ? min( $limit, $filtered ) : $limit;
			}
			if ( $strict ) {
				$request_args['sslverify'] = true;
				if ( ! empty( $request_args['sslcertificates'] ) && is_string( $request_args['sslcertificates'] ) ) {
					$bundle = $request_args['sslcertificates'];
				}
			}
			return $request_args;
		};
		$verify   = function ( $checked, $request_url = '' ) use ( $url, $strict, &$bundle ) {
			if ( ! $strict || $request_url !== $url ) {
				return $checked;
			}
			return $checked ? $checked : $bundle;
		};
		add_filter( 'http_allowed_safe_ports', $ports, 10, 2 );
		add_filter( 'https_ssl_verify', $verify, PHP_INT_MAX, 2 );
		add_filter( 'http_request_args', $verified, PHP_INT_MAX, 2 );
		if ( ! empty( $guard['loopback_dev'] ) ) {
			add_filter( 'http_request_host_is_external', $external, 10, 2 );
		}
		// Removed however the request ends, a callback that throws included: nothing outlives its request.
		try {
			/**
			 * Fires just before a request to the search server or the service leaves: the host, port and address
			 * HostGuard approved, and whether certificate checks are forced on (false only for this computer on a
			 * local or development site). gorilla_search_request_end follows however the request ends.
			 *
			 * @param string $url     The request's address.
			 * @param string $host    The approved host, lower case.
			 * @param int    $port    Its port.
			 * @param string $address The approved address, or '' when HostGuard named none.
			 * @param bool   $strict  Whether certificate checks are forced on.
			 * @param int    $request The request's number, which gorilla_search_request_end names again.
			 */
			do_action( 'gorilla_search_request_start', $url, $host, $port, $address, $strict, $request );
			$response = wp_safe_remote_request( $url, $args );
		} finally {
			remove_filter( 'http_allowed_safe_ports', $ports, 10 );
			remove_filter( 'https_ssl_verify', $verify, PHP_INT_MAX );
			remove_filter( 'http_request_args', $verified, PHP_INT_MAX );
			remove_filter( 'http_request_host_is_external', $external, 10 );
			/**
			 * Fires when a request gorilla_search_request_start announced has ended, however it ended (also when a
			 * callback of the start action threw).
			 *
			 * @param string $url     The request's address.
			 * @param int    $request The request's number, as gorilla_search_request_start named it.
			 */
			do_action( 'gorilla_search_request_end', $url, $request );
		}
		return $response;
	}

	/**
	 * One request.
	 *
	 * @param string            $method  HTTP method.
	 * @param string            $path    Path and query.
	 * @param array|string|null $body    Body: an array is sent as JSON.
	 * @param int|float         $timeout Seconds.
	 * @param string            $type    Content type of a string body.
	 * @param bool              $json    Whether the answer is one JSON document.
	 * @return array
	 */
	private function request( $method, $path, $body, $timeout, $type = 'application/json', $json = true ) {
		$answer = $this->ask( $method, $path, $body, $timeout, $type, $json );
		// Three failures in a row from a store on a plan queue the early status call.
		if ( $this->counts ) {
			FailureRun::record( $this->connection, $answer );
		}
		return $answer;
	}

	/**
	 * One request, as request() describes.
	 *
	 * @param string            $method  HTTP method.
	 * @param string            $path    Path.
	 * @param array|string|null $body    Body.
	 * @param int               $timeout Seconds.
	 * @param string            $type    Content type of a string body.
	 * @param bool              $json    Whether the answer is one JSON document.
	 * @return array
	 */
	private function ask( $method, $path, $body, $timeout, $type = 'application/json', $json = true ) {
		$answer = array(
			'ok'     => false,
			'status' => 0,
			'body'   => null,
			'error'  => '',
		);
		$base   = Connection::base_url( $this->connection );
		if ( null !== $this->guard && HostGuard::pinned() ) {
			$guard = $this->guard;
		} elseif ( null !== $this->guard ) {
			$guard = HostGuard::check( $base );
		} else {
			$guard = $this->cached_guard ? HostGuard::cached( $base ) : HostGuard::check( $base );
		}
		if ( ! $guard['ok'] ) {
			$answer['error'] = 'unsafe_host';
			return $answer;
		}
		$args = array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_ANSWER,
			'headers'             => array( 'X-TYPESENSE-API-KEY' => $this->key ),
		);
		if ( null !== $body ) {
			$args['body']                    = is_array( $body ) ? wp_json_encode( $body ) : (string) $body;
			$args['headers']['Content-Type'] = is_array( $body ) ? 'application/json' : $type;
		}
		$response = self::send( $base . $path, $args, $guard );
		if ( is_wp_error( $response ) ) {
			$answer['error'] = false !== stripos( $response->get_error_message(), 'timed out' ) ? 'timeout' : 'unreachable';
			return $answer;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		if ( '' !== $this->key ) {
			// A server that echoes the key back never gets it into an answer, an error or a log.
			$raw = str_replace( $this->key, '[key]', $raw );
		}
		$answer['status'] = $status;
		if ( $status >= 300 && $status < 400 ) {
			$answer['error'] = 'redirect';
			return $answer;
		}
		if ( strlen( $raw ) >= self::MAX_ANSWER ) {
			$answer['error'] = 'too_large';
			return $answer;
		}
		$codes = array(
			401 => 'unauthorized',
			403 => 'forbidden',
			404 => 'not_found',
			409 => 'conflict',
			429 => 'rate_limited',
		);
		if ( $status >= 400 ) {
			$answer['error'] = isset( $codes[ $status ] ) ? $codes[ $status ] : ( $status >= 500 ? 'server_error' : 'bad_answer' );
			$decoded         = json_decode( $raw, true );
			$answer['body']  = is_array( $decoded ) ? $decoded : null;
			return $answer;
		}
		if ( $json ) {
			$decoded = json_decode( $raw, true );
			if ( ! is_array( $decoded ) ) {
				$answer['error'] = 'bad_answer';
				return $answer;
			}
			$answer['body'] = $decoded;
		} else {
			$answer['raw'] = $raw;
		}
		$answer['ok'] = true;
		return $answer;
	}
}
