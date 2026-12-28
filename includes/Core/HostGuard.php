<?php
/**
 * File: includes/Core/HostGuard.php
 * Version: 0.1.9
 * Description: Decides whether the server may send a request to an address (the search server or the control
 *              plane), so a stored address can never make the site reach its own network: HTTPS only (plain HTTP
 *              only to this computer, on a local or development site); no user:password@ part; the name must
 *              resolve, and neither an IP literal nor any address the name resolves to may be private, loopback,
 *              link-local, carrier-grade NAT, reserved, multicast, unique-local or a cloud metadata address.
 *              Every request checks again. In Pro each request is also pinned to the address approved here (its
 *              connection pin, hooked on the action Client::send() fires; pinned() says whether it is), so a name
 *              that resolves elsewhere a moment later is never used; the free edition has no pin, and WordPress
 *              resolves the name again for the request. IPv6 must be global unicast (2000::/3), without 6to4,
 *              Teredo or NAT64 ranges, which can carry an IPv4 address inside. Where the request is pinned, the
 *              search path keeps its verdict (cached()): an approved one is made again in the background before it
 *              runs out, so a shopper's search waits for no DNS lookup, and a refused one is kept for the search
 *              breaker's window, so a name that fails costs one lookup a minute and not one per search. Where it is
 *              not (the free edition, a proxy), the search path's check uses an approved verdict for a minute
 *              (UNPINNED_FOR) and the request resolves the name itself, as WordPress does; every other request checks
 *              again. The AAAA lookup is asked only where dns_get_record() exists, silenced (a resolver's timeout
 *              is an answer, not a warning on a visitor's page), and its answer is checked.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

use GorillaSearch\Core\Search\Breaker;

defined( 'ABSPATH' ) || exit;

/**
 * Outbound address checks.
 */
final class HostGuard {

	/**
	 * Checks an address.
	 *
	 * @param mixed $url The address.
	 * @return array{ok:bool,error:string,scheme:string,host:string,port:int,loopback_dev:bool}
	 */
	public static function check( $url ) {
		return self::verdict( $url );
	}

	/** Seconds an approved verdict is used before a new one is asked for in the background. */
	const FRESH = 5 * MINUTE_IN_SECONDS;

	/** Seconds an approved verdict is kept: the time the background has to make a new one before a search must. */
	const KEPT = 15 * MINUTE_IN_SECONDS;

	/**
	 * Seconds an approved verdict serves the search path's check where requests are not pinned (pinned() false: the
	 * free edition, a proxy, no cURL): the check only, since WordPress resolves the name again for the request itself.
	 */
	const UNPINNED_FOR = MINUTE_IN_SECONDS;

	/** The background action that makes an approved verdict again (its argument: the address). */
	const REFRESH = 'gorilla_search_host_verdict';

	/** The start of the name a verdict is kept under (a transient); a hash of scheme, host and port follows. */
	const NAME = 'gorilla_search_hg_';

