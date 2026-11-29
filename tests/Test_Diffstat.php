<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

use function RevisionsDigest\get_change_diffstat;
use function RevisionsDigest\render_widget_content;

/**
 * Added / removed line counts for digest entries.
 *
 * @group diffstat
 */
class Test_Diffstat extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
	}

	/**
	 * Create a page whose content went from two lines to three, one of them reworded.
	 *
	 * @return int Page ID.
	 */
	private function create_changed_page(): int {
		$page = self::post_factory(
			[
				'post_content'  => "First line\nSecond line",
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
			]
		);

		wp_save_post_revision( $page->ID );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => "First line\nSecond line reworded\nThird line",
			]
		);

		return $page->ID;
	}

	public function test_counts_added_and_removed_lines(): void {
		$this->create_changed_page();

		$changes = ( new Digest() )->get_changes();

		$this->assertCount( 1, $changes );
		$this->assertSame(
			[
				'added'   => 2,
				'removed' => 1,
			],
			get_change_diffstat( $changes[0] )
		);
	}

	public function test_counts_title_changes(): void {
		$counts = get_change_diffstat(
			[
				'rendered'       => '',
				'title_rendered' => "<td class='diff-deletedline'>Old</td><td class='diff-addedline'>New</td>",
			]
		);

		$this->assertSame(
			[
				'added'   => 1,
				'removed' => 1,
			],
			$counts
		);
	}

	public function test_entry_without_a_diff_counts_nothing(): void {
		$this->assertSame(
			[
				'added'   => 0,
				'removed' => 0,
			],
			get_change_diffstat( [ 'rendered' => '' ] )
		);
	}

	public function test_widget_renders_diffstat_only_when_there_are_line_changes(): void {
		$this->create_changed_page();
		self::post_factory( [ 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ) ] );

		ob_start();
		render_widget_content( ( new Digest() )->get_changes() );
		$output = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $output, 'revisions-digest-diffstat' ) );
		$this->assertStringContainsString( '<span class="revisions-digest-added">2 additions</span>', $output );
		$this->assertStringContainsString( '<span class="revisions-digest-removed">1 deletion</span>', $output );
	}

	public function test_rest_response_includes_line_counts(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->create_changed_page();

		$data = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();

		$this->assertSame( 2, $data['changes'][0]['lines_added'] );
		$this->assertSame( 1, $data['changes'][0]['lines_removed'] );

		$wp_rest_server = null;
	}
}
