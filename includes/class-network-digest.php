<?php
/**
 * Network-wide digest for multisite.
 *
 * @package   revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;

/**
 * Summarises content changes across the sites of a network.
 *
 * Each site is summarised from its own cached digest, built with that site's
 * post type and watch settings. Only the most recently updated sites are
 * considered, and sites whose digest is not cached yet are loaded one at a
 * time after the page renders, so a network dashboard never builds every
 * site's digest in one request.
 *
 * @since 1.2.0
 *
 * @phpstan-type Entry array{post_id: int, title: string, edit_url: string, type: string, authors: string[], time_html: string, lines_added: int, lines_removed: int}
 * @phpstan-type Summary array{site_id: int, name: string, url: string, dashboard_url: string, total: int, entries: list<Entry>}
 */
class Network_Digest {

	/**
	 * AJAX action that loads one site's summary.
	 *
	 * @since 1.2.0
	 */
	const AJAX_ACTION = 'revisions_digest_network_site';

	/**
	 * Nonce action for the AJAX request.
	 *
	 * @since 1.2.0
	 */
	const NONCE_ACTION = 'revisions_digest_network';

	/**
	 * Widget ID on the network dashboard.
	 *
	 * @since 1.2.0
	 */
	const WIDGET_ID = 'revisions_digest_network_dashboard';

