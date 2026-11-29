<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Abilities;
use RevisionsDigest\Change_Formatter;
use RevisionsDigest\Digest;
use RevisionsDigest\REST_Controller;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Tests for the Abilities API integration and the shared change formatter.
 *
 * @group abilities
 */
class Test_Abilities extends TestCase {

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static array $users = [];

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		foreach ( [ 'administrator', 'editor', 'author', 'subscriber' ] as $role ) {
			self::$users[ $role ] = $factory->user->create(
				[
					'role'         => $role,
					'display_name' => ucfirst( $role ) . ' User',
				]
			);
		}
	}

	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available.' );
		}

		delete_option( 'revisions_digest_post_types' );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Create a published post with two revisions in the last week.
	 *
	 * @param array<string, mixed> $args Extra post arguments.
	 * @return int The post ID.
	 */
	private function create_changed_post( array $args = [] ): int {
		$author = (int) ( $args['post_author'] ?? self::$users['administrator'] );
		wp_set_current_user( $author );

		$post = self::post_factory(
			array_merge(
				[
					'post_title'    => 'Changed page',
					'post_content'  => 'Original content',
					'post_author'   => $author,
					'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
				],
				$args
			)
		);

		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Updated content v1',
			]
		);
		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Updated content v2',
			]
		);

		Digest::flush_cache();

		return $post->ID;
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Query parameters.
	 */
	private function rest( string $method, string $route, array $params = [] ): \WP_REST_Response {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $params );

		return rest_ensure_response( $wp_rest_server->dispatch( $request ) );
	}

	/**
	 * Run the get-digest ability as the current user.
	 *
	 * @param mixed $input Ability input.
	 * @return mixed
	 */
	private function run_ability( $input = null ) {
		$ability = wp_get_ability( Abilities::GET_DIGEST );
		$this->assertInstanceOf( \WP_Ability::class, $ability );

		return $ability->execute( $input );
	}

	/**
	 * The item format before it moved into Change_Formatter, kept here to
	 * prove the REST output did not change.
	 *
	 * @param array<string, mixed> $change A flattened change.
	 * @return array<string, mixed>
	 */
	private function legacy_format( array $change ): array {
		$authors = array_filter(
			array_map(
				function ( int $user_id ) {
					$user = get_userdata( $user_id );
					if ( ! $user ) {
						return false;
					}

					return [
						'id'           => $user_id,
						'display_name' => $user->display_name,
					];
				},
				$change['authors']
			)
		);

		$post_url     = get_permalink( $change['post_id'] );
		$revision_url = \RevisionsDigest\get_change_revision_url( $change );
		$modified_gmt = \RevisionsDigest\get_change_modified_gmt( $change );

		$item = [
			'post_id'          => $change['post_id'],
			'post_title'       => get_the_title( $change['post_id'] ),
			'post_url'         => false === $post_url ? null : $post_url,
			'edit_url'         => get_edit_post_link( $change['post_id'], 'raw' ),
			'revision_url'     => '' === $revision_url ? null : $revision_url,
			'rendered'         => $change['rendered'],
			'title_rendered'   => $change['title_rendered'] ?? '',
			'excerpt_rendered' => $change['excerpt_rendered'] ?? '',
			'authors'          => array_values( $authors ),
			'time_ago'         => \RevisionsDigest\get_change_time_ago( $change ),
			'modified_gmt'     => '' === $modified_gmt ? null : mysql_to_rfc3339( $modified_gmt ),
		];

		if ( isset( $change['group'] ) ) {
			$item['group'] = $change['group'];
		}

		return $item;
	}

	/*
	 * Registration.
	 */

	public function test_category_is_registered(): void {
		$category = wp_get_ability_category( Abilities::CATEGORY );

		$this->assertInstanceOf( \WP_Ability_Category::class, $category );
		$this->assertSame( 'Revisions Digest', $category->get_label() );
	}

	public function test_ability_is_registered_with_expected_schema_and_meta(): void {
		$ability = wp_get_ability( Abilities::GET_DIGEST );

		$this->assertInstanceOf( \WP_Ability::class, $ability );
		$this->assertSame( Abilities::CATEGORY, $ability->get_category() );

		$input = $ability->get_input_schema();
		$this->assertSame( 'object', $input['type'] );
		$this->assertSame( [ 'period', 'group_by' ], array_keys( $input['properties'] ) );
		$this->assertSame( Digest::PERIODS, $input['properties']['period']['enum'] );
		$this->assertSame( Digest::GROUPINGS, $input['properties']['group_by']['enum'] );

		// Input matches the REST route's parameters.
		$rest_params = ( new REST_Controller() )->get_collection_params();
		foreach ( [ 'period', 'group_by' ] as $param ) {
			$this->assertSame( $rest_params[ $param ]['enum'], $input['properties'][ $param ]['enum'] );
			$this->assertSame( $rest_params[ $param ]['default'], $input['properties'][ $param ]['default'] );
		}

		// Output items match the REST route's item schema.
		$output      = $ability->get_output_schema();
		$rest_schema = ( new REST_Controller() )->get_item_schema();
		$this->assertSame( [ 'period', 'group_by', 'changes', 'count' ], array_keys( $output['properties'] ) );
		$this->assertSame( $rest_schema['properties']['changes']['items'], $output['properties']['changes']['items'] );

		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		$annotations = $ability->get_meta_item( 'annotations' );
		$this->assertTrue( $annotations['readonly'] );
		$this->assertFalse( $annotations['destructive'] );
		$this->assertTrue( $annotations['idempotent'] );
	}

	public function test_ability_is_listed_in_the_abilities_rest_api(): void {
		wp_set_current_user( self::$users['editor'] );

		$response = $this->rest( 'GET', '/wp-abilities/v1/abilities/' . Abilities::GET_DIGEST );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Abilities::GET_DIGEST, $response->get_data()['name'] );
	}

	/*
	 * Permissions.
	 */

	public function test_subscriber_is_denied(): void {
		wp_set_current_user( self::$users['subscriber'] );

		$ability = wp_get_ability( Abilities::GET_DIGEST );
		$this->assertWPError( $ability->check_permissions() );

		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$result = $this->run_ability();
		$this->assertWPError( $result );
	}

	public function test_logged_out_user_is_denied(): void {
		wp_set_current_user( 0 );

		$this->assertWPError( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );
	}

	public function test_editor_is_allowed(): void {
		wp_set_current_user( self::$users['editor'] );

		$this->assertTrue( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );
	}

	public function test_permission_follows_the_view_capability_filter(): void {
		$filter = static function (): string {
			return 'manage_options';
		};
		add_filter( 'revisions_digest_view_capability', $filter );

		wp_set_current_user( self::$users['editor'] );
		$this->assertWPError( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );

		wp_set_current_user( self::$users['administrator'] );
		$this->assertTrue( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );

		remove_filter( 'revisions_digest_view_capability', $filter );
	}

	/*
	 * Output.
	 */

	public function test_output_defaults_to_the_last_week_by_post(): void {
		$post_id = $this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$result = $this->run_ability();

		$this->assertIsArray( $result );
		$this->assertSame( Digest::PERIOD_WEEK, $result['period'] );
		$this->assertSame( Digest::GROUP_BY_POST, $result['group_by'] );
		$this->assertSame( [ $post_id ], array_column( $result['changes'], 'post_id' ) );
		$this->assertSame( 1, $result['count'] );
	}

	public function test_invalid_input_is_rejected(): void {
		wp_set_current_user( self::$users['editor'] );

		$this->assertWPError( $this->run_ability( [ 'period' => 'year' ] ) );
		$this->assertWPError( $this->run_ability( [ 'group_by' => 'colour' ] ) );
		$this->assertWPError( $this->run_ability( [ 'unknown' => 'value' ] ) );
	}

	/**
	 * @dataProvider data_groupings
	 */
	public function test_output_equals_rest_items( string $group_by ): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		$this->create_changed_post();
		$this->create_changed_post(
			[
				'post_type'   => 'post',
				'post_title'  => 'Editor post',
				'post_author' => self::$users['editor'],
			]
		);
		wp_set_current_user( self::$users['editor'] );

		$input  = [
			'period'   => Digest::PERIOD_MONTH,
			'group_by' => $group_by,
		];
		$result = $this->run_ability( $input );
		$rest   = $this->rest( 'GET', '/revisions-digest/v1/digest', $input + [ 'per_page' => 100 ] )->get_data();

		$this->assertCount( 2, $result['changes'] );
		$this->assertSame( $rest, $result );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function data_groupings(): array {
		$data = [];
		foreach ( Digest::GROUPINGS as $grouping ) {
			$data[ $grouping ] = [ $grouping ];
		}
		return $data;
	}

	public function test_output_validates_against_the_output_schema(): void {
		$this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$ability = wp_get_ability( Abilities::GET_DIGEST );
		$result  = $ability->execute( [ 'group_by' => Digest::GROUP_BY_USER ] );

		$this->assertIsArray( $result );
		$this->assertTrue( rest_validate_value_from_schema( $result, $ability->get_output_schema(), 'output' ) );
	}

	public function test_output_is_filtered_to_posts_the_viewer_can_edit(): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		$this->create_changed_post();
		$this->create_changed_post(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['editor'],
			]
		);
		$own_post = $this->create_changed_post(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['author'],
			]
		);

		wp_set_current_user( self::$users['editor'] );
		$this->assertSame( 3, $this->run_ability()['count'] );

		wp_set_current_user( self::$users['author'] );
		$result = $this->run_ability();
		$this->assertSame( [ $own_post ], array_column( $result['changes'], 'post_id' ) );

		$result = $this->run_ability( [ 'group_by' => Digest::GROUP_BY_USER ] );
		$this->assertSame( [ $own_post ], array_column( $result['changes'], 'post_id' ) );
	}

	public function test_ability_runs_through_the_abilities_rest_api(): void {
		$post_id = $this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$response = $this->rest(
			'GET',
			'/wp-abilities/v1/abilities/' . Abilities::GET_DIGEST . '/run',
			[ 'input' => [ 'period' => Digest::PERIOD_WEEK ] ]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ $post_id ], array_column( $response->get_data()['changes'], 'post_id' ) );

		wp_set_current_user( self::$users['subscriber'] );
		$response = $this->rest( 'GET', '/wp-abilities/v1/abilities/' . Abilities::GET_DIGEST . '/run' );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}

	/*
	 * The REST output is unchanged by the move to Change_Formatter.
	 */

	/**
	 * @dataProvider data_groupings
	 */
	public function test_rest_items_match_the_previous_format( string $group_by ): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		$this->create_changed_post();
		$this->create_changed_post(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['editor'],
			]
		);
		wp_set_current_user( self::$users['editor'] );

		$digest   = new Digest( Digest::PERIOD_WEEK, $group_by );
		$expected = array_map(
			[ $this, 'legacy_format' ],
			Change_Formatter::flatten( Digest::filter_for_user( $digest->get_changes() ) )
		);

		$response = $this->rest(
			'GET',
			'/revisions-digest/v1/digest',
			[
				'group_by' => $group_by,
				'per_page' => 100,
			]
		);

		$this->assertCount( 2, $expected );
		$this->assertSame( wp_json_encode( $expected ), wp_json_encode( $response->get_data()['changes'] ) );
		if ( Digest::GROUP_BY_POST !== $group_by ) {
			$this->assertArrayHasKey( 'group', $response->get_data()['changes'][0] );
		}
	}

	public function test_rest_item_keys_are_unchanged(): void {
		$this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$change = $this->rest( 'GET', '/revisions-digest/v1/digest' )->get_data()['changes'][0];

		$this->assertSame(
			[
				'post_id',
				'post_title',
				'post_url',
				'edit_url',
				'revision_url',
				'rendered',
				'title_rendered',
				'excerpt_rendered',
				'authors',
				'time_ago',
				'modified_gmt',
			],
			array_keys( $change )
		);
		$this->assertSame( [ 'id', 'display_name' ], array_keys( $change['authors'][0] ) );
	}

	public function test_flatten_tags_grouped_changes_with_a_string_group(): void {
		$flat = Change_Formatter::flatten(
			[
				42      => [ [ 'post_id' => 1 ], [ 'post_id' => 2 ] ],
				'Pages' => [ [ 'post_id' => 3 ] ],
			]
		);

		$this->assertSame( [ '42', '42', 'Pages' ], array_column( $flat, 'group' ) );
		$this->assertSame( [ 1, 2, 3 ], array_column( $flat, 'post_id' ) );

		$this->assertSame( [ [ 'post_id' => 5 ] ], Change_Formatter::flatten( [ [ 'post_id' => 5 ] ] ) );
	}
}