	/**
	 * The same verdict as check(), kept per scheme, host and port (the search path). An approved verdict is used
	 * for KEPT seconds; once it is FRESH seconds old the background is asked, once, to make it again (REFRESH, wired
	 * in Plugin::boot(); never a second action for an address while one waits), so the name is looked up there and
	 * not while a shopper waits. On read it must still name the same scheme, host and
	 * port and a public address (or loopback on a local or development site), and the request stays pinned to that
	 * address. A refused verdict is kept for the search breaker's window and then made again. Without a background
	 * queue an approved verdict is made again here after FRESH seconds. Without a pin on the request (pinned(): the
	 * free edition, a proxy, or no cURL) an approved verdict serves the check for UNPINNED_FOR seconds and is then made
	 * again here (no background lookup); the request itself resolves the name as WordPress does, as on every call.
	 *
	 * @param mixed $url The address.
	 * @return array check()'s verdict; a kept one also says when it was made (made) and whether the background was
	 *               asked for the next (asked).
	 */
	public static function cached( $url ) {
		$kept = self::kept_as( $url );
		if ( null === $kept ) {
			return self::verdict( $url );
		}
		$stored = get_transient( self::NAME . $kept['id'] );
		if ( ! self::pinned() ) {
			// The check only: a verdict made within the last minute (by either path), or a refusal in its window.
			if ( is_array( $stored ) && self::still_good( $stored, $kept['scheme'], $kept['host'], $kept['port'] ) ) {
				$age = time() - ( isset( $stored['made'] ) ? (int) $stored['made'] : 0 );
				if ( $age >= 0 && $age < self::UNPINNED_FOR ) {
					return $stored;
				}
			} elseif ( is_array( $stored ) && self::still_refused( $stored, $kept['scheme'], $kept['host'], $kept['port'] ) ) {
				return $stored;
			}
			return self::keep( $kept['id'], self::verdict( $url ), self::UNPINNED_FOR );
		}
		if ( is_array( $stored ) && self::still_good( $stored, $kept['scheme'], $kept['host'], $kept['port'] ) ) {
			$made = isset( $stored['made'] ) ? (int) $stored['made'] : 0;
			if ( time() - $made < self::FRESH || ! empty( $stored['asked'] ) ) {
				return $stored;
			}
			if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
				// Marked first, so the searches that follow ask nothing; it keeps the time it had left.
				$stored['asked'] = true;
				set_transient( self::NAME . $kept['id'], $stored, max( 1, $made + self::KEPT - time() ) );
				// One waiting action per address at most: a queue that is not running is not filled.
				if ( ! as_has_scheduled_action( self::REFRESH, array( $kept['address'] ), 'gorilla-search' ) ) {
					as_enqueue_async_action( self::REFRESH, array( $kept['address'] ), 'gorilla-search' );
				}
				return $stored;
			}
		} elseif ( is_array( $stored ) && self::still_refused( $stored, $kept['scheme'], $kept['host'], $kept['port'] ) ) {
			return $stored;
		}
		return self::keep( $kept['id'], self::verdict( $url ) );
	}

	/**
	 * Whether a request to the search server or the service is pinned to the address approved here: cURL can pin
	 * (CURLOPT_RESOLVE, and no proxy) and the connection pin is hooked on the action Client::send() fires before each request (Pro's
	 * module and Pro's uninstall part define its callback as GORILLA_SEARCH_PIN and hook it; the free edition has
	 * none, so this shared file names no Pro class). Only then may a verdict serve more than the request it was made
	 * for (cached(), Client::with_guard()).
	 *
	 * @return bool
	 */
	public static function pinned() {
		// Behind a proxy the proxy resolves the name, so the pin cannot apply and each request checks again.
		if ( ! defined( 'CURLOPT_RESOLVE' ) || defined( 'WP_PROXY_HOST' ) ) {
			return false;
		}
		// Pro hooks its pin by name and marks it here; a value defined by anything else names a callback that was never
		// hooked, so it reads as no pin (the safe side).
		$pin = defined( 'GORILLA_SEARCH_PIN' ) ? constant( 'GORILLA_SEARCH_PIN' ) : null;
		return is_array( $pin ) && false !== has_action( 'gorilla_search_request_start', $pin );
	}

	/**
	 * Makes an approved verdict again in the background (the REFRESH action), so the name is looked up here and no
	 * search waits for it. Only an address whose approved verdict is kept now is looked up. A lookup that fails
	 * changes nothing: the kept verdict, pinned to the address approved before, runs out by itself, and the search
	 * after that looks the name up.
	 *
	 * @param mixed $url The address (scheme, host and port).
	 */
	public static function refresh( $url ) {
		$kept   = self::kept_as( $url );
		$stored = null === $kept ? false : get_transient( self::NAME . $kept['id'] );
		if ( null === $kept || ! is_array( $stored ) || ! self::still_good( $stored, $kept['scheme'], $kept['host'], $kept['port'] ) ) {
			return;
		}
		$verdict = self::verdict( $kept['address'] );
		if ( ! empty( $verdict['ok'] ) ) {
			self::keep( $kept['id'], $verdict );
		}
	}

	/**
	 * Keeps a verdict under its name: an approved one for KEPT seconds, a refused one for the search breaker's
	 * window.
	 *
	 * @param string $id      The address's id (kept_as()).
	 * @param array  $verdict The verdict.
	 * @param int    $seconds Seconds an approved verdict is kept (KEPT; UNPINNED_FOR where nothing is pinned).
	 * @return array The verdict as kept.
	 */
	private static function keep( $id, array $verdict, $seconds = self::KEPT ) {
		$verdict['made']  = time();
		$verdict['asked'] = false;
		set_transient( self::NAME . $id, $verdict, ! empty( $verdict['ok'] ) ? (int) $seconds : Breaker::WINDOW );
		return $verdict;
	}

	/**
	 * What an address's verdict is kept as: its id (the end of the transient's name), the scheme, host and port it
	 * stands for, and the address written from those alone (no path, no query); null when the address has no scheme
	 * or host.
	 *
	 * @param mixed $url The address.
	 * @return array{id:string,scheme:string,host:string,port:int,address:string}|null
	 */
	private static function kept_as( $url ) {
		$parts = is_string( $url ) ? wp_parse_url( trim( $url ) ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = rtrim( strtolower( trim( (string) $parts['host'], '[]' ) ), '.' );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		return array(
			'id'      => md5( $scheme . '|' . $host . '|' . $port ),
			'scheme'  => $scheme,
			'host'    => $host,
			'port'    => $port,
			'address' => $scheme . '://' . ( false !== strpos( $host, ':' ) ? '[' . $host . ']' : $host ) . ':' . $port,
		);
	}

	/**
	 * Whether a kept verdict is a refusal of this address (the transient's own time limit ends it).
	 *
	 * @param array  $stored The kept verdict.
	 * @param string $scheme Scheme.
	 * @param string $host   Host.
	 * @param int    $port   Port.
	 * @return bool
	 */
	private static function still_refused( array $stored, $scheme, $host, $port ) {
		if ( ! empty( $stored['ok'] ) || ! isset( $stored['scheme'], $stored['host'], $stored['port'], $stored['error'] ) || ! is_string( $stored['error'] ) || '' === $stored['error'] ) {
			return false;
		}
		return $scheme === $stored['scheme'] && $host === $stored['host'] && (int) $port === (int) $stored['port'];
	}

	/**
	 * Whether a kept verdict may be trusted for this address.
	 *
	 * @param array  $stored The kept verdict.
	 * @param string $scheme Scheme.
	 * @param string $host   Host.
	 * @param int    $port   Port.
	 * @return bool
	 */
	private static function still_good( array $stored, $scheme, $host, $port ) {
		if ( empty( $stored['ok'] ) || ! isset( $stored['scheme'], $stored['host'], $stored['port'], $stored['address'] ) ) {
			return false;
		}
		if ( $scheme !== $stored['scheme'] || $host !== $stored['host'] || (int) $port !== (int) $stored['port'] ) {
			return false;
		}
		if ( ! empty( $stored['loopback_dev'] ) ) {
			// This computer, allowed only on a local or development site (a loopback verdict names no address).
			return in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) && in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
		}
		return '' !== (string) $stored['address'] && self::is_public( (string) $stored['address'] );
	}

	/**
	 * The check itself.
	 *
	 * @param mixed $url The address.
	 * @return array
	 */
	private static function verdict( $url ) {
		$result = array(
			'ok'           => false,
			'error'        => 'bad_url',
			'scheme'       => '',
			'host'         => '',
			'port'         => 0,
			'loopback_dev' => false,
			'address'      => '',
		);
		$parts  = is_string( $url ) ? wp_parse_url( trim( $url ) ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $result;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = rtrim( strtolower( trim( $parts['host'], '[]' ) ), '.' );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		$result['scheme'] = $scheme;
		$result['host']   = $host;
		$result['port']   = $port;

		if ( ! in_array( $scheme, array( 'https', 'http' ), true ) || $port < 1 ) {
			return $result;
		}

		$loopback = in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
		$dev      = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		if ( $loopback && $dev ) {
			$result['ok']           = true;
			$result['error']        = '';
			$result['loopback_dev'] = true;
			return $result;
		}
		if ( 'https' !== $scheme ) {
			$result['error'] = 'not_https';
			return $result;
		}

		$addresses = self::resolve( $host );
		if ( ! $addresses ) {
			$result['error'] = 'unresolvable';
			return $result;
		}
		foreach ( $addresses as $address ) {
			if ( ! self::is_public( $address ) ) {
				$result['error'] = 'private_address';
				return $result;
			}
		}
		$result['ok']      = true;
		$result['error']   = '';
		$result['address'] = $addresses[0]; // The address the request is pinned to where a pin is hooked (pinned()).
		return $result;
	}

	/**
	 * The addresses a host stands for: itself when it is an IP literal, else its A and AAAA records.
	 *
	 * @param string $host Host name or IP.
	 * @return string[]
	 */
	private static function resolve( $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}
		$answer = apply_filters( 'gorilla_search_pre_resolve_host', null, $host );
		if ( is_array( $answer ) ) {
			return array_values( array_filter( array_map( 'strval', $answer ) ) );
		}
		$addresses = array();
		$v4        = gethostbynamel( $host );
		if ( is_array( $v4 ) ) {
			$addresses = $v4;
		}
		if ( function_exists( 'dns_get_record' ) ) {
			$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is an answer, not an error.
			if ( is_array( $v6 ) ) {
				foreach ( $v6 as $record ) {
					if ( ! empty( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
						$addresses[] = $record['ipv6'];
					}
				}
			}
		}
		return $addresses;
	}

	/**
	 * Whether an address is on the public internet.
	 *
	 * @param string $ip IPv4 or IPv6.
	 * @return bool
	 */
	public static function is_public( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		if ( false !== strpos( $ip, ':' ) && ! self::in_range( $ip, '2000::/3' ) ) {
			// IPv6: only global unicast is public.
			return false;
		}
		$blocked = array(
			'0.0.0.0/8',
			'100.64.0.0/10',
			'127.0.0.0/8',
			'169.254.0.0/16',
			'192.0.0.0/24',
			'192.0.2.0/24',
			'198.18.0.0/15',
			'198.51.100.0/24',
			'203.0.113.0/24',
			'224.0.0.0/4',
			'240.0.0.0/4',
			'::/128',
			'::1/128',
			'::ffff:0:0/96',
			'64:ff9b::/96',
			'fc00::/7',
			'fe80::/10',
			'ff00::/8',
			'2001:db8::/32',
			'2001::/32',
			'2002::/16',
			'64:ff9b:1::/48',
			'100::/64',
		);
		foreach ( $blocked as $range ) {
			if ( self::in_range( $ip, $range ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether an IP lies in a CIDR range of the same family.
	 *
	 * @param string $ip    Address.
	 * @param string $range CIDR.
	 * @return bool
	 */
	private static function in_range( $ip, $range ) {
		list( $net, $bits ) = explode( '/', $range );
		$ip_bin             = inet_pton( $ip );
		$net_bin            = inet_pton( $net );
		if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
		return ( $ip_bin[ $bytes ] & $mask ) === ( $net_bin[ $bytes ] & $mask );
	}
}
