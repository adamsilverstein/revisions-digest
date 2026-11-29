<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;

/**
 * The digest queries have an explicit limit, and say so when it is reached.
 *
 * @group result-cap
 */
class Test_Result_Cap extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
	}

	/**
	 * Create a long-published page with an edit at the given time.
	 *
	 * @param int $edited_timestamp When the latest revision was saved.
	 * @return int The page ID.
	 */
	private function create_edited_page( int $edited_timestamp ): int {
		global $wpdb;

		$page = self::post_factory( [
			'post_content' => 'Original content',
			'post_date'    => date( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
		] );
		wp_save_post_revision( $page->ID );
		wp_update_post( [
			'ID'           => $page->ID,
			'post_content' => 'Updated content',
		] );
		wp_save_post_revision( $page->ID );

		$revisions = wp_get_post_revisions( $page->ID );
		$newest    = reset( $revisions );
		$this->assertInstanceOf( \WP_Post::class, $newest );

		foreach ( [ $page->ID, $newest->ID ] as $id ) {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_modified'     => date( 'Y-m-d H:i:s', $edited_timestamp ),
					'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $edited_timestamp ),
				],
				[ 'ID' => $id ]
			);
			clean_post_cache( $id );
		}

		return $page->ID;
	}

	/**
	 * Create edited pages, one hour apart.
	 *
	 * @param int $count How many pages to create.
	 * @return int[] Page IDs, most recently edited first.
	 */
	private function create_edited_pages( int $count ): array {
		$ids = [];
		for ( $i = $count; $i >= 1; $i-- ) {
			$ids[ $i ] = $this->create_edited_page( strtotime( "-{$i} hours" ) );
		}
		ksort( $ids );

		return array_values( $ids );
	}

	/**
	 * Limit each digest query to five posts for the current test.
	 */
	private function limit_to_five(): void {
		add_filter(
			'revisions_digest_max_posts',
			static function (): int {
				return 5;
			}
		);
		Digest::flush_cache();
	}

	public function test_more_changes_than_posts_per_page_all_appear(): void {
		$this->assertLessThan( 12, (int) get_option( 'posts_per_page' ) );
		$expected = $this->create_edited_pages( 12 );

		$digest = new Digest();

		$this->assertSame( $expected, wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_filtered_limit_keeps_newest_and_counts_the_rest(): void {
		$expected = $this->create_edited_pages( 12 );
		$this->limit_to_five();

		$digest = new Digest();

		$this->assertSame( array_slice( $expected, 0, 5 ), wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 7, $digest->get_omitted_count() );
	}

	public function test_omitted_count_is_available_without_calling_get_changes(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		$this->assertSame( 2, ( new Digest() )->get_omitted_count() );
	}

	public function test_omitted_count_is_cached_with_the_changes(): void {
		$this->create_edited_pages( 12 );
		$this->limit_to_five();

		( new Digest() )->get_changes();

		// A query now would prove the count was recomputed rather than cached.
		add_filter(
			'posts_pre_query',
			function () {
				$this->fail( 'The digest was not served from the cache.' );
			}
		);

		$this->assertSame( 7, ( new Digest() )->get_omitted_count() );
	}

	public function test_digest_cached_before_upgrade_has_no_omitted_count(): void {
		$digest = new Digest();

		// Before 1.1.0 only the changes were cached.
		set_transient( $digest->get_cache_key(), [], HOUR_IN_SECONDS );

		$this->assertSame( [], $digest->get_changes() );
		$this->assertSame( 0, $digest->get_omitted_count() );
	}

	public function test_limit_is_part_of_the_cache_key(): void {
		$default = ( new Digest() )->get_cache_key();
		$this->limit_to_five();

		$this->assertNotSame( $default, ( new Digest() )->get_cache_key() );
	}

	public function test_limit_below_one_is_raised_to_one(): void {
		$expected = $this->create_edited_pages( 3 );
		add_filter( 'revisions_digest_max_posts', '__return_zero' );
		Digest::flush_cache();

		$digest = new Digest();

		$this->assertSame( [ $expected[0] ], wp_list_pluck( $digest->get_changes(), 'post_id' ) );
		$this->assertSame( 2, $digest->get_omitted_count() );
	}

	public function test_notice_text(): void {
		$this->assertSame( '', \RevisionsDigest\get_omitted_changes_notice( 0 ) );
		$this->assertSame( 'Up to 1 more change is not shown.', \RevisionsDigest\get_omitted_changes_notice( 1 ) );
		$this->assertSame( 'Up to 1,234 more changes are not shown.', \RevisionsDigest\get_omitted_changes_notice( 1234 ) );
	}

	public function test_widget_says_when_changes_are_omitted(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$output = (string) ob_get_clean();

		$this->assertSame( 5, substr_count( $output, 'class="activity-block"' ) );
		$this->assertStringContainsString( 'Up to 2 more changes are not shown.', $output );
	}

	public function test_widget_has_no_notice_when_nothing_is_omitted(): void {
		$this->create_edited_pages( 3 );

		ob_start();
		\RevisionsDigest\widget( null, [] );
		$output = (string) ob_get_clean();

		$this->assertSame( 3, substr_count( $output, 'class="activity-block"' ) );
		$this->assertStringNotContainsString( 'revisions-digest-omitted', $output );
	}

	public function test_email_says_when_changes_are_omitted(): void {
		$this->assertStringContainsString(
			'Up to 2 more changes are not shown.',
			\RevisionsDigest\get_email_content( [], '', 2 )
		);
		$this->assertStringNotContainsString( 'not shown', \RevisionsDigest\get_email_content( [] ) );
	}

	public function test_omitted_count_for_timeframe_matches_the_email_digest(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		$this->assertCount( 5, \RevisionsDigest\get_digest_changes_for_timeframe( '-1 week' ) );
		$this->assertSame( 2, \RevisionsDigest\get_omitted_count_for_timeframe( '-1 week' ) );
		$this->assertSame( 0, \RevisionsDigest\get_omitted_count_for_timeframe( 'not a time' ) );
	}

	public function test_rest_response_includes_omitted_count(): void {
		$this->create_edited_pages( 7 );
		$this->limit_to_five();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 5, $data['changes'] );
		$this->assertSame( 2, $data['omitted'] );
	}
}
