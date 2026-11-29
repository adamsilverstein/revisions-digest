<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Regression tests for what the digest includes and who can see it.
 *
 * @group access
 */
class Test_Access_Model extends TestCase {

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static $users = [];

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		foreach ( [ 'administrator', 'editor', 'author', 'contributor', 'subscriber' ] as $role ) {
			self::$users[ $role ] = $factory->user->create( [ 'role' => $role ] );
		}
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( 'revisions_digest_post_types' );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		remove_all_filters( 'revisions_digest_view_capability' );
		parent::tear_down();
	}

	/**
	 * Move a post's publish date.
	 */
	private function set_post_date( int $post_id, int $timestamp ): void {
		global $wpdb;

		$date = gmdate( 'Y-m-d H:i:s', $timestamp );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_date'     => $date,
				'post_date_gmt' => $date,
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );
	}

	/**
	 * Move the given revisions to a point in time.
	 *
	 * @param int[] $revision_ids Revision IDs.
	 */
	private function set_revision_time( array $revision_ids, int $timestamp ): void {
		global $wpdb;

		$date = gmdate( 'Y-m-d H:i:s', $timestamp );
		foreach ( $revision_ids as $revision_id ) {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_date'         => $date,
					'post_date_gmt'     => $date,
					'post_modified'     => $date,
					'post_modified_gmt' => $date,
				],
				[ 'ID' => $revision_id ]
			);
			clean_post_cache( $revision_id );
		}
	}

	/**
	 * Create a post that was drafted five days ago, published four days ago
	 * and edited just now.
	 *
	 * The draft revisions carry the DRAFT-ERA-SECRET marker, the published
	 * versions carry the PUBLISHEDONE and PUBLISHEDTWO markers.
	 *
	 * @param array<string, mixed> $args Extra post arguments.
	 * @return int The post ID.
	 */
	private function create_post_with_history( array $args = [] ): int {
		$author = (int) ( $args['post_author'] ?? self::$users['administrator'] );
		wp_set_current_user( $author );

		$post_id = wp_insert_post(
			array_merge(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => 'Launch plan',
					'post_content' => 'DRAFT-ERA-SECRET one',
					'post_author'  => $author,
				],
				$args
			)
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'DRAFT-ERA-SECRET two',
			]
		);
		$draft_revisions = array_keys( wp_get_post_revisions( $post_id ) );
		$this->set_revision_time( $draft_revisions, strtotime( '-5 days' ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_status'  => 'publish',
				'post_content' => 'PUBLISHEDONE text',
			]
		);
		$published_at     = strtotime( '-4 days' );
		$publish_revision = array_diff( array_keys( wp_get_post_revisions( $post_id ) ), $draft_revisions );
		$this->assertCount( 1, $publish_revision, 'Publishing should create exactly one revision.' );
		$this->set_revision_time( $publish_revision, $published_at );
		$this->set_post_date( $post_id, $published_at );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'PUBLISHEDTWO text',
			]
		);

		Digest::flush_cache();

		return $post_id;
	}

	/**
	 * Find the digest entry for a post.
	 *
	 * @param array<int|string, mixed> $changes Digest changes.
	 * @return array<string, mixed>|null
	 */
	private function entry_for( array $changes, int $post_id ): ?array {
		foreach ( $changes as $change ) {
			if ( (int) ( $change['post_id'] ?? 0 ) === $post_id ) {
				return $change;
			}
		}
		return null;
	}

	private function render_widget(): string {
		ob_start();
		\RevisionsDigest\widget( null, [] );
		return (string) ob_get_clean();
	}

	private function render_feed(): string {
		ob_start();
		try {
			\RevisionsDigest\render_feed();
		} finally {
			$output = (string) ob_get_clean();
		}
		return $output;
	}

	private function rest_request( array $params = [] ): \WP_REST_Response {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_query_params( $params );
		$response = $wp_rest_server->dispatch( $request );

		$wp_rest_server = null;

		return $response;
	}

	/*
	 * What the digest computes, whoever is looking.
	 */

	public function test_diff_does_not_reach_back_past_publication(): void {
		$post_id = $this->create_post_with_history();
		$entry   = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'modified', $entry['type'] );
		$this->assertStringContainsString( 'PUBLISHEDONE', $entry['rendered'] );
		$this->assertStringContainsString( 'PUBLISHEDTWO', $entry['rendered'] );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
		$this->assertSame( 'PUBLISHEDONE text', $entry['earliest']->post_content );
	}

	public function test_publish_revision_saved_a_moment_after_the_publish_date_is_the_baseline(): void {
		$post_id   = $this->create_post_with_history();
		$revisions = array_values( wp_get_post_revisions( $post_id ) );

		// The revision written on publish can land a second after post_date.
		$this->set_revision_time( [ $revisions[1]->ID ], strtotime( get_post( $post_id )->post_date_gmt . ' UTC' ) + 1 );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertStringNotContainsString( 'DRAFT-ERA-SECRET', $entry['rendered'] );
	}

	public function test_last_draft_revision_is_the_baseline_when_publishing_changed_nothing(): void {
		wp_set_current_user( self::$users['administrator'] );

		$post_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Launch plan',
				'post_content' => 'Early draft',
			]
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Final draft',
			]
		);
		$this->set_revision_time( array_keys( wp_get_post_revisions( $post_id ) ), strtotime( '-5 days' ) );

		// Publishing without touching the content saves no new revision.
		wp_publish_post( $post_id );
		$this->set_post_date( $post_id, strtotime( '-4 days' ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Edited after publishing',
			]
		);
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertSame( 'Final draft', $entry['earliest']->post_content );
		$this->assertStringNotContainsString( 'Early draft', $entry['rendered'] );
	}

	public function test_autosaves_are_not_diffed(): void {
		$post_id = $this->create_post_with_history();

		wp_set_current_user( self::$users['editor'] );
		$autosave_id = wp_create_post_autosave(
			[
				'post_ID'      => $post_id,
				'post_type'    => 'page',
				'post_title'   => 'Launch plan',
				'post_content' => 'UNPUBLISHED-AUTOSAVE text',
				'post_excerpt' => '',
			]
		);
		$this->assertIsInt( $autosave_id );
		Digest::flush_cache();

		$entry = $this->entry_for( ( new Digest() )->get_changes(), $post_id );

		$this->assertNotNull( $entry );
		$this->assertStringNotContainsString( 'UNPUBLISHED-AUTOSAVE', $entry['rendered'] );
		$this->assertSame( 'PUBLISHEDTWO text', $entry['latest']->post_content );
	}

	public function test_password_protected_posts_are_left_out(): void {
		$modified = $this->create_post_with_history( [ 'post_password' => 'hunter2' ] );
		$added    = self::post_factory(
			[
				'post_title'    => 'Protected and new',
				'post_password' => 'hunter2',
			]
		);
		$removed  = self::post_factory(
			[
				'post_title'    => 'Protected and trashed',
				'post_password' => 'hunter2',
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);
		wp_trash_post( $removed->ID );
		Digest::flush_cache();

		$changes = ( new Digest() )->get_changes();

		$this->assertNull( $this->entry_for( $changes, $modified ) );
		$this->assertNull( $this->entry_for( $changes, $added->ID ) );
		$this->assertNull( $this->entry_for( $changes, $removed->ID ) );
	}

	public function test_removed_only_lists_posts_that_were_published(): void {
		wp_set_current_user( self::$users['administrator'] );

		$ids = [];
		foreach ( [ 'publish', 'draft', 'private', 'pending' ] as $status ) {
			$ids[ $status ] = self::post_factory(
				[
					'post_status' => $status,
					'post_title'  => 'Trashed ' . $status,
					'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
				]
			)->ID;
			wp_trash_post( $ids[ $status ] );
		}
		Digest::flush_cache();

		$changes = ( new Digest() )->get_changes();

		$this->assertSame( 'removed', $this->entry_for( $changes, $ids['publish'] )['type'] ?? null );
		$this->assertNull( $this->entry_for( $changes, $ids['draft'] ) );
		$this->assertNull( $this->entry_for( $changes, $ids['private'] ) );
		$this->assertNull( $this->entry_for( $changes, $ids['pending'] ) );
	}

	public function test_digests_cached_before_the_access_model_are_not_served(): void {
		$digest = new Digest();

		$legacy_key = 'revisions_digest_' . md5(
			(string) wp_json_encode(
				[
					'v'  => (int) get_option( Digest::CACHE_VERSION_OPTION, 1 ),
					'p'  => Digest::PERIOD_WEEK,
					'g'  => Digest::GROUP_BY_POST,
					't'  => null,
					'pt' => [ 'page' ],
					'w'  => [
						'post_ids' => [],
						'term_ids' => [],
					],
				]
			)
		);
		set_transient( $legacy_key, [ [ 'post_id' => 999999 ] ], HOUR_IN_SECONDS );

		$this->assertNotSame( $legacy_key, $digest->get_cache_key() );
		$this->assertNull( $this->entry_for( $digest->get_changes(), 999999 ) );
	}
}
