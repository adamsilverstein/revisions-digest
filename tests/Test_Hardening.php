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

	/**
	 * @dataProvider data_unsafe_webhook_urls
	 */
	public function test_webhook_setting_rejects_internal_urls( string $url ): void {
		$this->assertSame(
			[ 'https://93.184.216.34/hook' ],
			\RevisionsDigest\sanitize_webhook_urls_setting( "https://93.184.216.34/hook\n" . $url )
		);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_unsafe_webhook_urls(): array {
		return [
			'loopback IP'       => [ 'http://127.0.0.1/hook' ],
			'loopback hostname' => [ 'http://localhost/hook' ],
			'private range'     => [ 'http://10.0.0.5/hook' ],
			'link-local'        => [ 'http://169.254.169.254/latest/meta-data/' ],
			'credentials'       => [ 'https://user:pass@93.184.216.34/hook' ],
			'unusual port'      => [ 'https://93.184.216.34:6379/' ],
		];
	}

	public function test_webhooks_are_sent_with_safe_request_args(): void {
		update_option( 'revisions_digest_webhook_urls', [ 'https://93.184.216.34/hook' ] );
		delete_option( 'revisions_digest_webhook_last_sent' );

		$captured = [];
		$capture  = static function ( $pre, array $args ) use ( &$captured ): array {
			$captured[] = $args;
			return [
				'response' => [ 'code' => 200 ],
				'body'     => 'ok',
			];
		};
		add_filter( 'pre_http_request', $capture, 10, 2 );

		\RevisionsDigest\send_digest_webhooks();

		remove_filter( 'pre_http_request', $capture, 10 );

		$this->assertCount( 1, $captured );
		$this->assertTrue( $captured[0]['reject_unsafe_urls'] );
		$this->assertSame( 0, $captured[0]['redirection'] );
	}

	/**
	 * A URL saved before the setting validated hosts must still reach the
	 * HTTP API, which is what refuses it, rather than being silently dropped.
	 */
	public function test_stored_internal_webhook_url_is_refused_at_send_time(): void {
		update_option( 'revisions_digest_webhook_urls', [ 'http://127.0.0.1/hook' ] );
		delete_option( 'revisions_digest_webhook_last_sent' );

		$responses = [];
		$record    = static function ( $response ) use ( &$responses ) {
			$responses[] = $response;
		};
		add_action( 'http_api_debug', $record );

		\RevisionsDigest\send_digest_webhooks();

		remove_action( 'http_api_debug', $record );

		$this->assertCount( 1, $responses );
		$this->assertWPError( $responses[0] );
		$this->assertSame( 'A valid URL was not provided.', $responses[0]->get_error_message() );
	}

	/**
	 * @dataProvider data_shipped_php_files
	 */
	public function test_shipped_php_file_exits_when_loaded_directly( string $file ): void {
		$path = dirname( __DIR__ ) . '/' . $file;

		$this->assertFileExists( $path );

		$output = [];
		$status = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $path ) . ' 2>&1', $output, $status );

		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertSame( [], $output );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function data_shipped_php_files(): array {
		$root  = dirname( __DIR__ );
		$files = array_merge(
			(array) glob( $root . '/*.php' ),
			(array) glob( $root . '/includes/*.php' )
		);

		$data = [];
		foreach ( $files as $file ) {
			$relative = ltrim( str_replace( $root, '', (string) $file ), '/' );

			// Development-only, excluded from the release by .distignore.
			if ( 'phpstan-bootstrap.php' === $relative ) {
				continue;
			}

			$data[ $relative ] = [ $relative ];
		}

		return $data;
	}
}
