<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use RevisionsDigest\Network_Digest;

/**
 * Tests for the network-wide digest.
 *
 * @group ms-required
 * @group network
 */
class Test_Network_Digest extends TestCase {

	private static int $super_admin = 0;

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		if ( ! is_multisite() ) {
			return;
		}

		self::$super_admin = $factory->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( self::$super_admin );
	}

	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'The network digest needs multisite.' );
		}

		require_once ABSPATH . 'wp-admin/includes/dashboard.php';

		add_filter( 'revisions_digest_network_enabled', '__return_true' );
		wp_set_current_user( self::$super_admin );
	}

	public function tear_down(): void {
		remove_all_filters( 'revisions_digest_network_enabled' );
		remove_all_filters( 'revisions_digest_network_capability' );
		remove_all_filters( 'revisions_digest_network_max_sites' );
		remove_all_filters( 'revisions_digest_network_entries_per_site' );
		remove_all_filters( 'revisions_digest_network_site_query_args' );
		unset( $GLOBALS['wp_meta_boxes'] );
		parent::tear_down();
	}

	/**
	 * Create a site with one page edited twice this week.
	 *
	 * @return array{0: int, 1: int} Site ID and page ID.
	 */
	private function create_site_with_change( string $name, int $edits = 2 ): array {
		$site_id = (int) self::factory()->blog->create( [ 'title' => $name ] );

		switch_to_blog( $site_id );

		// New sites come with a sample post and page published just now.
		foreach ( get_posts( [ 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] ) as $default_id ) {
			wp_delete_post( (int) $default_id, true );
		}

		$post = self::post_factory(
			[
				'post_title'   => $name . ' page',
				'post_content' => 'Original content',
			]
		);
		for ( $i = 1; $i <= $edits; $i++ ) {
			wp_update_post(
				[
					'ID'           => $post->ID,
					'post_content' => "Changed content $i",
				]
			);
		}
		restore_current_blog();

		return [ $site_id, $post->ID ];
	}

	private function set_last_updated( int $site_id, int $timestamp ): void {
		update_blog_details( $site_id, [ 'last_updated' => gmdate( 'Y-m-d H:i:s', $timestamp ) ] );
	}

	private function register_widget(): bool {
		set_current_screen( 'dashboard-network' );
		Network_Digest::register_widget();

		return isset( $GLOBALS['wp_meta_boxes']['dashboard-network']['normal']['core'][ Network_Digest::WIDGET_ID ] );
	}

	public function test_widget_is_registered_for_super_admins(): void {
		$this->assertTrue( $this->register_widget() );
	}

	public function test_widget_is_not_registered_for_site_admins(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertFalse( $this->register_widget() );
	}

	public function test_widget_is_not_registered_when_disabled(): void {
		remove_all_filters( 'revisions_digest_network_enabled' );

		// The plugin is loaded by the test bootstrap, not network activated.
		$this->assertFalse( Network_Digest::is_enabled() );
		$this->assertFalse( $this->register_widget() );
	}

	public function test_capability_is_filterable(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $user_id );
		add_filter(
			'revisions_digest_network_capability',
			static function (): string {
				return 'edit_pages';
			}
		);

		$this->assertTrue( Network_Digest::current_user_can_view() );
	}

	public function test_site_ids_are_recently_updated_active_sites_newest_first(): void {
		[ $older ] = $this->create_site_with_change( 'Older' );
		[ $newer ] = $this->create_site_with_change( 'Newer' );
		[ $stale ] = $this->create_site_with_change( 'Stale' );
		[ $spam ]  = $this->create_site_with_change( 'Spam' );

		$this->set_last_updated( $older, time() - DAY_IN_SECONDS );
		$this->set_last_updated( $newer, time() - HOUR_IN_SECONDS );
		$this->set_last_updated( $stale, time() - 2 * WEEK_IN_SECONDS );
		update_blog_status( $spam, 'spam', '1' );

		$ids = Network_Digest::get_site_ids( Digest::PERIOD_WEEK );

		$this->assertNotContains( $stale, $ids );
		$this->assertNotContains( $spam, $ids );
		$this->assertLessThan( array_search( $older, $ids, true ), array_search( $newer, $ids, true ) );
	}

	public function test_site_ids_are_bounded_by_max_sites(): void {
		$this->create_site_with_change( 'One' );
		$this->create_site_with_change( 'Two' );
		$this->create_site_with_change( 'Three' );
		add_filter(
			'revisions_digest_network_max_sites',
			static function (): int {
				return 2;
			}
		);

		$this->assertCount( 2, Network_Digest::get_site_ids( Digest::PERIOD_WEEK ) );
	}

	public function test_editing_published_content_marks_the_site_updated(): void {
		[ $site_id, $post_id ] = $this->create_site_with_change( 'Touched', 0 );
		$old                   = time() - 2 * WEEK_IN_SECONDS;
		$this->set_last_updated( $site_id, $old );

		switch_to_blog( $site_id );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Edited',
			]
		);
		restore_current_blog();

		$this->assertGreaterThan( $old + WEEK_IN_SECONDS, strtotime( get_site( $site_id )->last_updated . ' +0000' ) );
		$this->assertContains( $site_id, Network_Digest::get_site_ids( Digest::PERIOD_WEEK ) );
	}

	public function test_editing_a_draft_does_not_mark_the_site_updated(): void {
		$site_id = (int) self::factory()->blog->create();
		$old     = gmdate( 'Y-m-d H:i:s', time() - 2 * WEEK_IN_SECONDS );

		switch_to_blog( $site_id );
		$draft = self::post_factory( [ 'post_status' => 'draft' ] );
		update_blog_details( $site_id, [ 'last_updated' => $old ] );
		wp_update_post(
			[
				'ID'           => $draft->ID,
				'post_content' => 'Edited draft',
			]
		);
		restore_current_blog();

		$this->assertSame( $old, get_site( $site_id )->last_updated );
	}

	public function test_site_summary_lists_changes_with_links_to_the_site(): void {
		[ $site_id, $post_id ] = $this->create_site_with_change( 'Summarised' );
		$current               = get_current_blog_id();

		$summary = Network_Digest::get_site_summary( $site_id, Digest::PERIOD_WEEK );

		$this->assertSame( $current, get_current_blog_id(), 'The current site must be restored.' );
		$this->assertNotNull( $summary );
		$this->assertSame( 'Summarised', $summary['name'] );
		$this->assertSame( 1, $summary['total'] );
		$this->assertSame( $post_id, $summary['entries'][0]['post_id'] );
		$this->assertSame( 'Summarised page', $summary['entries'][0]['title'] );
		$this->assertStringStartsWith( get_admin_url( $site_id ), $summary['entries'][0]['edit_url'] );
		$this->assertStringStartsWith( get_admin_url( $site_id ), $summary['dashboard_url'] );
	}

	public function test_cached_only_summary_reuses_the_sites_cache(): void {
		[ $site_id ] = $this->create_site_with_change( 'Cached' );

		$this->assertNull( Network_Digest::get_site_summary( $site_id, Digest::PERIOD_WEEK, true ), 'A cold site is not built.' );

		Network_Digest::get_site_summary( $site_id, Digest::PERIOD_WEEK );

		$cached = Network_Digest::get_site_summary( $site_id, Digest::PERIOD_WEEK, true );
		$this->assertNotNull( $cached );
		$this->assertSame( 1, $cached['total'] );
	}

	public function test_summary_is_limited_to_posts_the_viewer_can_edit(): void {
		[ $site_id ] = $this->create_site_with_change( 'Private' );
		$user_id     = self::factory()->user->create();
		add_user_to_blog( $site_id, $user_id, 'subscriber' );
		wp_set_current_user( $user_id );

		$summary = Network_Digest::get_site_summary( $site_id, Digest::PERIOD_WEEK );

		$this->assertNotNull( $summary );
		$this->assertSame( 0, $summary['total'] );
		$this->assertSame( '', Network_Digest::render_site( $summary ) );
	}

	public function test_entries_per_site_is_filterable(): void {
		[ $site_id ] = $this->create_site_with_change( 'Busy' );
		switch_to_blog( $site_id );
		$second = self::post_factory( [ 'post_content' => 'Second original' ] );
		wp_update_post(
			[
				'ID'           => $second->ID,
				'post_content' => 'Second changed',
			]
		);
		restore_current_blog();
		add_filter(
			'revisions_digest_network_entries_per_site',
			static function (): int {
				return 1;
			}
		);

		$summary = Network_Digest::get_site_summary( $site_id, Digest::PERIOD_WEEK );
		$html    = Network_Digest::render_site( $summary );

		$this->assertSame( 2, $summary['total'] );
		$this->assertCount( 1, $summary['entries'] );
		$this->assertStringContainsString( 'View 1 more on the site dashboard', $html );
	}

	public function test_widget_renders_cached_sites_and_placeholders_for_the_rest(): void {
		[ $warm ] = $this->create_site_with_change( 'Warm' );
		[ $cold ] = $this->create_site_with_change( 'Cold' );
		Network_Digest::get_site_summary( $warm, Digest::PERIOD_WEEK );
		$current = get_current_blog_id();

		ob_start();
		Network_Digest::render_widget();
		$html = (string) ob_get_clean();

		$this->assertSame( $current, get_current_blog_id() );
		$this->assertStringContainsString( 'Warm page', $html );
		$this->assertStringNotContainsString( 'Cold page', $html );
		$this->assertStringContainsString( 'is-pending" data-site-id="' . $cold . '"', $html );
	}

	public function test_ajax_response_renders_a_covered_site(): void {
		[ $site_id ] = $this->create_site_with_change( 'Lazy' );

		$response = Network_Digest::get_ajax_response( $site_id );

		$this->assertIsArray( $response );
		$this->assertStringContainsString( 'Lazy page', $response['html'] );
	}

	public function test_ajax_response_rejects_users_without_the_capability(): void {
		[ $site_id ] = $this->create_site_with_change( 'Forbidden' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$response = Network_Digest::get_ajax_response( $site_id );

		$this->assertWPError( $response );
		$this->assertSame( 'forbidden', $response->get_error_code() );
	}

	public function test_ajax_response_rejects_sites_outside_the_digest(): void {
		[ $site_id ] = $this->create_site_with_change( 'Stale' );
		$this->set_last_updated( $site_id, time() - 2 * WEEK_IN_SECONDS );

		$response = Network_Digest::get_ajax_response( $site_id );

		$this->assertWPError( $response );
		$this->assertSame( 'invalid_site', $response->get_error_code() );
	}

	public function test_cli_rows_name_each_site(): void {
		[ $site_id, $post_id ] = $this->create_site_with_change( 'Listed' );

		$rows = array_values(
			array_filter(
				Network_Digest::get_cli_rows( Digest::PERIOD_WEEK ),
				static function ( array $row ) use ( $site_id ): bool {
					return $row['site_id'] === $site_id;
				}
			)
		);

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Listed', $rows[0]['site'] );
		$this->assertSame( $post_id, $rows[0]['post_id'] );
	}
}
