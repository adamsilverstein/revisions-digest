<?php

namespace RevisionsDigest\Tests;

class Test_Get_Posts extends TestCase {

	public function test_recently_updated_post_fetching_is_accurate() {
		global $wpdb;

		$eight_days_ago = strtotime( '-8 days' );
		$week_ago       = strtotime( '-1 week' );
		$four_days_ago  = strtotime( '-4 days' );

		$last_week  = self::post_factory( [
			'post_modified' => date( 'Y-m-d H:i:s', $eight_days_ago ),
		] );
		$borderline = self::post_factory( [
			'post_modified' => date( 'Y-m-d H:i:s', $week_ago ),
		] );
		$this_week  = self::post_factory( [
			'post_modified' => date( 'Y-m-d H:i:s', $four_days_ago ),
		] );

		$actual   = \RevisionsDigest\get_updated_posts( $week_ago );
		$expected = [
			$this_week->ID,
		];

		$this->assertEquals( date( 'Y-m-d H:i:s', $eight_days_ago ), $last_week->post_modified );
		$this->assertEquals( date( 'Y-m-d H:i:s', $week_ago ), $borderline->post_modified );
		$this->assertEquals( date( 'Y-m-d H:i:s', $four_days_ago ), $this_week->post_modified );

		$this->assertEquals( $expected, $actual );
	}

	public function test_posts_and_pages_are_included_by_default(): void {
		delete_option( 'revisions_digest_post_types' );

		$four_days_ago = strtotime( '-4 days' );
		$week_ago      = strtotime( '-1 week' );

		$page = self::post_factory( [
			'post_type'     => 'page',
			'post_modified' => date( 'Y-m-d H:i:s', $four_days_ago ),
		] );
		$post = self::post_factory( [
			'post_type'     => 'post',
			'post_modified' => date( 'Y-m-d H:i:s', $four_days_ago ),
		] );

		$result = \RevisionsDigest\get_updated_posts( $week_ago );
		$this->assertContains( $page->ID, $result );
		$this->assertContains( $post->ID, $result );
		$this->assertSame( [ 'post', 'page' ], \RevisionsDigest\Digest::get_post_types() );
	}

	public function test_post_types_filter_changes_included_types() {
		$four_days_ago = strtotime( '-4 days' );
		$week_ago      = strtotime( '-1 week' );

		$page = self::post_factory( [
			'post_type'     => 'page',
			'post_modified' => date( 'Y-m-d H:i:s', $four_days_ago ),
		] );
		$post = self::post_factory( [
			'post_type'     => 'post',
			'post_modified' => date( 'Y-m-d H:i:s', $four_days_ago ),
		] );

		// With the filter, only pages are returned.
		$filter = function () {
			return [ 'page' ];
		};
		add_filter( 'revisions_digest_post_types', $filter );

		try {
			$filtered_result = \RevisionsDigest\get_updated_posts( $week_ago );
			$this->assertContains( $page->ID, $filtered_result );
			$this->assertNotContains( $post->ID, $filtered_result );
		} finally {
			remove_filter( 'revisions_digest_post_types', $filter );
		}
	}

	public function test_sanitize_post_types_setting_falls_back_to_default(): void {
		$this->assertSame( [ 'post', 'page' ], \RevisionsDigest\sanitize_post_types_setting( 'page' ) );
		$this->assertSame( [ 'post', 'page' ], \RevisionsDigest\sanitize_post_types_setting( [] ) );
		$this->assertSame( [ 'page' ], \RevisionsDigest\sanitize_post_types_setting( [ 'page' ] ) );
	}

}
