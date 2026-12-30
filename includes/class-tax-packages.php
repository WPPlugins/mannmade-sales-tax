<?php
/**
 * Keeps the local rate store current: a daily sync asks the tax server which
 * package versions exist, downloads newer ones, verifies their signatures
 * and imports them in Action Scheduler steps (guardrails 2, 5, 6).
 *
 * - Never on the checkout path. Only the daily job and the admin's
 *   "Sync now" button come here.
 * - A failed download or a bad signature leaves the last good data in
 *   place. No license or account is needed: the data is free. Calculation never stops because of this class.
 * - When the tax server lives on this same site (mannmade.us), packages are
 *   read in-process: a site calling its own REST API is how the 2026-09-23
 *   self-request outage happened.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Package;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own package tables and MySQL locks, which no WordPress API offers.

class MannMade_Tax_Packages { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const SLUG          = 'mannmade-sales-tax';
	const HOOK_SYNC     = 'mannmade_sales_tax_sync';
	const HOOK_IMPORT   = 'mannmade_sales_tax_import';
	const GROUP         = 'mannmade-sales-tax';
	const STATUS_KEY    = 'mannmade_sales_tax_sync_status';
	const GAPS_KEY      = 'mannmade_sales_tax_gaps';
	const QUEUE_KEY     = 'mannmade_sales_tax_import_queue';
	const SERVER_KEY    = 'mannmade_sales_tax_server';
	/** True once the merchant has turned on tax data downloads (allowed()). */
	const ALLOWED_KEY   = 'mannmade_sales_tax_downloads_allowed';
	const DEFAULT_SERVER = 'https://mannmade.us';
	const STEP_SECONDS  = 20;
	const BATCH_ROWS    = 500;
	const MAX_ATTEMPTS  = 12;
	const API           = 'mannmade-tax';

	/** Tables only the global package writes (every other table is per package). */
	const GLOBAL_TABLES = array( 'codes', 'nexus_rules', 'schemes' );

	/** Hooks the sync and import steps, and the daily schedule once Action Scheduler is up. */
	public static function init(): void {
		add_action( self::HOOK_SYNC, array( __CLASS__, 'sync' ) );
		add_action( self::HOOK_IMPORT, array( __CLASS__, 'import_step' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_schedule' ) );
	}

	/**
	 * Whether this site may contact the tax data server: only once the merchant has turned
	 * downloads on. Nothing is scheduled or sent before that (api() refuses). The site that
	 * hosts the server reads its own packages, so there is nothing to allow.
	 */
	public static function allowed(): bool {
		return self::is_self_hosted() || (bool) MannMade_Tax_Options::get( self::ALLOWED_KEY, false );
	}

	/** Turns tax data downloads on (a first sync is queued) or off (the daily sync stops; data already here stays in use). */
	public static function allow( bool $on ): void {
		MannMade_Tax_Options::set( self::ALLOWED_KEY, $on );
		MannMade_Tax_Log::record( $on ? 'tax_downloads.on' : 'tax_downloads.off' );
		if ( $on ) {
			self::ensure_schedule();
			self::queue_sync();
		} elseif ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_SYNC );
		}
	}

	/** Schedules the daily sync at this site's own time of day, if downloads are on and it isn't scheduled yet. */
	public static function ensure_schedule(): void {
		if ( self::allowed() && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK_SYNC, array(), self::GROUP ) ) {
			// Spread sites across the day so mannmade.us never sees them all at once.
			$offset = hexdec( substr( md5( get_site_url() ), 0, 4 ) ) % DAY_IN_SECONDS;
			$first  = strtotime( 'today midnight' ) + $offset;
			if ( $first <= time() ) {
				$first += DAY_IN_SECONDS; // already past today: start at tomorrow's slot, not now
			}
			as_schedule_recurring_action( $first, DAY_IN_SECONDS, self::HOOK_SYNC, array(), self::GROUP );
		}
	}

	/** Packages this site needs: the tax-code tree plus its home place's and the ones the merchant added (US-WI, DE …). */
	public static function wanted(): array {
		return array_merge( array( 'global' ), MannMade_Tax_Places::package_names() );
	}

	/** The private folder downloaded packages are saved in. */
	public static function dir(): string {
		return MannMade_Tax_Files::private_dir( 'sales-tax' );
	}

	/** The last sync's result: checked_at, result, message and what was queued. */
	public static function status(): array {
		return (array) MannMade_Tax_Options::get( self::STATUS_KEY, array() );
	}

	/**
	 * Daily job and "Sync now". Fetches the manifest list, downloads and
	 * verifies anything newer, and queues the imports.
	 */
	public static function sync(): array {
		$status = array( 'checked_at' => gmdate( 'c' ), 'result' => 'ok', 'message' => '', 'queued' => array() );

		try {
			// A background worker may have read the settings before the merchant added a place.
			MannMade_Tax_Options::clear_cache();
			$active  = MannMade_Tax_Store::active_versions();
			$queue   = (array) MannMade_Tax_Options::get( self::QUEUE_KEY, array() );
			$new     = array();
			$listing = self::source_list( self::wanted() );
			foreach ( $listing as $pkg ) {
				$name = (string) $pkg['name'];
				$key  = $name === 'global' ? MannMade_Tax_Store::GLOBAL_KEY : $name;
				if ( ( $active[ $key ] ?? '' ) === $pkg['version'] || ( $queue[ $name ]['version'] ?? '' ) === $pkg['version'] ) {
					continue;
				}
				$path     = self::dir() . sanitize_file_name( (string) $pkg['version'] ) . '.ndjson.gz';
				$payload  = self::source_payload( $name, (string) $pkg['version'] );
				$manifest = Package::verify( (string) $pkg['manifest'], (string) $pkg['sig'], $payload, MannMade_Tax_Keys::public_keys() );
				if ( $manifest['name'] !== $name || $manifest['version'] !== $pkg['version'] ) {
					throw new \RuntimeException( "manifest for $name does not match the listing" );
				}
				self::write_atomic( $path, $payload );
				$new[ $name ]       = array( 'version' => $manifest['version'], 'path' => $path, 'offset' => 0, 'attempts' => 0 );
				$status['queued'][] = $name . ' ' . $manifest['version'];
			}
			// The downloads took a while: an import step or the merchant may have changed the queue meanwhile.
			if ( self::change_queue( static function ( array $now ) use ( $new ): array {
				foreach ( $new as $name => $job ) {
					if ( ( $now[ $name ]['version'] ?? '' ) !== $job['version'] ) {
						$now[ $name ] = $job;
					}
				}
				return $now;
			} ) ) {
				self::enqueue_import();
			}
			MannMade_Tax_Import_Limits::sync_rates();
			$status['message'] = $status['queued'] ? 'Queued ' . implode( ', ', $status['queued'] ) . '.' : 'Tax data is up to date.';
		} catch ( \Throwable $e ) {
			$status['result']  = 'error';
			$status['message'] = $e->getMessage();
			MannMade_Tax_Log::error( 'Sales tax sync failed: ' . $e->getMessage() );
		}
		return self::save_status( $status );
	}

	/**
	 * One time-boxed import step for the first queued package. Reschedules
	 * itself until the package is fully loaded, then switches readers to it.
	 *
	 * A step takes up to STEP_SECONDS, and a sync or the merchant can change
	 * the queue while it runs: it writes back only its own entry, and only
	 * while that entry is still the job it took.
	 *
	 * @return bool False when another process is importing.
	 */
	public static function import_step(): bool {
		global $wpdb;
		$lock = self::lock_name( 'import' );
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== 1 ) {
			return false;
		}
		try {
			MannMade_Tax_Options::clear_cache(); // one worker process runs many steps
			$queue = (array) MannMade_Tax_Options::get( self::QUEUE_KEY, array() );
			$name  = array_key_first( $queue );
			if ( $name !== null ) {
				self::run_job( $name, $queue[ $name ] );
			}
		} catch ( \Throwable $e ) {
			MannMade_Tax_Log::error( 'Sales tax import step failed: ' . $e->getMessage() );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( MannMade_Tax_Options::get( self::QUEUE_KEY, array() ) ) {
			self::enqueue_import();
		}
		return true;
	}

	/** import_step()'s work on one queue entry. */
	private static function run_job( string $name, array $job ): void {
		if ( ! empty( $job['purge'] ) ) {
			// Old rows left by activate()/drop_state(): delete in time-boxed steps.
			if ( self::delete_version( $name, $job['version'], '!=', microtime( true ) ) ) {
				self::save_job( $name, $job, null );
			}
			return;
		}
		if ( ++$job['attempts'] > self::MAX_ATTEMPTS ) {
			self::save_job( $name, $job, null );
			MannMade_Tax_Log::error( "Gave up importing sales tax package $name {$job['version']} after " . self::MAX_ATTEMPTS . ' steps without progress; the previous data stays active.' );
			return;
		}
		// Saved before loading so a step that throws still counts.
		self::save_job( $name, $job, $job );
		$from     = (int) $job['offset'];
		$cleaning = $from === 0 && empty( $job['cleared'] );
		if ( self::load( $name, $job ) ) {
			self::save_job( $name, $job, self::purge_job( $job['version'] ), static function () use ( $name, $job ) {
				self::activate( $name, $job );
			} );
			return;
		}
		// Only steps that make no headway count toward MAX_ATTEMPTS; a
		// leftover cleanup that ran out of time still deleted rows.
		if ( (int) $job['offset'] > $from || $cleaning ) {
			$job['attempts'] = 0;
		}
		self::save_job( $name, $job, $job );
	}

	/**
	 * Replaces a package's queue entry ($next; null removes it), if it is
	 * still the job $taken: a newer version, or the merchant dropping the
	 * place, has replaced it otherwise, and stands. $then runs with it.
	 */
	private static function save_job( string $name, array $taken, ?array $next, ?callable $then = null ): void {
		self::change_queue( static function ( array $queue ) use ( $name, $taken, $next, $then ): array {
			$now = $queue[ $name ] ?? null;
			if ( ! $now || $now['version'] !== $taken['version'] || empty( $now['purge'] ) !== empty( $taken['purge'] ) ) {
				return $queue;
			}
			if ( $then ) {
				$then();
			}
			if ( $next ) {
				$queue[ $name ] = $next;
			} else {
				unset( $queue[ $name ] );
			}
			return $queue;
		} );
	}

	/**
	 * Changes the import queue with nobody else changing it, from what is
	 * stored now rather than what this request read earlier.
	 *
	 * @param callable(array):array $change
	 * @return array The queue as saved.
	 */
	private static function change_queue( callable $change ): array {
		global $wpdb;
		$lock = self::lock_name( 'queue' );
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock ) ) !== 1 ) {
			MannMade_Tax_Log::warn( 'The sales tax import queue was changed without its lock, which another process held for 15 seconds.' );
		}
		try {
			MannMade_Tax_Options::clear_cache();
			$queue = $change( (array) MannMade_Tax_Options::get( self::QUEUE_KEY, array() ) );
			MannMade_Tax_Options::set( self::QUEUE_KEY, $queue );
			return $queue;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** A MySQL lock's name for this site: lock names are shared by every database on the server. */
	private static function lock_name( string $what ): string {
		return "mannmade_tax_{$what}_" . md5( DB_NAME . MannMade_Tax_Install::table( '' ) );
	}

	/**
	 * Streams rows from $job['offset'] onward into the tables until the file
	 * ends (true) or the step's time budget runs out (false, offset saved).
	 */
	private static function load( string $name, array &$job ): bool {
		global $wpdb;
		$state   = $name === 'global' ? '' : $name;
		$started = microtime( true );
		if ( (int) $job['offset'] === 0 && empty( $job['cleared'] ) ) {
			// Leftovers from an interrupted run; a large remainder takes more than one step.
			if ( ! self::delete_version( $name, $job['version'], '=', $started ) ) {
				return false;
			}
			$job['cleared'] = true;
		}

		$buffers = array();
		$line    = 0;
		foreach ( Package::stream( $job['path'] ) as list( $section, $row ) ) {
			if ( $section === 'header' ) {
				if ( $name === 'global' && $job['offset'] === 0 ) {
					$job['default'] = (string) ( $row['default'] ?? '' );
				}
				$job['gaps']     = array_map( 'strval', (array) ( $row['gaps'] ?? array() ) );
				$job['taxed_as'] = array_map( 'strval', (array) ( $row['taxed_as'] ?? array() ) );
				$job['limits']   = (array) ( $row['import_limits'] ?? array() );
				$job['only']     = (string) ( $row['scheme_only'] ?? '' );
				continue;
			}
			if ( $line++ < $job['offset'] ) {
				continue;
			}
			$table = MannMade_Tax_Install::SECTION_TABLES[ $section ] ?? null;
			if ( $table === null ) {
				continue; // a newer format's section this version doesn't use
			}
			$buffers[ $table ][] = self::to_columns( $section, $row );
			if ( count( $buffers[ $table ] ) >= self::BATCH_ROWS ) {
				self::flush( $table, self::table_key( $table, $state ), $job['version'], $buffers[ $table ] );
				$buffers[ $table ] = array();
			}
			if ( $line % self::BATCH_ROWS === 0 && microtime( true ) - $started > self::STEP_SECONDS ) {
				foreach ( $buffers as $t => $rows ) {
					self::flush( $t, self::table_key( $t, $state ), $job['version'], $rows );
				}
				$job['offset'] = $line;
				return false;
			}
		}
		foreach ( $buffers as $t => $rows ) {
			self::flush( $t, self::table_key( $t, $state ), $job['version'], $rows );
		}
		$job['offset'] = $line;
		if ( $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( $wpdb->last_error );
		}
		return true;
	}

	/** A package's key in one table: the bare US state in the US-only tables, else the package name. */
	private static function table_key( string $table, string $name ): string {
		return isset( MannMade_Tax_Install::US_ONLY_TABLES[ $table ] ) ? MannMade_Tax_Store::us_state( $name ) : $name;
	}

	/** Positional package row → column => value for its table. */
	private static function to_columns( string $section, array $r ): array {
		$d = static function ( $v ) {
			return $v === '' || $v === null ? null : (string) $v;
		};
		switch ( $section ) {
			case 'sets':
				return array( 'idx' => (int) $r[0], 'ids' => implode( ',', $r[1] ) );
			case 'jurisdictions':
				return array( 'id' => $r[0], 'type' => $r[1], 'code' => $r[2], 'name' => $r[3], 'coverage' => $r[4], 'region' => (string) ( $r[5] ?? '' ) );
			case 'regions':
				return array( 'subdivision' => $r[0], 'postcode' => $r[1], 'set_idx' => (int) $r[2], 'date_from' => $d( $r[3] ), 'date_to' => $d( $r[4] ) );
			case 'schemes':
				return array( 'scheme' => $r[0], 'regions' => implode( ',', (array) $r[1] ), 'supply' => implode( ',', (array) $r[2] ), 'name' => (string) ( $r[3] ?? '' ), 'seller' => (string) ( $r[4] ?? '' ) );
			case 'rates':
				return array( 'jurisdiction_id' => $r[0], 'rate' => (string) $r[1], 'remote_rate' => isset( $r[4] ) ? (string) $r[4] : null, 'date_from' => $d( $r[2] ), 'date_to' => $d( $r[3] ) );
			case 'zip5':
				return array( 'zip5' => $r[0], 'set_idx' => (int) $r[1], 'weight' => (int) $r[2], 'date_from' => $d( $r[3] ), 'date_to' => $d( $r[4] ) );
			case 'zip4':
				return array( 'zip5' => $r[0], 'lo' => $r[1], 'hi' => $r[2], 'set_idx' => (int) $r[3], 'date_from' => $d( $r[4] ), 'date_to' => $d( $r[5] ) );
			case 'address':
				return array( 'zip5' => $r[0], 'predir' => $r[1], 'name' => $r[2], 'suffix' => $r[3], 'postdir' => $r[4], 'lo' => (int) $r[5], 'hi' => (int) $r[6], 'parity' => $r[7], 'set_idx' => (int) $r[8], 'date_from' => $d( $r[9] ), 'date_to' => $d( $r[10] ), 'prefix' => (string) ( $r[11] ?? '' ) );
			case 'taxability':
				return array( 'code' => $r[0], 'applies' => $r[1], 'jurisdiction_id' => $r[2], 'treatment' => $r[3], 'rate' => $r[4] === null ? null : (string) $r[4], 'date_from' => $d( $r[5] ), 'date_to' => $d( $r[6] ), 'source' => (string) $r[7], 'price' => isset( $r[8] ) ? (string) $r[8] : null, 'who' => (string) ( $r[9] ?? '' ) );
			case 'rules':
				return array( 'intrastate_sourcing' => $r[0], 'shipping' => $r[1], 'handling' => $r[2], 'rounding' => $r[3], 'state_jurisdiction' => $r[4], 'date_from' => $d( $r[5] ), 'date_to' => $d( $r[6] ), 'source' => (string) $r[7], 'rounding_method' => (string) ( $r[8] ?? 'sst' ), 'decimals' => (int) ( $r[9] ?? 2 ), 'b2b' => (string) ( $r[10] ?? 'charge' ), 'single_article_cap' => isset( $r[11] ) ? (string) $r[11] : null, 'single_article_to' => isset( $r[12] ) ? (string) $r[12] : null, 'single_article_jurisdiction' => (string) ( $r[13] ?? '' ) );
			case 'caps':
				return array( 'jurisdiction_id' => $r[0], 'basis' => $r[1], 'amount' => (string) $r[2], 'date_from' => $d( $r[3] ), 'date_to' => $d( $r[4] ) );
			case 'nexus':
				return array( 'state' => $r[0], 'sales' => $r[1] === null ? null : (string) $r[1], 'transactions' => $r[2] === null ? null : (int) $r[2], 'combine' => $r[3] === 'and' ? 'and' : 'or', 'period' => $r[4], 'incl_marketplace' => (int) $r[5], 'incl_exempt' => (int) $r[6], 'date_from' => $d( $r[7] ), 'date_to' => $d( $r[8] ), 'source' => (string) $r[9] );
			case 'codes':
				return array( 'code' => $r[0], 'parent' => $r[1], 'name' => $r[2], 'avalara' => (string) $r[3], 'taxjar' => (string) $r[4], 'stripe' => (string) $r[5] );
		}
		return array();
	}

	/** One multi-row INSERT per batch (no query per row). */
	private static function flush( string $table, string $state, string $ver, array $rows ): void {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}
		// A row may name its own state (the global package's nexus rows).
		$base   = array( 'state' => $state, 'ver' => $ver );
		$cols   = array_keys( array_merge( $base, $rows[0] ) );
		$values = array();
		$args   = array();
		foreach ( $rows as $row ) {
			$ph = array();
			foreach ( array_merge( $base, $row ) as $v ) {
				if ( $v === null ) {
					$ph[] = 'NULL';
				} else {
					$ph[]   = is_int( $v ) ? '%d' : '%s';
					$args[] = $v;
				}
			}
			$values[] = '(' . implode( ',', $ph ) . ')';
		}
		$sql = 'INSERT INTO ' . MannMade_Tax_Install::table( $table ) . ' (`' . implode( '`,`', $cols ) . '`) VALUES ' . implode( ',', $values );
		$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from MannMade_Tax_Install::table(), columns are fixed names, values are placeholders.
		if ( $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( "insert into $table failed: " . $wpdb->last_error );
		}
	}

	/**
	 * What a loaded package says it doesn't cover, in plain words from its
	 * signed header (a state's or country's unmodeled rates and exemptions).
	 *
	 * @return string[]
	 */
	public static function gaps( string $name ): array {
		return (array) ( ( (array) MannMade_Tax_Options::get( self::GAPS_KEY, array() ) )[ $name ] ?? array() );
	}

	/** Keeps what a package's header says about it ($key: the gaps, the one scheme it serves) by package; an empty value removes its entry. */
	private static function set_note( string $key, string $name, $value ): void {
		$all = (array) MannMade_Tax_Options::get( $key, array() );
		if ( $value ) {
			$all[ $name ] = $value;
		} else {
			unset( $all[ $name ] );
		}
		MannMade_Tax_Options::set( $key, $all );
	}

	/** Switch readers to the new version in one write; import_step() then drops the superseded version's rows. */
	private static function activate( string $name, array $job ): void {
		$version = $job['version'];
		$key     = $name === 'global' ? MannMade_Tax_Store::GLOBAL_KEY : $name;
		$active  = MannMade_Tax_Store::active_versions();
		if ( $name === 'global' && ! empty( $job['default'] ) ) {
			MannMade_Tax_Options::set( 'mannmade_sales_tax_default_code', $job['default'] );
		}
		if ( $name === 'global' ) {
			MannMade_Tax_Options::set( MannMade_Tax_Store::TAXED_AS, (array) ( $job['taxed_as'] ?? array() ) );
			MannMade_Tax_Options::set( MannMade_Tax_Import_Limits::LIMITS_KEY, (array) ( $job['limits'] ?? array() ) );
		}
		$active[ $key ] = $version;
		MannMade_Tax_Options::set( MannMade_Tax_Store::ACTIVE_KEY, $active );
		self::set_note( self::GAPS_KEY, $name, (array) ( $job['gaps'] ?? array() ) );
		self::set_note( MannMade_Tax_Store::SCHEME_ONLY, $name, (string) ( $job['only'] ?? '' ) );
		self::prune_files( $name, $version );
		MannMade_Tax_Log::info( "Sales tax package $name $version is now active." );
		do_action( 'mannmade_sales_tax_package_activated', $name, $version ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- prefixed mannmade_sales_tax_, the plugin's slug.
	}

	/**
	 * Deletes a package's rows whose version is (=) or is not (!=) $ver.
	 * Stops once the step that began at $started has used its time budget:
	 * true when every row is gone, false when a later step must continue.
	 */
	private static function delete_version( string $name, string $ver, string $op, float $started ): bool {
		global $wpdb;
		$op     = $op === '=' ? '=' : '!=';
		$global = $name === 'global';
		foreach ( $global ? self::GLOBAL_TABLES : array_diff( array_unique( MannMade_Tax_Install::SECTION_TABLES ), self::GLOBAL_TABLES ) as $table ) {
			$where = $global ? "ver $op %s" : "state = %s AND ver $op %s";
			$args  = $global ? array( $ver ) : array( self::table_key( $table, $name ), $ver );
			do {
				if ( microtime( true ) - $started > self::STEP_SECONDS ) {
					return false;
				}
				// audit-ok: chunked 5000-row DELETE per fixed package table, time-boxed per Action Scheduler step
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . MannMade_Tax_Install::table( $table ) . " WHERE $where LIMIT 5000", $args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names come from MannMade_Tax_Install::table() (fixed names); $where is fixed text with %s placeholders and a whitelisted operator; values are placeholders.
			} while ( $deleted === 5000 );
		}
		return true;
	}

	/** Queue entry that has import_step() delete a package's rows other than $version. */
	private static function purge_job( string $version ): array {
		return array( 'version' => $version, 'path' => '', 'offset' => 0, 'attempts' => 0, 'purge' => true );
	}

	/** Keeps the active package file (for a re-import) and nothing older. */
	private static function prune_files( string $name, string $version ): void {
		// Versions start with the package name, a US state's with the bare state (US-WI: WI-2026Q4…).
		$keep = sanitize_file_name( $version ) . '.ndjson.gz';
		foreach ( (array) glob( self::dir() . sanitize_file_name( MannMade_Tax_Store::us_state( $name ) ) . '-*.ndjson.gz' ) as $file ) {
			if ( basename( $file ) !== $keep ) {
				wp_delete_file( $file ); // best-effort cleanup
			}
		}
	}

	/** Forgets one place's data, e.g. after the merchant removes it. */
	public static function drop_state( string $state ): void {
		// The rows go in background steps (readers stop seeing them here); the
		// purge also takes the place of any import still queued for the state.
		self::change_queue( static function ( array $queue ) use ( $state ): array {
			$active = MannMade_Tax_Store::active_versions();
			unset( $active[ $state ] );
			MannMade_Tax_Options::set( MannMade_Tax_Store::ACTIVE_KEY, $active );
			self::set_note( self::GAPS_KEY, $state, array() );
			self::set_note( MannMade_Tax_Store::SCHEME_ONLY, $state, '' );
			$queue[ $state ] = self::purge_job( '' );
			return $queue;
		} );
		self::enqueue_import();
		self::prune_files( $state, '' );
	}

	/** Queues a sync in the background (downloads turned on, a place added, and "Sync now"). */
	public static function queue_sync(): void {
		if ( self::allowed() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_SYNC, array(), self::GROUP );
		}
	}

	/** Queues an import step unless one is already waiting. The step running now doesn't count: it is the one that queues the next. */
	private static function enqueue_import(): void {
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_get_scheduled_actions( array( 'hook' => self::HOOK_IMPORT, 'group' => self::GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ), 'ids' ) ) {
			as_enqueue_async_action( self::HOOK_IMPORT, array(), self::GROUP );
		}
	}

	/* ── Where packages come from ────────────────────────────────────────── */

	/** True when this site hosts the tax server itself (mannmade.us). */
	public static function is_self_hosted(): bool {
		return class_exists( 'MMI_Taxsrv_Packages' );
	}

	/** The tax server's base URL (setting, default https://mannmade.us), without a trailing slash. */
	public static function server(): string {
		return untrailingslashit( (string) MannMade_Tax_Options::get( self::SERVER_KEY, self::DEFAULT_SERVER ) );
	}

	/** @return array<int,array{name:string,version:string,manifest:string,sig:string}> */
	private static function source_list( array $names ): array {
		if ( self::is_self_hosted() ) {
			return MMI_Taxsrv_Packages::listing( $names );
		}
		$body = self::api( 'GET', '/packages?names=' . rawurlencode( implode( ',', $names ) ), null, 30 );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data['packages'] ) ) {
			throw new \RuntimeException( 'the tax server sent an unreadable package list' );
		}
		return (array) $data['packages'];
	}

	/** A package's signed .ndjson.gz bytes, read in-process on the tax server's own site, else downloaded. */
	private static function source_payload( string $name, string $version ): string {
		if ( self::is_self_hosted() ) {
			return MMI_Taxsrv_Packages::payload( $name, $version );
		}
		return self::api( 'GET', '/packages/' . rawurlencode( $name ) . '?version=' . rawurlencode( $version ), null, 120 );
	}

	/**
	 * A call to the tax data server. It sends this site's address (the server limits
	 * requests per site) and the plugin's version; no customer data, no key. Every
	 * request to the server goes through here, and none is made before the merchant
	 * has turned downloads on.
	 */
	public static function api( string $method, string $path, ?array $body, int $timeout ): string {
		if ( ! self::allowed() ) {
			throw new \RuntimeException( 'tax data downloads are off' );
		}
		MannMade_Tax_Throttle::throttle( self::API );
		$response = wp_remote_request( self::server() . '/wp-json/mmi-tax/v1' . $path, array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'X-MMI-Domain'      => get_site_url(),
				'X-MMI-Version'     => MANNMADE_SALES_TAX_VERSION,
				'Accept'            => 'application/json, application/gzip',
				'Content-Type'      => 'application/json',
			),
			'body'    => $body === null ? null : wp_json_encode( $body ),
		) );
		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( 'tax server unreachable: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code === 429 ) {
			MannMade_Tax_Throttle::penalize( self::API, (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
		}
		if ( $code === 403 ) {
			throw new \RuntimeException( 'the tax data server is not open to this site yet (HTTP 403); the data already installed stays in use' );
		}
		if ( $code !== 200 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( "tax server answered HTTP $code" );
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/** Writes $bytes to a .tmp file and renames it into place, so a reader never sees half a package. */
	private static function write_atomic( string $path, string $bytes ): void {
		$tmp = $path . '.tmp';
		if ( file_put_contents( $tmp, $bytes ) !== strlen( $bytes ) || ! rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- a plain write to our private folder from a background job; WP_Filesystem may need FTP credentials there
			wp_delete_file( $tmp ); // the .tmp file may not exist; the exception below reports the failure
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \RuntimeException( 'could not save ' . basename( $path ) );
		}
	}

	/** Saves the sync status and returns it. */
	private static function save_status( array $status ): array {
		MannMade_Tax_Options::set( self::STATUS_KEY, $status );
		return $status;
	}
}
