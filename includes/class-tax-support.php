<?php
/**
 * The plugin's own small helpers: settings, log, pacing of outside calls,
 * a private folder for files, and the keys that sign tax data.
 *
 * The plugin stands alone (a free plugin for any WooCommerce store): it
 * loads no shared library, so everything it needs from one is here.
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings, kept in wp_options under the mannmade_sales_tax_ prefix.
 */
class MannMade_Tax_Options { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	/** Large or rarely read settings: not loaded on every request. */
	const NOT_AUTOLOADED = array(
		'mannmade_sales_tax_nexus_snapshot',
		'mannmade_sales_tax_rate_ids',
		'mannmade_sales_tax_import_limits',
		'mannmade_sales_tax_exchange_rates',
		'mannmade_sales_tax_sync_status',
		'mannmade_sales_tax_import_queue',
		'mannmade_sales_tax_gaps',
		MannMade_Tax_Log::KEY,
	);

	/** A setting's value, or $default when it was never saved. */
	public static function get( string $key, $default = false ) {
		return get_option( $key, $default );
	}

	/** Saves a setting. */
	public static function set( string $key, $value ): bool {
		update_option( $key, $value, ! in_array( $key, self::NOT_AUTOLOADED, true ) );
		return true;
	}

	/** Forgets what this request has read, so the next get() reads the database (a long worker process sees other processes' writes). */
	public static function clear_cache(): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		foreach ( self::NOT_AUTOLOADED as $key ) {
			wp_cache_delete( $key, 'options' );
		}
	}
}

/**
 * The plugin's log: WooCommerce's log (source "mannmade-sales-tax", under
 * WooCommerce → Status → Logs) and the latest lines for the Logs tab.
 */
class MannMade_Tax_Log { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const KEY    = 'mannmade_sales_tax_log';
	const SOURCE = 'mannmade-sales-tax';
	const KEEP   = 300;

	/** Logs an event. */
	public static function info( string $message, array $context = array() ): void {
		self::add( 'info', $message, $context );
	}

	/** Logs something that went wrong but was handled. */
	public static function warn( string $message, array $context = array() ): void {
		self::add( 'warning', $message, $context );
	}

	/** Logs a failure. */
	public static function error( string $message, array $context = array() ): void {
		self::add( 'error', $message, $context );
	}

	/** Logs a change a person made (who, what, which record). */
	public static function record( string $action, array $context = array() ): void {
		self::add( 'info', 'Change: ' . $action, $context + array( 'user' => get_current_user_id() ) );
	}

	/** @return array<int,array{t:int,l:string,m:string,c:array}> Newest first. */
	public static function recent(): array {
		return array_values( array_filter( (array) get_option( self::KEY, array() ), 'is_array' ) );
	}

	/** One line to WooCommerce's log and to the kept list. */
	private static function add( string $level, string $message, array $context ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message . ( $context ? ' ' . wp_json_encode( $context ) : '' ), array( 'source' => self::SOURCE ) );
		}
		$log = self::recent();
		array_unshift( $log, array( 't' => time(), 'l' => $level, 'm' => $message, 'c' => $context ) );
		update_option( self::KEY, array_slice( $log, 0, self::KEEP ), false );
	}
}

/**
 * Paces calls to an outside service: a minimum gap between calls, and a
 * longer one after the service asked us to slow down (HTTP 429).
 */
class MannMade_Tax_Throttle { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const BACKOFF_MS     = 5000;
	const MAX_BACKOFF_MS = 300000;

	/** Waits until $api may be called again, then notes the call. */
	public static function throttle( string $api, array $opts = array() ): void {
		$gap     = (int) ( $opts['min_gap_ms'] ?? 0 ) + (int) get_transient( self::key( 'pen', $api ) );
		$last    = (int) get_transient( self::key( 'last', $api ) );
		$elapsed = $last > 0 ? self::now_ms() - $last : PHP_INT_MAX;
		if ( $elapsed < $gap ) {
			usleep( min( $gap - $elapsed, 30000 ) * 1000 ); // audit-ok: at most 30 ms, only between calls to one outside service
		}
		set_transient( self::key( 'last', $api ), self::now_ms(), HOUR_IN_SECONDS );
	}

	/** Lengthens the gap after a 429: the Retry-After time when the service gave one, else doubling. */
	public static function penalize( string $api, int $retry_after_s = 0 ): void {
		$now = (int) get_transient( self::key( 'pen', $api ) );
		$ms  = $retry_after_s > 0 ? $retry_after_s * 1100 : ( $now > 0 ? min( $now * 2, self::MAX_BACKOFF_MS ) : self::BACKOFF_MS );
		set_transient( self::key( 'pen', $api ), $ms, max( (int) ceil( $ms / 1000 ) + 60, HOUR_IN_SECONDS ) );
	}

	/** Transient name for one service's last call or penalty. */
	private static function key( string $kind, string $api ): string {
		return 'mannmade_sales_tax_throttle_' . $kind . '_' . md5( $api );
	}

	/** Now in milliseconds. */
	private static function now_ms(): int {
		return (int) round( microtime( true ) * 1000 );
	}
}

/**
 * A private folder for tax data and certificate copies: inside uploads,
 * under a random name nobody can guess, with a deny rule for Apache and an
 * empty index.
 */
class MannMade_Tax_Files { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	/** Absolute path of a named folder, with a trailing slash; '' when uploads can't be written. */
	public static function private_dir( string $name ): string {
		static $resolved = array();
		if ( isset( $resolved[ $name ] ) ) {
			return $resolved[ $name ];
		}
		$root = self::root();
		if ( $root === '' ) {
			return '';
		}
		$dir = $root . $name . '/';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::guard( $dir );
		return $resolved[ $name ] = $dir;
	}

	/** uploads/mannmade-sales-tax-<random>/, created on first use. */
	private static function root(): string {
		$uploads = wp_upload_dir( null, false );
		$base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : WP_CONTENT_DIR . '/uploads';
		$found   = glob( $base . '/mannmade-sales-tax-*', GLOB_ONLYDIR ) ?: array();
		if ( ! $found ) {
			if ( ! wp_mkdir_p( $base ) || ! wp_is_writable( $base ) ) {
				return '';
			}
			$new = $base . '/mannmade-sales-tax-' . bin2hex( random_bytes( 16 ) );
			if ( ! wp_mkdir_p( $new ) ) {
				return '';
			}
			$found = glob( $base . '/mannmade-sales-tax-*', GLOB_ONLYDIR ) ?: array( $new );
		}
		sort( $found );
		$root = trailingslashit( $found[0] );
		self::guard( $root );
		return $root;
	}

	/** An empty index.php and Apache's deny rule in $dir, once. */
	private static function guard( string $dir ): void {
		if ( ! file_exists( $dir . 'index.php' ) ) {
			@file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- a guard file; failure only loses belt and braces.
		}
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			@file_put_contents( $dir . '.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- as above.
		}
	}
}

/**
 * The public keys tax data packages are signed with (Ed25519, base64, by key id).
 * A package signed by any other key is refused.
 */
class MannMade_Tax_Keys { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	/** @return array<string,string> */
	public static function public_keys(): array {
		return array(
			'9bcbdaa4' => 'LKEvQIJhVaW9ljc8XAcuFFo/mt7Yzwqqq/P6jriegvc=',
		);
	}
}
