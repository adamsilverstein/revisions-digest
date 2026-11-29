<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;

/**
 * Ordering of digest entries.
 *
 * @group ordering
 */
class Test_Ordering extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
	}

	/**
	 * Create a page with a revision, with both dated at the given time.
	 *
	 * @param string $title    Page title.
	 * @param int    $modified Timestamp of the latest change.
	 * @return int Page ID.
	 */
	private function create_changed_page( string $title, int $modified ): int {
		global $wpdb;

		$page = self::post_factory(
			[
				'post_title'   => $title,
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

	public function test_changes_are_ordered_most_recently_modified_first(): void {
		$older  = $this->create_changed_page( 'Older change', strtotime( '-5 days' ) );
		$newest = $this->create_changed_page( 'Newest change', strtotime( '-1 day' ) );
		$middle = $this->create_changed_page( 'Middle change', strtotime( '-3 days' ) );

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( [ $newest, $middle, $older ], wp_list_pluck( $changes, 'post_id' ) );
	}

	public function test_added_content_is_ordered_alongside_modified_content(): void {
		$modified = $this->create_changed_page( 'Changed page', strtotime( '-4 days' ) );
		$added    = self::post_factory(
			[
				'post_title' => 'Brand new page',
				'post_date'  => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
			]
		);

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( [ $added->ID, $modified ], wp_list_pluck( $changes, 'post_id' ) );
	}
}
