<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Regression tests for the 1.0.0 security hardening pass.
 *
 * @group hardening
 */
class Test_Hardening extends TestCase {

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static int $editor_id;

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		self::$editor_id = $factory->user->create( [ 'role' => 'editor' ] );
	}

	/**
	 * Dispatch a digest REST request as an editor.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 */
	private function dispatch_digest_request( array $params ): \WP_REST_Response {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::$editor_id );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_query_params( $params );

		$response       = $wp_rest_server->dispatch( $request );
		$wp_rest_server = null;

		return $response;
	}

	/**
	 * @dataProvider data_invalid_rest_params
	 *
	 * @param array<string, mixed> $params Query parameters.
	 */
	public function test_rest_rejects_out_of_range_params( array $params ): void {
		$response = $this->dispatch_digest_request( $params );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function data_invalid_rest_params(): array {
		return [
			'per_page zero'         => [ [ 'per_page' => '0' ] ],
			'per_page negative'     => [ [ 'per_page' => '-5' ] ],
			'per_page over max'     => [ [ 'per_page' => '101' ] ],
			'per_page not a number' => [ [ 'per_page' => 'abc' ] ],
			'page zero'             => [ [ 'page' => '0' ] ],
			'unknown group_by'      => [ [ 'group_by' => 'banana' ] ],
			'unknown period'        => [ [ 'period' => 'fortnight' ] ],
		];
	}

	public function test_rest_accepts_numeric_string_pagination(): void {
		$response = $this->dispatch_digest_request(
			[
				'per_page' => '100',
				'page'     => '2',
			]
		);

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_digest_falls_back_to_defaults_for_unknown_period_and_group_by(): void {
		$default = new Digest();
		$junk    = new Digest( 'fortnight', 'banana' );

		$this->assertSame( $default->get_cache_key(), $junk->get_cache_key() );
		$this->assertNotSame(
			$default->get_cache_key(),
			( new Digest( Digest::PERIOD_DAY, Digest::GROUP_BY_USER ) )->get_cache_key()
		);
	}
}