	/**
	 * Minimum seconds between two `last_updated` bumps for one site.
	 *
	 * @since 1.2.0
	 */
	const TOUCH_INTERVAL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Hook the network digest in. Does nothing outside multisite.
	 *
	 * @since 1.2.0
	 */
	public static function init(): void {
		if ( ! is_multisite() ) {
			return;
		}

		add_action( 'wp_network_dashboard_setup', [ self::class, 'register_widget' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ self::class, 'handle_ajax' ] );
		add_action( 'save_post', [ self::class, 'touch_site' ], 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'revisions-digest network', [ self::class, 'cli_network' ] );
		}
	}

	/**
	 * Whether the network digest is turned on.
	 *
	 * By default it is on when the plugin is network activated, because only
	 * then is it tracking changes on every site.
	 *
	 * @since 1.2.0
	 */
	public static function is_enabled(): bool {
		if ( ! is_multisite() ) {
			return false;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$enabled = is_plugin_active_for_network( plugin_basename( dirname( __DIR__ ) . '/revisions-digest.php' ) );

		/**
		 * Filters whether the network-wide digest is available.
		 *
		 * @since 1.2.0
		 *
		 * @param bool $enabled Whether the plugin is network activated.
		 */
		return (bool) apply_filters( 'revisions_digest_network_enabled', $enabled );
	}

	/**
	 * Get the capability needed to view the network digest.
	 *
	 * @since 1.2.0
	 */
	public static function get_capability(): string {
		/**
		 * Filters the capability needed to view the network-wide digest.
		 *
		 * Entries are still limited to posts the viewer can edit on each site.
		 *
		 * @since 1.2.0
		 *
		 * @param string $capability Capability name. Default 'manage_network'.
		 */
		$capability = apply_filters( 'revisions_digest_network_capability', 'manage_network' );

		return is_string( $capability ) && '' !== $capability ? $capability : 'manage_network';
	}

	/**
	 * Whether the current user can view the network digest.
	 *
	 * @since 1.2.0
	 */
	public static function current_user_can_view(): bool {
		return self::is_enabled() && current_user_can( self::get_capability() );
	}

	/**
	 * Get the period the network digest covers.
	 *
	 * @since 1.2.0
	 *
	 * @return string A Digest::PERIOD_* constant.
	 */
	public static function get_period(): string {
		/**
		 * Filters the period the network-wide digest covers.
		 *
		 * @since 1.2.0
		 *
		 * @param string $period One of 'day', 'week' or 'month'. Default 'week'.
		 */
		$period = apply_filters( 'revisions_digest_network_period', Digest::PERIOD_WEEK );

		return is_string( $period ) && in_array( $period, Digest::PERIODS, true ) ? $period : Digest::PERIOD_WEEK;
	}

	/**
	 * Get the most number of sites the network digest covers.
	 *
	 * @since 1.2.0
	 */
	public static function get_max_sites(): int {
		/**
		 * Filters how many sites the network-wide digest covers.
		 *
		 * The most recently updated sites are shown first.
		 *
		 * @since 1.2.0
		 *
		 * @param int $max_sites Most sites to include. Default 20.
		 */
		$max = apply_filters( 'revisions_digest_network_max_sites', 20 );

		return max( 1, is_numeric( $max ) ? (int) $max : 20 );
	}

	/**
	 * Get the most number of entries listed for each site.
	 *
	 * @since 1.2.0
	 */
	public static function get_entries_per_site(): int {
		/**
		 * Filters how many changes are listed for each site in the network digest.
		 *
		 * @since 1.2.0
		 *
		 * @param int $entries Most entries per site. Default 5.
		 */
		$entries = apply_filters( 'revisions_digest_network_entries_per_site', 5 );

		return max( 1, is_numeric( $entries ) ? (int) $entries : 5 );
	}

	/**
	 * Get the IDs of the sites the network digest covers.
	 *
	 * Only active sites updated within the period are included, newest first.
	 * A site's `last_updated` date moves when content is published, trashed or
	 * (through {@see Network_Digest::touch_site()}) edited, so a site with no
	 * recent change is never switched to.
	 *
	 * @since 1.2.0
	 *
	 * @param string $period A Digest::PERIOD_* constant.
	 * @return int[] Site IDs.
	 */
	public static function get_site_ids( string $period ): array {
		$args = [
			'fields'                 => 'ids',
			'network_id'             => get_current_network_id(),
			'number'                 => self::get_max_sites(),
			'orderby'                => 'last_updated',
			'order'                  => 'DESC',
			'archived'               => 0,
			'spam'                   => 0,
			'deleted'                => 0,
			'update_site_meta_cache' => false,
			'date_query'             => [
				[
					'column'    => 'last_updated',
					'after'     => gmdate( 'Y-m-d H:i:s', time() - get_period_interval( $period ) ),
					'inclusive' => true,
				],
			],
		];

		/**
		 * Filters the query that picks the sites in the network digest.
		 *
		 * @since 1.2.0
		 *
		 * @param array<string, mixed> $args   Arguments for get_sites().
		 * @param string               $period The digest period.
		 */
		$filtered = apply_filters( 'revisions_digest_network_site_query_args', $args, $period );
		if ( is_array( $filtered ) ) {
			$args = array_merge( $filtered, [ 'fields' => 'ids' ] );
		}

		/**
		 * Arguments for get_sites(), possibly filtered.
		 *
		 * @var array{fields: string} $args
		 */
		$sites = get_sites( $args );
		$ids   = [];

		foreach ( $sites as $site ) {
			$ids[] = $site instanceof \WP_Site ? (int) $site->blog_id : (int) $site;
		}

		return $ids;
	}

	/**
	 * Summarise one site's digest for the current user.
	 *
	 * Uses the site's cached digest, building it when `$cached_only` is false.
	 * Entries are limited to posts the current user can edit on that site.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $site_id     Site ID.
	 * @param string $period      A Digest::PERIOD_* constant.
	 * @param bool   $cached_only Return null rather than build an uncached digest.
	 * @return array|null The summary, or null when the site is missing or
	 *                    (with `$cached_only`) not cached.
	 * @phpstan-return Summary|null
	 */
	public static function get_site_summary( int $site_id, string $period, bool $cached_only = false ): ?array {
		if ( ! get_site( $site_id ) ) {
			return null;
		}

		switch_to_blog( $site_id );

		try {
			$changes = self::get_site_changes( $period, $cached_only );
			if ( null === $changes ) {
				return null;
			}

			$changes = Digest::filter_for_user( $changes );
			$entries = [];

			foreach ( array_slice( $changes, 0, self::get_entries_per_site() ) as $change ) {
				if ( is_array( $change ) ) {
					$entries[] = self::summarise_change( $change );
				}
			}

			return [
				'site_id'       => $site_id,
				'name'          => (string) get_bloginfo( 'name' ),
				'url'           => home_url( '/' ),
				'dashboard_url' => admin_url( 'index.php' ),
				'total'         => count( $changes ),
				'entries'       => $entries,
			];
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Get the current site's digest changes.
	 *
	 * @since 1.2.0
	 *
	 * @param string $period      A Digest::PERIOD_* constant.
	 * @param bool   $cached_only Return null rather than build an uncached digest.
	 * @return array<int|string, mixed>|null Changes, or null when not cached.
	 */
	private static function get_site_changes( string $period, bool $cached_only ): ?array {
		$digest = new Digest( $period );

		if ( ! $cached_only ) {
			return $digest->get_changes();
		}

		// Cached entries hold Text_Diff objects, whose classes must be loaded
		// before the transient is unserialized.
		if ( ! class_exists( 'Text_Diff', false ) ) {
			require_once ABSPATH . WPINC . '/wp-diff.php';
		}

		$cached = get_transient( $digest->get_cache_key() );

		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Reduce a digest entry to what the network summary shows.
	 *
	 * Called while switched to the entry's site, so links point there.
	 *
	 * @since 1.2.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return array Summary of the entry.
	 * @phpstan-return Entry
	 */
	private static function summarise_change( array $change ): array {
		$post_id  = is_numeric( $change['post_id'] ?? null ) ? (int) $change['post_id'] : 0;
		$latest   = $change['latest'] ?? null;
		$title    = get_the_title( $post_id );
		$diffstat = get_change_diffstat( $change );

		if ( '' === $title && $latest instanceof WP_Post ) {
			$title = $latest->post_title;
		}

		return [
			'post_id'       => $post_id,
			'title'         => '' === $title ? __( '(no title)', 'revisions-digest' ) : $title,
			'edit_url'      => (string) get_edit_post_link( $post_id, 'raw' ),
			'type'          => is_string( $change['type'] ?? null ) ? $change['type'] : 'modified',
			'authors'       => array_values( Digest::get_author_names( (array) ( $change['authors'] ?? [] ) ) ),
			'time_html'     => get_change_time_html( $change ),
			'lines_added'   => $diffstat['added'],
			'lines_removed' => $diffstat['removed'],
		];
	}

	/**
	 * Register the network dashboard widget.
	 *
	 * @since 1.2.0
	 */
	public static function register_widget(): void {
		if ( ! self::current_user_can_view() ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Recent Changes Across the Network', 'revisions-digest' ),
			[ self::class, 'render_widget' ]
		);
	}

	/**
	 * Enqueue the widget's script and styles on the network dashboard.
	 *
	 * @since 1.2.0
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( 'index.php' !== $hook_suffix || ! is_network_admin() || ! self::current_user_can_view() ) {
			return;
		}

		$plugin_url = plugin_dir_url( dirname( __DIR__ ) . '/revisions-digest.php' );

		wp_enqueue_style( 'revisions-digest-widget', $plugin_url . 'assets/css/widget.css', [], VERSION );
		wp_enqueue_style( 'revisions-digest-network', $plugin_url . 'assets/css/network.css', [ 'revisions-digest-widget' ], VERSION );
		wp_enqueue_script( 'revisions-digest-network', $plugin_url . 'assets/js/network.js', [], VERSION, true );

		wp_localize_script(
			'revisions-digest-network',
			'revisionsDigestNetwork',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'i18n'    => [
					'error' => __( 'Changes for this site could not be loaded.', 'revisions-digest' ),
					'empty' => __( 'There have been no content changes on the network in this period.', 'revisions-digest' ),
				],
			]
		);
	}

	/**
	 * Render the network dashboard widget.
	 *
	 * Sites with a cached digest render straight away. The rest render as
	 * placeholders that the widget's script fills in one site at a time.
	 *
	 * @since 1.2.0
	 */
	public static function render_widget(): void {
		$period   = self::get_period();
		$site_ids = self::get_site_ids( $period );
		$shown    = 0;

		echo '<div class="revisions-digest-widget revisions-digest-network">';

		foreach ( $site_ids as $site_id ) {
			$summary = self::get_site_summary( $site_id, $period, true );

			if ( null === $summary ) {
				$name = get_blog_option( $site_id, 'blogname' );
				printf(
					'<div class="revisions-digest-network-site is-pending" data-site-id="%1$d"><p class="revisions-digest-loading"><span class="spinner is-active"></span> %2$s</p></div>',
					(int) $site_id,
					esc_html(
						sprintf(
							/* translators: %s: site name */
							__( 'Loading changes for %s...', 'revisions-digest' ),
							is_string( $name ) ? $name : ''
						)
					)
				);
				++$shown;
				continue;
			}

			$html = self::render_site( $summary );
			if ( '' !== $html ) {
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_site().
				++$shown;
			}
		}

		printf(
			'<p class="revisions-digest-empty"%1$s>%2$s</p>',
			$shown > 0 ? ' hidden' : '',
			esc_html__( 'There have been no content changes on the network in this period.', 'revisions-digest' )
		);

		if ( count( $site_ids ) >= self::get_max_sites() ) {
			printf(
				'<p class="revisions-digest-network-note">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: number of sites */
						_n(
							'Showing the %s most recently updated site.',
							'Showing the %s most recently updated sites.',
							count( $site_ids ),
							'revisions-digest'
						),
						number_format_i18n( count( $site_ids ) )
					)
				)
			);
		}

		echo '</div>';
	}

	/**
	 * Render one site's summary.
	 *
	 * @since 1.2.0
	 *
	 * @param array $summary Output of {@see Network_Digest::get_site_summary()}.
	 * @phpstan-param Summary $summary
	 * @return string Escaped HTML, or an empty string when the site has no changes to show.
	 */
	public static function render_site( array $summary ): string {
		if ( $summary['total'] < 1 ) {
			return '';
		}

		$html  = sprintf( '<div class="revisions-digest-network-site" data-site-id="%d">', (int) $summary['site_id'] );
		$html .= '<h3 class="revisions-digest-network-site-title">';
		$html .= sprintf( '<a href="%1$s">%2$s</a> ', esc_url( $summary['dashboard_url'] ), esc_html( $summary['name'] ) );
		$html .= sprintf(
			'<span class="revisions-digest-network-count">%s</span>',
			esc_html(
				sprintf(
					/* translators: %s: number of changed items */
					_n( '%s change', '%s changes', $summary['total'], 'revisions-digest' ),
					number_format_i18n( $summary['total'] )
				)
			)
		);
		$html .= '</h3><ul class="revisions-digest-network-entries">';

		foreach ( $summary['entries'] as $entry ) {
			$html .= '<li>' . self::render_entry( $entry ) . '</li>';
		}

		$html .= '</ul>';

		if ( $summary['total'] > count( $summary['entries'] ) ) {
			$html .= sprintf(
				'<p class="revisions-digest-network-more"><a href="%1$s">%2$s</a></p>',
				esc_url( $summary['dashboard_url'] ),
				esc_html(
					sprintf(
						/* translators: %s: number of further changes */
						_n( 'View %s more on the site dashboard', 'View %s more on the site dashboard', $summary['total'] - count( $summary['entries'] ), 'revisions-digest' ),
						number_format_i18n( $summary['total'] - count( $summary['entries'] ) )
					)
				)
			);
		}

		return $html . '</div>';
	}

	/**
	 * Render one entry of a site summary.
	 *
	 * @since 1.2.0
	 *
	 * @param array $entry An entry from {@see Network_Digest::summarise_change()}.
	 * @phpstan-param Entry $entry
	 * @return string Escaped HTML.
	 */
	private static function render_entry( array $entry ): string {
		$title    = esc_html( $entry['title'] );
		$edit_url = $entry['edit_url'];
		$html     = '' === $edit_url ? $title : sprintf( '<a href="%1$s">%2$s</a>', esc_url( $edit_url ), $title );

		$meta = [];

		if ( 'added' === $entry['type'] ) {
			$meta[] = esc_html__( 'New', 'revisions-digest' );
		} elseif ( 'removed' === $entry['type'] ) {
			$meta[] = esc_html__( 'Removed', 'revisions-digest' );
		}

		$authors = $entry['authors'];
		if ( ! empty( $authors ) ) {
			/* translators: %l: comma-separated list of author names */
			$meta[] = esc_html( wp_sprintf( __( 'by %l', 'revisions-digest' ), $authors ) );
		}

		$lines = [];
		if ( $entry['lines_added'] > 0 ) {
			$lines[] = sprintf( '<span class="revisions-digest-added">+%s</span>', esc_html( number_format_i18n( $entry['lines_added'] ) ) );
		}
		if ( $entry['lines_removed'] > 0 ) {
			$lines[] = sprintf( '<span class="revisions-digest-removed">-%s</span>', esc_html( number_format_i18n( $entry['lines_removed'] ) ) );
		}
		if ( ! empty( $lines ) ) {
			$meta[] = implode( ' ', $lines );
		}

		if ( '' !== $entry['time_html'] ) {
			$meta[] = trim( $entry['time_html'] );
		}

		if ( ! empty( $meta ) ) {
			$html .= ' <span class="revisions-digest-network-meta">' . implode( ' &middot; ', $meta ) . '</span>';
		}

		return $html;
	}

	/**
	 * Build the AJAX response for one site.
	 *
	 * The site must be one the network digest covers, so the endpoint can't be
	 * used to build digests for arbitrary sites.
	 *
	 * @since 1.2.0
	 *
	 * @param int $site_id Site ID.
	 * @return array{html: string}|WP_Error Rendered summary, or an error.
	 */
	public static function get_ajax_response( int $site_id ) {
		if ( ! self::current_user_can_view() ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to view the network digest.', 'revisions-digest' ), [ 'status' => 403 ] );
		}

		$period = self::get_period();

		if ( ! in_array( $site_id, self::get_site_ids( $period ), true ) ) {
			return new WP_Error( 'invalid_site', __( 'That site is not part of the network digest.', 'revisions-digest' ), [ 'status' => 404 ] );
		}

		$summary = self::get_site_summary( $site_id, $period );

		return [ 'html' => null === $summary ? '' : self::render_site( $summary ) ];
	}

	/**
	 * Handle the AJAX request for one site's summary.
	 *
	 * @since 1.2.0
	 */
	public static function handle_ajax(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$site_id  = isset( $_POST['site_id'] ) && is_scalar( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$response = self::get_ajax_response( $site_id );

		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			wp_send_json_error( $response->get_error_message(), is_array( $data ) && is_numeric( $data['status'] ?? null ) ? (int) $data['status'] : 400 );
		}

		wp_send_json_success( $response );
	}

	/**
	 * Mark the current site as updated when digest content is edited.
	 *
	 * Core moves a site's `last_updated` date when a post is published or
	 * unpublished, but not when a published post is edited. Moving it on edits
	 * too lets {@see Network_Digest::get_site_ids()} find sites with recent
	 * changes from the sites table alone. Throttled to one write per site
	 * every few minutes.
	 *
	 * @since 1.2.0
	 *
	 * @param int|string $post_id Post ID (unused).
	 * @param mixed      $post    Post object.
	 */
	public static function touch_site( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, Digest::get_post_types(), true ) ) {
			return;
		}

		$site = get_site();
		if ( ! $site ) {
			return;
		}

		$last_updated = strtotime( $site->last_updated . ' +0000' );
		if ( false !== $last_updated && $last_updated > time() - self::TOUCH_INTERVAL ) {
			return;
		}

		wpmu_update_blogs_date();
	}

	/**
	 * List recent content changes across the network.
	 *
	 * Covers the most recently updated sites, using each site's own digest
	 * settings and cache.
	 *
	 * ## OPTIONS
	 *
	 * [--period=<period>]
	 * : How far back to look. One of day, week, month.
	 * ---
	 * default: week
	 * options:
	 *   - day
	 *   - week
	 *   - month
	 * ---
	 *
	 * [--max-sites=<number>]
	 * : Most sites to include. Defaults to the revisions_digest_network_max_sites filter (20).
	 *
	 * [--format=<format>]
	 * : Render output as a table, JSON, CSV, YAML, or count.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp revisions-digest network --period=day --format=json
	 *
	 * @since 1.2.0
	 *
	 * @param string[]             $args       Positional arguments (unused).
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	public static function cli_network( array $args, array $assoc_args ): void {
		$period = CLI_Command::normalize_period( is_string( $assoc_args['period'] ?? null ) ? $assoc_args['period'] : Digest::PERIOD_WEEK );
		if ( null === $period ) {
			\WP_CLI::error( 'Invalid --period. Use day, week, or month.' );
			return;
		}

		$max_sites = is_numeric( $assoc_args['max-sites'] ?? null ) ? max( 1, (int) $assoc_args['max-sites'] ) : null;
		$limit     = static function () use ( $max_sites ) {
			return $max_sites;
		};

		if ( null !== $max_sites ) {
			add_filter( 'revisions_digest_network_max_sites', $limit );
		}

		$rows = self::get_cli_rows( $period );

		if ( null !== $max_sites ) {
			remove_filter( 'revisions_digest_network_max_sites', $limit );
		}

		if ( empty( $rows ) ) {
			\WP_CLI::success( 'No content changes on the network in the selected period.' );
			return;
		}

		\WP_CLI\Utils\format_items(
			is_string( $assoc_args['format'] ?? null ) ? $assoc_args['format'] : 'table',
			$rows,
			[ 'site_id', 'site', 'post_id', 'title', 'authors', 'modified' ]
		);
	}

	/**
	 * Build the rows listed by the network CLI command.
	 *
	 * @since 1.2.0
	 *
	 * @param string $period A Digest::PERIOD_* constant.
	 * @return array<int, array{site_id: int, site: string, post_id: int, title: string, authors: int, modified: string}>
	 */
	public static function get_cli_rows( string $period ): array {
		$rows = [];

		foreach ( self::get_site_ids( $period ) as $site_id ) {
			switch_to_blog( $site_id );

			try {
				$name = (string) get_bloginfo( 'name' );
				foreach ( CLI_Command::to_rows( ( new Digest( $period ) )->get_changes() ) as $row ) {
					$rows[] = array_merge(
						[
							'site_id' => $site_id,
							'site'    => $name,
						],
						$row
					);
				}
			} finally {
				restore_current_blog();
			}
		}

		return $rows;
	}
}
