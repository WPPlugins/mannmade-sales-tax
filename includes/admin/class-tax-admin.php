<?php
/**
 * Admin page: one view per entry of TABS.
 *
 * Every page reads stored state (snapshots, tables); nothing expensive is
 * computed during render. Changes go through nonce-checked admin-post
 * handlers.
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Admin { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const PAGE_SLUG  = 'mannmade-sales-tax';
	const CAPABILITY = 'manage_woocommerce';
	const NONCE      = 'mannmade_sales_tax_admin';
	const PAGE_SIZES = array( 25, 50, 100, 250 );
	const ROWS_META  = 'mannmade_sales_tax_rows_per_page'; // user meta: the rows per page this person picked

	const TABS = array(
		'overview'      => array( 'label' => 'Overview', 'icon' => 'dashboard' ),
		'nexus'         => array( 'label' => 'Thresholds', 'icon' => 'location-alt' ),
		'exemptions'    => array( 'label' => 'Exemptions', 'icon' => 'id-alt' ),
		'jurisdictions' => array( 'label' => 'Jurisdictions', 'icon' => 'location' ),
		'codes'         => array( 'label' => 'Tax codes', 'icon' => 'tag' ),
		'transactions'  => array( 'label' => 'Transactions', 'icon' => 'list-view' ),
		'report'        => array( 'label' => 'Returns', 'icon' => 'media-spreadsheet' ),
		'logs'          => array( 'label' => 'Logs', 'icon' => 'media-text' ),
	);

	/** Transient: unshipped_without_code(). */
	const UNSHIPPED_COUNT = 'mannmade_sales_tax_unshipped_count';
	const ACTIONS = array( 'downloads', 'sync', 'data_place', 'not_charged', 'enable', 'disable', 'category_code', 'unshipped_code', 'report_csv', 'exemption', 'exemption_end', 'exemption_file', 'recheck' );

	/** Hooks the menu, the stylesheet and one admin-post handler per action. */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_filter( 'plugin_action_links_' . plugin_basename( MANNMADE_SALES_TAX_PATH . 'mannmade-sales-tax.php' ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_mannmade_sales_tax_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		// A product's own code, tax status, categories or publishing changes the count.
		foreach ( array( 'save_post_product', 'save_post_product_variation', 'created_product_cat', 'edited_product_cat' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget_unshipped_count' ) );
		}
	}

	/** Drops the kept unshipped_without_code() count so the next page load counts again. */
	public static function forget_unshipped_count(): void {
		delete_transient( self::UNSHIPPED_COUNT );
	}

	/** The menu of another MannMade plugin, which Sales Tax joins when it is there. */
	const MANNMADE_MENU = 'mmi-dashboard';

	/**
	 * Adds Sales Tax under MannMade when another MannMade plugin has added that menu for this user
	 * (its plugins add it first on admin_menu), otherwise under WooCommerce.
	 */
	public static function menu(): void {
		global $admin_page_hooks;
		$parent = empty( $admin_page_hooks[ self::MANNMADE_MENU ] ) ? 'woocommerce' : self::MANNMADE_MENU;
		add_submenu_page( $parent, __( 'Sales Tax', 'mannmade-sales-tax' ), __( 'Sales Tax', 'mannmade-sales-tax' ), self::CAPABILITY, self::PAGE_SLUG, array( __CLASS__, 'render' ) );
	}

	/** The Plugins screen's "Settings" link to the Sales Tax page. */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'mannmade-sales-tax' ) . '</a>' );
		return $links;
	}

	/** Substring match: the hook suffix comes from the parent menu's title, not its slug. */
	public static function assets( string $hook ): void {
		if ( strpos( $hook, self::PAGE_SLUG ) === false ) {
			return;
		}
		// The file's time in the version, so a cache in front of the site never serves an older copy.
		$ver = static fn( string $file ): string => MANNMADE_SALES_TAX_VERSION . '-' . (int) @filemtime( MANNMADE_SALES_TAX_PATH . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a missing file just gets version-0.
		wp_enqueue_style( 'mannmade-sales-tax-tokens', MANNMADE_SALES_TAX_URL . 'assets/css/mmi-style-tokens.css', array(), $ver( 'assets/css/mmi-style-tokens.css' ) );
		wp_enqueue_style( 'mannmade-sales-tax-admin', MANNMADE_SALES_TAX_URL . 'assets/css/admin-sales-tax.css', array( 'mannmade-sales-tax-tokens' ), $ver( 'assets/css/admin-sales-tax.css' ) );
		wp_enqueue_script( 'mannmade-sales-tax-admin', MANNMADE_SALES_TAX_URL . 'assets/js/admin-sales-tax.js', array(), $ver( 'assets/js/admin-sales-tax.js' ), true );
		if ( self::current_tab() === 'exemptions' ) {
			// WooCommerce's own customer search and multi-select.
			wp_enqueue_style( 'woocommerce_admin_styles' );
			wp_enqueue_script( 'wc-enhanced-select' );
		}
	}

	/** The Sales Tax page URL with extra query args (tab, notice …). */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/** The requested tab, or 'overview' when it's missing or unknown. */
	public static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification -- navigation only.
		return isset( self::TABS[ $tab ] ) ? $tab : 'overview';
	}

	/** Prints the page shell for the current tab. */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tab = self::current_tab();
		include MANNMADE_SALES_TAX_PATH . 'includes/admin/views/page.php';
	}

	/** Where the tax data comes from, for display. */
	public static function source_state(): array {
		if ( MannMade_Tax_Packages::is_self_hosted() ) {
			return array( 'level' => 'success', 'text' => __( 'This site hosts the tax data server.', 'mannmade-sales-tax' ) );
		}
		if ( ! MannMade_Tax_Packages::allowed() ) {
			return array( 'level' => 'warning', 'text' => __( 'Tax data downloads are off.', 'mannmade-sales-tax' ) );
		}
		/* translators: %s: the tax data server's host name */
		return array( 'level' => 'info', 'text' => sprintf( __( 'Free tax data from %s, checked daily. No license or account needed.', 'mannmade-sales-tax' ), (string) wp_parse_url( MannMade_Tax_Packages::server(), PHP_URL_HOST ) ) );
	}

	/* ── Handlers ────────────────────────────────────────────────────────── */

	/** Stops a handler unless the user has the capability and the form nonce is valid. */
	private static function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'mannmade-sales-tax' ) );
		}
		check_admin_referer( self::NONCE );
	}

	/** Stops a handler that needs the tax data server while downloads are off. */
	private static function require_downloads(): void {
		if ( ! MannMade_Tax_Packages::allowed() ) {
			self::back( 'overview', __( 'Turn on tax data downloads first.', 'mannmade-sales-tax' ), 'error' );
		}
	}

	/** Redirects to a tab with a notice for page.php to show, and exits. */
	private static function back( string $tab, string $notice, string $level = 'success' ): void {
		wp_safe_redirect( self::url( array( 'tab' => $tab, 'mannmade_tax_notice' => rawurlencode( $notice ), 'mannmade_tax_level' => $level ) ) );
		exit;
	}

	/** Turns tax data downloads on or off. The button's own text says what is sent and where: this is the merchant's consent to it. */
	public static function handle_downloads(): void {
		self::guard();
		$on = isset( $_POST['op'] ) && sanitize_key( wp_unslash( $_POST['op'] ) ) === 'on'; // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it.
		MannMade_Tax_Packages::allow( $on );
		self::back( 'overview', $on
			? __( 'Tax data downloads are on. The first one runs in the background within a minute or two, then once a day.', 'mannmade-sales-tax' )
			: __( 'Tax data downloads are off. The data already on this site stays in use, but it no longer updates.', 'mannmade-sales-tax' ), $on ? 'success' : 'warning' );
	}

	/** Queues a sync; never runs one inside the request (AGENTS.md: dispatch, don't block). */
	public static function handle_sync(): void {
		self::guard();
		self::require_downloads();
		MannMade_Tax_Packages::queue_sync();
		self::back( 'overview', __( 'Sync queued. It runs in the background within a minute or two.', 'mannmade-sales-tax' ) );
	}

	/** The Returns tab's CSV (a link, so its nonce and period are in the URL). */
	public static function handle_report_csv(): void {
		self::guard();
		$period = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it.
		if ( ! MannMade_Tax_Report::dates( $period ) ) {
			self::back( 'report', __( 'Choose a period first.', 'mannmade-sales-tax' ), 'error' );
		}
		MannMade_Tax_Report::download( $period );
	}

	/** Records an exemption certificate. */
	public static function handle_exemption(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification -- guard() checked it.
		$text = static fn( string $key ): string => isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$id   = MannMade_Tax_Exemptions::add( array(
			'user_id'     => absint( $text( 'user_id' ) ),
			'regions'     => isset( $_POST['regions'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['regions'] ) ) : array(),
			'reason'      => $text( 'reason' ),
			'certificate' => $text( 'certificate' ),
			'starts_on'   => $text( 'starts_on' ),
			'expires_on'  => $text( 'expires_on' ),
		), $_FILES['copy'] ?? null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked and renamed by MannMade_Tax_Exemptions::store_file().
		// phpcs:enable
		if ( is_wp_error( $id ) ) {
			self::back( 'exemptions', $id->get_error_message(), 'error' );
		}
		self::back( 'exemptions', __( 'Certificate added. The customer pays no sales tax in those states while it is in force.', 'mannmade-sales-tax' ) );
	}

	/** Ends a certificate; it stays on file. */
	public static function handle_exemption_end(): void {
		self::guard();
		if ( ! MannMade_Tax_Exemptions::end( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it.
			self::back( 'exemptions', __( 'That certificate had already ended.', 'mannmade-sales-tax' ), 'warning' );
		}
		self::back( 'exemptions', __( 'Certificate ended. The customer pays sales tax again; the certificate stays on file.', 'mannmade-sales-tax' ) );
	}

	/** A certificate's copy (a link, so its nonce is in the URL). */
	public static function handle_exemption_file(): void {
		self::guard();
		if ( ! MannMade_Tax_Exemptions::download( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it.
			self::back( 'exemptions', __( 'There is no copy of that certificate on this site.', 'mannmade-sales-tax' ), 'error' );
		}
	}

	/** Adds or removes a place's tax data (the Overview's Tax data section). */
	public static function handle_data_place(): void {
		list( $region, $on ) = self::place_form();
		if ( $on ) {
			self::require_downloads();
		}
		MannMade_Tax_Places::choose( $region, $on );
		$label = self::region_label( MannMade_Tax_Places::package_for( $region ) );
		self::back( 'overview', $on
			/* translators: %s: place name */
			? sprintf( __( '%s added. Its tax data is being fetched now; tax there is calculated from it once it arrives.', 'mannmade-sales-tax' ), $label )
			/* translators: %s: place name */
			: sprintf( __( '%s removed. Its tax data is no longer kept on this store.', 'mannmade-sales-tax' ), $label ) );
	}

	/** Puts a place on the "Don't charge tax in…" list or takes it off (the Overview). */
	public static function handle_not_charged(): void {
		list( $region, $on ) = self::place_form();
		MannMade_Tax_Places::exclude( $region, $on );
		$label = self::region_label( $region );
		self::back( 'overview', $on
			/* translators: %s: place name */
			? sprintf( __( 'No tax is charged in %s from the next cart on.', 'mannmade-sales-tax' ), $label )
			/* translators: %s: place name */
			: sprintf( __( 'Tax is charged in %s again from the next cart on.', 'mannmade-sales-tax' ), $label ) );
	}

	/**
	 * The place a data or "Don't charge" form names, and whether to add it.
	 *
	 * @return array{0:string,1:bool}
	 */
	private static function place_form(): array {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification -- guard() checked it.
		$region = isset( $_POST['region'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['region'] ) ) ) : '';
		$on     = ! isset( $_POST['op'] ) || sanitize_key( wp_unslash( $_POST['op'] ) ) !== 'remove';
		// phpcs:enable
		if ( ! preg_match( MannMade_Tax_Places::REGION, $region ) || $region === 'US' ) {
			self::back( 'overview', __( 'Choose a state, country or province.', 'mannmade-sales-tax' ), 'error' );
		}
		return array( $region, $on );
	}

	/**
	 * Turns MannMade Sales Tax on. Only with the merchant's explicit consent to
	 * each change shown on the Overview (handoff §5.2): removing their manual
	 * US rate rows is a separate checkbox.
	 */
	public static function handle_enable(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification -- guard() checked it.
		if ( empty( $_POST['confirm'] ) ) {
			self::back( 'overview', __( 'Nothing changed: tick the confirmation first.', 'mannmade-sales-tax' ), 'error' );
		}
		if ( ! MannMade_Tax_Store::active_versions() ) {
			self::back( 'overview', __( 'Nothing changed: there is no tax data on this site yet, so no tax would be charged. Get the tax data first.', 'mannmade-sales-tax' ), 'error' );
		}
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		if ( ! empty( $_POST['remove_manual'] ) ) {
			foreach ( MannMade_Tax_Woo::manual_rates() as $rate ) {
				WC_Tax::_delete_tax_rate( (int) $rate->tax_rate_id );
			}
		}
		MannMade_Tax_Options::set( MannMade_Tax_Woo::ENABLED_KEY, true );
		MannMade_Tax_Woo::sync_rate_rows();
		MannMade_Tax_Log::info( 'MannMade Sales Tax enabled' . ( empty( $_POST['remove_manual'] ) ? '.' : '; manual US rate rows removed.' ), array( 'user' => get_current_user_id() ) );
		// phpcs:enable
		self::back( 'overview', __( 'MannMade Sales Tax is now calculating sales tax.', 'mannmade-sales-tax' ) );
	}

	/** Turns MannMade Sales Tax off; WooCommerce's own rates apply again. */
	public static function handle_disable(): void {
		self::guard();
		MannMade_Tax_Options::set( MannMade_Tax_Woo::ENABLED_KEY, false );
		MannMade_Tax_Log::info( 'MannMade Sales Tax disabled.', array( 'user' => get_current_user_id() ) );
		self::back( 'overview', __( 'MannMade Sales Tax is off. WooCommerce\'s own tax rates apply again.', 'mannmade-sales-tax' ), 'warning' );
	}

	/** Turns the after-order address check for ZIP-only orders on or off. */
	public static function handle_recheck(): void {
		self::guard();
		$on = ! empty( $_POST['recheck'] ); // phpcs:ignore WordPress.Security.NonceVerification -- guard() checked it.
		MannMade_Tax_Options::set( MannMade_Tax_Ledger::RECHECK_KEY, $on );
		MannMade_Tax_Log::record( $on ? 'recheck.on' : 'recheck.off' );
		self::back( 'overview', $on ? __( 'Saved. Orders placed only by ZIP code get the address check from now on.', 'mannmade-sales-tax' ) : __( 'Saved. No order address is sent anywhere.', 'mannmade-sales-tax' ) );
	}

	/** Saves or clears a category's default tax code from the Tax codes tab. */
	public static function handle_category_code(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification -- guard() checked it.
		$term = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		// phpcs:enable
		if ( ! $term || ! term_exists( $term, 'product_cat' ) ) {
			self::back( 'codes', __( 'Choose a category.', 'mannmade-sales-tax' ), 'error' );
		}
		if ( $code === '' ) {
			delete_term_meta( $term, MannMade_Tax_Woo::CODE_META );
		} elseif ( isset( MannMade_Tax_Woo::store()->code_tree()['parents'][ $code ] ) ) {
			update_term_meta( $term, MannMade_Tax_Woo::CODE_META, $code );
		}
		delete_transient( self::UNSHIPPED_COUNT );
		self::back( 'codes', __( 'Category default saved.', 'mannmade-sales-tax' ) );
	}

	/** Saves the code of products that aren't shipped, from the Overview or the Tax codes tab. */
	public static function handle_unshipped_code(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification -- guard() checked it.
		$tab  = isset( $_POST['from'] ) && sanitize_key( wp_unslash( $_POST['from'] ) ) === 'overview' ? 'overview' : 'codes';
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		// phpcs:enable
		if ( ! isset( MannMade_Tax_Woo::store()->code_tree()['parents'][ $code ] ) && ( $code !== '' || $tab === 'overview' ) ) {
			self::back( $tab, __( 'Choose what these products are.', 'mannmade-sales-tax' ), 'error' );
		}
		MannMade_Tax_Options::set( MannMade_Tax_Woo::UNSHIPPED_KEY, $code );
		self::back( $tab, __( 'Saved. It applies from the next cart on.', 'mannmade-sales-tax' ) );
	}

	/**
	 * Published products that aren't shipped and have no tax code of their
	 * own, from their parent or from a category or one above it: the ones the
	 * setting decides.
	 * Kept five minutes: it reads every virtual product (0.8 s for 8,500).
	 */
	public static function unshipped_without_code(): int {
		global $wpdb;
		$kept = get_transient( self::UNSHIPPED_COUNT );
		if ( $kept !== false ) {
			return (int) $kept;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- no WordPress API reads these joins; the count is kept in a transient below.
		$rows  = $wpdb->get_results( "SELECT p.ID, p.post_parent FROM {$wpdb->postmeta} v INNER JOIN {$wpdb->posts} p ON p.ID = v.post_id WHERE v.meta_key = '_virtual' AND v.meta_value = 'yes' AND p.post_type IN ('product', 'product_variation') AND p.post_status = 'publish'" );
		$known = array_flip( array_merge( // lookups of their own: one query with the product or its parent in each took two minutes on 8,500 products
			$wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", MannMade_Tax_Woo::CODE_META ) ),
			$wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_tax_status' AND meta_value = 'none'" ),
			self::products_with_category_code()
		) );
		// phpcs:enable
		$found = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $known[ $row->ID ] ) && ! isset( $known[ $row->post_parent ] ) ) {
				$found[ (int) $row->post_parent ?: (int) $row->ID ] = true;
			}
		}
		set_transient( self::UNSHIPPED_COUNT, count( $found ), 5 * MINUTE_IN_SECONDS );
		return count( $found );
	}

	/** @return array<int|string> IDs of the products in a category that has a tax code, or in one below it. */
	private static function products_with_category_code(): array {
		$coded = get_terms( array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'fields'     => 'ids',
			'meta_query' => array( array( 'key' => MannMade_Tax_Woo::CODE_META, 'value' => '', 'compare' => '!=' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- product categories only, and the count is kept five minutes.
		) );
		if ( is_wp_error( $coded ) || ! $coded ) {
			return array();
		}
		$all = $coded;
		foreach ( $coded as $id ) {
			$all = array_merge( $all, (array) get_term_children( $id, 'product_cat' ) );
		}
		$found = get_objects_in_term( array_unique( $all ), 'product_cat' );
		return is_wp_error( $found ) ? array() : $found;
	}

	/**
	 * The section that asks what the store's products are when they aren't
	 * shipped: always on the Tax codes tab, on the Overview until answered.
	 */
	public static function unshipped_section( string $tab ): void {
		$code  = (string) MannMade_Tax_Options::get( MannMade_Tax_Woo::UNSHIPPED_KEY, '' );
		if ( ! MannMade_Tax_Woo::store()->code_tree()['parents'] || ( $tab === 'overview' && $code !== '' ) ) {
			return;
		}
		$count = self::unshipped_without_code();
		if ( $tab === 'overview' && ! $count ) {
			return;
		}
		echo '<div class="mannmade-sales-tax-section">';
		self::section_head( 'cloud', __( 'Products that aren\'t shipped', 'mannmade-sales-tax' ), __( 'Software, downloads, subscriptions and services. One answer for every one of them that has no tax code of its own or from its category.', 'mannmade-sales-tax' ) );
		echo '<div class="mannmade-sales-tax-section-content">';
		/* translators: %s: number of products */
		echo '<p>' . ( $count && $code === '' ? '<span class="mannmade-sales-tax-badge warning">' . esc_html__( 'Taxed as goods', 'mannmade-sales-tax' ) . '</span> ' : '' ) . esc_html( sprintf( _n( '%s product has no tax code.', '%s products have no tax code.', $count, 'mannmade-sales-tax' ), number_format_i18n( $count ) ) ) . '</p>';
		self::form_open( 'unshipped_code' );
		echo '<input type="hidden" name="from" value="' . esc_attr( $tab ) . '"><div class="mannmade-sales-tax-inline-form"><label for="mannmade-tax-unshipped">' . esc_html__( 'They are', 'mannmade-sales-tax' ) . '</label><select id="mannmade-tax-unshipped" name="code">';
		foreach ( MannMade_Tax_Product_Fields::options( __( 'Not chosen: taxed as goods', 'mannmade-sales-tax' ) ) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $code, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <button type="submit" class="button">' . esc_html__( 'Save', 'mannmade-sales-tax' ) . '</button></div></form>';
		echo '<p class="description">' . esc_html__( 'For software sold as a license or a download, choose "Prewritten computer software, delivered electronically". Consulting, live lessons, website work, hosting, installation and repair labor have codes of their own. For any other service: most US states tax only the ones their law names; if yours doesn\'t tax what you sell and you sell in no VAT country, choose "Not taxable".', 'mannmade-sales-tax' ) . '</p>';
		echo '</div></div>';
	}

	/* ── Small render helpers ────────────────────────────────────────────── */

	/** 'US-WI' → "Wisconsin, United States"; 'DE' → "Germany"; 'CA-BC' → "British Columbia, Canada". */
	public static function region_label( string $region ): string {
		$wc        = WC()->countries;
		$cc        = substr( $region, 0, 2 );
		$countries = $wc->get_countries();
		$country   = $countries[ $cc ] ?? $cc;
		if ( strlen( $region ) === 2 ) {
			return $country;
		}
		$states = (array) $wc->get_states( $cc );
		return ( $states[ substr( $region, 3 ) ] ?? substr( $region, 3 ) ) . ', ' . $country;
	}

	/**
	 * A place picker: per country, the whole country (not the US: it has no
	 * national sales tax) and each state or province WooCommerce knows whose
	 * code fits a region key. With $packages, only what has a package of its
	 * own: US states and whole countries.
	 *
	 * @return array<string,array<string,string>> country name => region => label
	 */
	public static function region_choices( bool $packages = false ): array {
		$wc  = WC()->countries;
		$out = array();
		foreach ( $wc->get_countries() as $cc => $name ) {
			$group = array();
			if ( $cc !== 'US' ) {
				/* translators: %s: country name */
				$group[ $cc ] = sprintf( __( 'All of %s', 'mannmade-sales-tax' ), $name );
			}
			foreach ( $packages && $cc !== 'US' ? array() : (array) $wc->get_states( $cc ) as $code => $state ) {
				if ( preg_match( '/^[A-Z0-9]{1,3}$/', (string) $code ) ) {
					$group[ "$cc-$code" ] = $state;
				}
			}
			$out[ html_entity_decode( $name ) ] = $group;
		}
		return $out;
	}

	/**
	 * Whether a place's tax data is in use.
	 *
	 * @return array{0:string,1:string} badge level, text
	 */
	public static function data_state( string $name, string $version, array $schemes ): array {
		if ( $version === '' ) {
			return array( 'warning', __( 'Not loaded yet', 'mannmade-sales-tax' ) );
		}
		if ( ! MannMade_Tax_Places::serves( $name ) ) {
			$only = MannMade_Tax_Store::scheme_only( $name );
			/* translators: %s: tax scheme */
			return array( 'warning', sprintf( __( 'Not used: the data covers only "%s". Your own WooCommerce rates apply.', 'mannmade-sales-tax' ), $schemes[ $only ]['name'] ?? $only ) );
		}
		if ( MannMade_Tax_Places::seller()->excludes( $name ) ) {
			return array( 'info', __( 'Loaded; no tax charged there', 'mannmade-sales-tax' ) );
		}
		return array( 'success', $version );
	}

	/**
	 * Prints a required place picker named 'region'.
	 *
	 * @param array<string,array<string,string>> $choices region_choices()
	 * @param string[]                           $have    Places already listed: ticked.
	 */
	public static function place_select( string $id, array $choices, array $have ): void {
		$have = array_flip( $have );
		echo '<select id="' . esc_attr( $id ) . '" name="region" required><option value="">' . esc_html__( 'Choose a state, country or province', 'mannmade-sales-tax' ) . '</option>';
		foreach ( $choices as $country => $group ) {
			echo '<optgroup label="' . esc_attr( $country ) . '">';
			foreach ( $group as $code => $label ) {
				echo '<option value="' . esc_attr( $code ) . '">' . esc_html( $label . ( isset( $have[ $code ] ) ? ' ✓' : '' ) ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select>';
	}

	/**
	 * Terms in tree order, each with its depth; a term whose parent is missing
	 * is shown at the top level, never dropped.
	 *
	 * @param WP_Term[] $terms
	 * @return array<int,array{term:WP_Term,depth:int}>
	 */
	public static function term_tree( array $terms ): array {
		$ids      = array_flip( array_map( static fn( $t ) => (int) $t->term_id, $terms ) );
		$children = array();
		foreach ( $terms as $term ) {
			$children[ isset( $ids[ (int) $term->parent ] ) ? (int) $term->parent : 0 ][] = $term;
		}
		$out  = array();
		$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $parent ] ?? array() as $term ) {
				$out[] = array( 'term' => $term, 'depth' => $depth );
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	/** Prints a standard section header: icon, title and description. */
	public static function section_head( string $icon, string $title, string $desc ): void {
		echo '<div class="mannmade-sales-tax-section-header"><div><h3 class="mannmade-sales-tax-section-title"><span class="dashicons dashicons-' . esc_attr( $icon ) . '"></span> ' . esc_html( $title ) . '</h3>';
		echo '<p class="mannmade-sales-tax-section-description">' . esc_html( $desc ) . '</p></div></div>';
	}

	/** Rows per page for the paged tables: what the address asks for (kept for next time), else this person's last pick, else 50. */
	public static function per_page(): int {
		$user  = get_current_user_id();
		$saved = (int) get_user_meta( $user, self::ROWS_META, true );
		$asked = isset( $_GET['per_page'] ) ? absint( wp_unslash( $_GET['per_page'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display preference, checked against PAGE_SIZES
		if ( in_array( $asked, self::PAGE_SIZES, true ) ) {
			if ( $asked !== $saved ) {
				update_user_meta( $user, self::ROWS_META, $asked );
			}
			return $asked;
		}
		return in_array( $saved, self::PAGE_SIZES, true ) ? $saved : 50;
	}

	/**
	 * Prints a server-paged table's pager. It goes above the table and below it, with one page or many: a rows-per-page
	 * menu that went away once every row fits couldn't be set back. assets/js/admin-sales-tax.js loads what it asks for in place.
	 */
	public static function pager( int $page, int $pages, int $per_page ): void {
		$pages = max( 1, $pages );
		$page  = min( max( 1, $page ), $pages );
		$links = array(
			array( __( '« First', 'mannmade-sales-tax' ), 1, $page > 1 ),
			array( __( '‹ Prev', 'mannmade-sales-tax' ), $page - 1, $page > 1 ),
			array( __( 'Next ›', 'mannmade-sales-tax' ), $page + 1, $page < $pages ),
			array( __( 'Last »', 'mannmade-sales-tax' ), $pages, $page < $pages ),
		);
		echo '<div class="mannmade-sales-tax-pager"><span>';
		/* translators: 1: page, 2: pages */
		echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'mannmade-sales-tax' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) );
		echo '</span><span class="mannmade-sales-tax-pager-links">';
		foreach ( $links as list( $label, $to, $on ) ) {
			if ( $on ) {
				echo '<a class="button button-small" href="' . esc_url( add_query_arg( 'paged', $to ) ) . '">' . esc_html( $label ) . '</a>';
			} else {
				echo '<span class="button button-small disabled" aria-disabled="true">' . esc_html( $label ) . '</span>';
			}
		}
		echo '</span><label>' . esc_html__( 'Per page:', 'mannmade-sales-tax' ) . ' <select class="mannmade-sales-tax-rows">';
		foreach ( self::PAGE_SIZES as $size ) {
			echo '<option value="' . esc_attr( (string) $size ) . '"' . selected( $size, $per_page, false ) . '>' . esc_html( (string) $size ) . '</option>';
		}
		echo '</select></label></div>';
	}

	/** Opens an admin-post form for one of ACTIONS, with its nonce. */
	public static function form_open( string $action, bool $uploads = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $uploads ? ' enctype="multipart/form-data"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="mannmade_sales_tax_' . esc_attr( $action ) . '">';
		wp_nonce_field( self::NONCE );
	}
}
