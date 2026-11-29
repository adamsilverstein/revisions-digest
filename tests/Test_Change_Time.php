<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

use function RevisionsDigest\get_change_time_ago;
use function RevisionsDigest\render_widget_content;

/**
 * "Time ago" display for digest entries.
 *
 * @group change-time
 */
class Test_Change_Time extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
	}

	/**
	 * Create a page whose latest revision was saved at the given time.
	 *
	 * @param int $modified Timestamp of the latest change.
	 * @return int Page ID.
	 */
	private function create_changed_page( int $modified ): int {
		global $wpdb;

		$page = self::post_factory(
			[
				'post_content' => 'Original',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);

		wp_save_post_revision( $page->ID );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => 'Updated',
			]
		);

		$date = gmdate( 'Y-m-d H:i:s', $modified );
		$ids  = array_merge( [ $page->ID ], array_keys( wp_get_post_revisions( $page->ID, [ 'numberposts' => 1 ] ) ) );

		foreach ( $ids as $id ) {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_modified'     => $date,
					'post_modified_gmt' => $date,
				],
				[ 'ID' => $id ]
			);
			clean_post_cache( $id );
		}

		return $page->ID;
	}

	public function test_time_ago_describes_latest_revision(): void {
		$this->create_changed_page( strtotime( '-3 days' ) );

		$changes = ( new Digest() )->get_changes();

		$this->assertCount( 1, $changes );
		$this->assertSame( '3 days ago', get_change_time_ago( $changes[0] ) );
	}

	public function test_time_ago_is_empty_without_a_post(): void {
		$this->assertSame( '', get_change_time_ago( [ 'latest' => null ] ) );
		$this->assertSame( '', get_change_time_ago( [] ) );
	}

	public function test_widget_summary_includes_time_ago(): void {
		$this->create_changed_page( strtotime( '-2 hours' ) );

		ob_start();
		render_widget_content( ( new Digest() )->get_changes() );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<span class="revisions-digest-time">2 hours ago</span></summary>', $output );
	}

	public function test_rest_response_includes_modified_date_and_time_ago(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$modified = strtotime( '-3 days' );
		$this->create_changed_page( $modified );

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();

		$this->assertSame( '3 days ago', $data['changes'][0]['time_ago'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s', $modified ), $data['changes'][0]['modified_gmt'] );

		$wp_rest_server = null;
	}
}
