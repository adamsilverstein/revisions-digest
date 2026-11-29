<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\AI_Summaries;
use RevisionsDigest\Digest;
use WP_REST_Request;

use function RevisionsDigest\build_webhook_payload;
use function RevisionsDigest\get_email_content;
use function RevisionsDigest\render_widget_content;

/**
 * Optional AI summaries of each change, using a fake provider.
 *
 * @group ai-summaries
 */
class Test_AI_Summaries extends TestCase {

	/**
	 * Contexts the fake provider was called with.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $calls = [];

	/**
	 * What the fake provider returns.
	 *
	 * @var mixed
	 */
	private $reply = 'Rewrote the second line and added a third.';

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private static $admin_id;

	public static function wpSetUpBeforeClass( $factory ): void {
		self::$admin_id = $factory->user->create( [ 'role' => 'administrator' ] );
	}

	public function set_up(): void {
		parent::set_up();
		Digest::flush_cache();
		delete_option( AI_Summaries::OPTION );
		delete_option( AI_Summaries::QUEUE_OPTION );
		wp_clear_scheduled_hook( AI_Summaries::CRON_HOOK );

		// Keep the WordPress AI client out of every test unless one opts in.
		add_filter( 'wp_supports_ai', '__return_false' );

		$this->calls = [];
		$this->reply = 'Rewrote the second line and added a third.';
		add_filter( 'revisions_digest_ai_summary', [ $this, 'fake_provider' ], 10, 2 );

		wp_set_current_user( self::$admin_id );

		// The per-request budget for generating during cron.
		$requested = new \ReflectionProperty( AI_Summaries::class, 'requested' );
		if ( PHP_VERSION_ID < 80100 ) {
			$requested->setAccessible( true );
		}
		$requested->setValue( null, 0 );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		remove_all_filters( 'revisions_digest_ai_summary' );
		remove_all_filters( 'revisions_digest_ai_summaries_per_run' );
		remove_all_filters( 'wp_supports_ai' );
		remove_all_filters( 'wp_doing_cron' );
		wp_clear_scheduled_hook( AI_Summaries::CRON_HOOK );

		parent::tear_down();
	}

	/**
	 * Stand-in for a model: records the context and returns the canned reply.
	 *
	 * @param mixed $summary Summary so far.
	 * @param array $context What to summarize.
	 * @return mixed The canned reply.
	 */
	public function fake_provider( $summary, array $context ) {
		$this->calls[] = $context;

		return $this->reply;
	}

	/**
	 * Create a page edited four days ago, from two lines to three.
	 *
	 * @param array<string, mixed> $args Extra post fields.
	 * @return int Page ID.
	 */
	private function create_changed_page( array $args = [] ): int {
		$page = self::post_factory(
			array_merge(
				[
					'post_title'    => 'Pricing',
					'post_content'  => "<!-- wp:paragraph -->\n<p>First line</p>\n<!-- /wp:paragraph -->\nSecond line",
					'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
					'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
				],
				$args
			)
		);

		wp_save_post_revision( $page->ID );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => "<!-- wp:paragraph -->\n<p>First line</p>\n<!-- /wp:paragraph -->\nSecond line <strong>reworded</strong>\nThird line",
			]
		);

		return $page->ID;
	}

	/**
	 * Get the digest changes the current user can see.
	 *
	 * @return array<int, array<string, mixed>> Changes.
	 */
	private function get_changes(): array {
		return Digest::filter_for_user( ( new Digest() )->get_changes() );
	}

	/**
	 * Render the widget content for the current user.
	 */
	private function render_widget(): string {
		ob_start();
		render_widget_content( $this->get_changes() );
		return (string) ob_get_clean();
	}

	/**
	 * Get the digest from the REST API.
	 *
	 * @return array<string, mixed> Response data.
	 */
	private function get_rest_data(): array {
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * Turn summaries on and generate them for the current digest.
	 */
	private function enable_and_generate(): void {
		update_option( AI_Summaries::OPTION, true );
		$this->render_widget();
		AI_Summaries::process_queue();
	}

	public function test_off_by_default_and_digest_unchanged(): void {
		$this->create_changed_page();

		$this->assertFalse( AI_Summaries::is_enabled() );

		$html = $this->render_widget();
		$this->assertStringNotContainsString( 'revisions-digest-ai-summary', $html );

		$data = $this->get_rest_data();
		$this->assertArrayNotHasKey( 'ai_summary', $data['changes'][0] );

		$schema = rest_get_server()->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertArrayNotHasKey( 'ai_summary', $schema['schema']['properties']['changes']['items']['properties'] );

		$payload = build_webhook_payload( $this->get_changes() );
		$this->assertArrayNotHasKey( 'ai_summary', $payload['changes'][0] );

		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertStringNotContainsString( 'AI-generated', get_email_content( $this->get_changes() ) );

		$this->assertSame( [], $this->calls, 'Nothing is sent to the provider while summaries are off.' );
		$this->assertFalse( get_option( AI_Summaries::QUEUE_OPTION ) );
		$this->assertFalse( wp_next_scheduled( AI_Summaries::CRON_HOOK ) );
	}

	public function test_inactive_without_a_provider(): void {
		remove_all_filters( 'revisions_digest_ai_summary' );
		update_option( AI_Summaries::OPTION, true );
		$this->create_changed_page();

		$this->assertFalse( AI_Summaries::is_active() );
		$this->assertStringNotContainsString( 'revisions-digest-ai-summary', $this->render_widget() );
		$this->assertFalse( wp_next_scheduled( AI_Summaries::CRON_HOOK ) );
	}

	public function test_core_client_counts_as_a_provider_when_supported(): void {
		remove_all_filters( 'revisions_digest_ai_summary' );
		remove_all_filters( 'wp_supports_ai' );

		$this->assertSame( function_exists( 'wp_ai_client_prompt' ), AI_Summaries::has_provider() );

		add_filter( 'wp_supports_ai', '__return_false' );
		$this->assertFalse( AI_Summaries::has_provider() );
	}

	public function test_page_load_queues_instead_of_calling_the_provider(): void {
		update_option( AI_Summaries::OPTION, true );
		$page_id = $this->create_changed_page();

		$html = $this->render_widget();

		$this->assertSame( [], $this->calls );
		$this->assertStringNotContainsString( 'revisions-digest-ai-summary', $html );
		$this->assertNotFalse( wp_next_scheduled( AI_Summaries::CRON_HOOK ) );

		$queue = get_option( AI_Summaries::QUEUE_OPTION );
		$this->assertCount( 1, $queue );
		$this->assertSame( $page_id, array_values( $queue )[0][0] );
	}

	public function test_background_job_generates_and_widget_shows_labelled_summary(): void {
		$this->create_changed_page();
		$this->enable_and_generate();

		$this->assertCount( 1, $this->calls );
		$this->assertFalse( get_option( AI_Summaries::QUEUE_OPTION ) );

		$html = $this->render_widget();
		$this->assertStringContainsString( '<p class="revisions-digest-ai-summary"><strong>AI-generated summary:</strong> Rewrote the second line and added a third.</p>', $html );

		// Stored, so later renders do not call the provider again.
		$this->render_widget();
		AI_Summaries::process_queue();
		$this->assertCount( 1, $this->calls );
	}

	public function test_context_holds_only_the_title_and_changed_text(): void {
		$page_id = $this->create_changed_page();
		$this->enable_and_generate();

		$context = $this->calls[0];
		$this->assertSame( $page_id, $context['post_id'] );
		$this->assertSame( 'Pricing', $context['title'] );
		$this->assertSame( "- Second line\n+ Second line reworded\n+ Third line", $context['diff'] );
		$this->assertStringContainsString( $context['diff'], $context['prompt'] );
		$this->assertStringNotContainsString( 'First line', $context['prompt'] );
		$this->assertStringNotContainsString( 'wp:paragraph', $context['prompt'] );
	}

	public function test_changed_text_is_capped(): void {
		add_filter(
			'revisions_digest_ai_summary_max_chars',
			static function (): int {
				return 10;
			}
		);
		$this->create_changed_page();
		$this->enable_and_generate();
		remove_all_filters( 'revisions_digest_ai_summary_max_chars' );

		$this->assertLessThanOrEqual( 10, mb_strlen( $this->calls[0]['diff'] ) );
		$this->assertStringEndsWith( '…', $this->calls[0]['diff'] );
	}

	public function test_model_output_is_escaped_everywhere(): void {
		$this->reply = 'Fixed <script>alert(1)</script> Tom & "Jerry"';
		$this->create_changed_page();
		$this->enable_and_generate();

		$html = $this->render_widget();
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Fixed Tom &amp; &quot;Jerry&quot;', $html );

		add_filter( 'wp_doing_cron', '__return_true' );
		$email = get_email_content( $this->get_changes() );
		$this->assertStringNotContainsString( '<script>', $email );
		$this->assertStringContainsString( 'AI-generated summary:', $email );

		// REST and webhooks return plain text, for the client to escape.
		$data = $this->get_rest_data();
		$this->assertSame( 'Fixed Tom & "Jerry"', $data['changes'][0]['ai_summary'] );
	}

	public function test_change_with_no_text_difference_is_not_sent(): void {
		$page = self::post_factory(
			[
				'post_content'  => '<p>Same words</p>',
				'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
				'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
			]
		);
		wp_save_post_revision( $page->ID );
		wp_update_post(
			[
				'ID'           => $page->ID,
				'post_content' => '<p class="lead">Same words</p>',
			]
		);

		$this->enable_and_generate();

		$this->assertSame( [], $this->calls );
	}

	public function test_wrapping_quotes_are_removed(): void {
		$this->reply = '"Rewrote the intro."';
		$this->create_changed_page();
		$this->enable_and_generate();

		$this->assertStringContainsString( '</strong> Rewrote the intro.</p>', $this->render_widget() );
	}

	public function test_rest_and_schema_include_the_summary_when_active(): void {
		$this->create_changed_page();
		update_option( AI_Summaries::OPTION, true );

		$data = $this->get_rest_data();
		$this->assertArrayHasKey( 'ai_summary', $data['changes'][0] );
		$this->assertNull( $data['changes'][0]['ai_summary'], 'Not generated yet.' );

		AI_Summaries::process_queue();

		$data = $this->get_rest_data();
		$this->assertSame( 'Rewrote the second line and added a third.', $data['changes'][0]['ai_summary'] );

		$schema = rest_get_server()->dispatch( new WP_REST_Request( 'OPTIONS', '/revisions-digest/v1/digest' ) )->get_data();
		$this->assertArrayHasKey( 'ai_summary', $schema['schema']['properties']['changes']['items']['properties'] );
	}

	public function test_cron_deliveries_generate_inline(): void {
		$this->create_changed_page();
		update_option( AI_Summaries::OPTION, true );
		add_filter( 'wp_doing_cron', '__return_true' );

		$payload = build_webhook_payload( $this->get_changes() );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'Rewrote the second line and added a third.', $payload['changes'][0]['ai_summary'] );
	}

	public function test_per_run_limit_caps_requests_and_reschedules(): void {
		add_filter(
			'revisions_digest_ai_summaries_per_run',
			static function (): int {
				return 2;
			}
		);

		$this->create_changed_page( [ 'post_title' => 'One' ] );
		$this->create_changed_page( [ 'post_title' => 'Two' ] );
		$this->create_changed_page( [ 'post_title' => 'Three' ] );

		update_option( AI_Summaries::OPTION, true );
		$this->render_widget();
		wp_clear_scheduled_hook( AI_Summaries::CRON_HOOK );

		AI_Summaries::process_queue();

		$this->assertCount( 2, $this->calls );
		$this->assertCount( 1, get_option( AI_Summaries::QUEUE_OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( AI_Summaries::CRON_HOOK ) );
	}

	public function test_failure_shows_nothing_and_is_not_retried_straight_away(): void {
		$this->reply = new \WP_Error( 'timeout', 'Timed out' );
		$this->create_changed_page();
		$this->enable_and_generate();

		$this->assertCount( 1, $this->calls );
		$html = $this->render_widget();
		$this->assertStringNotContainsString( 'revisions-digest-ai-summary', $html );
		$this->assertStringNotContainsString( 'Timed out', $html );

		AI_Summaries::process_queue();
		$this->assertCount( 1, $this->calls, 'A failed pair waits for the retry delay.' );
		$this->assertFalse( get_option( AI_Summaries::QUEUE_OPTION ) );
	}

	public function test_new_revision_gets_a_new_summary(): void {
		$page_id = $this->create_changed_page();
		$this->enable_and_generate();

		$this->reply = 'Added a fourth line.';
		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => "First line\nSecond line reworded\nThird line\nFourth line",
			]
		);
		Digest::flush_cache();
		$this->render_widget();
		AI_Summaries::process_queue();

		$this->assertCount( 2, $this->calls );
		$this->assertStringContainsString( 'Added a fourth line.', $this->render_widget() );
	}

	public function test_post_that_is_no_longer_public_is_not_sent(): void {
		$page_id = $this->create_changed_page();
		update_option( AI_Summaries::OPTION, true );
		$this->render_widget();

		// Made private after the pair was queued.
		wp_update_post(
			[
				'ID'          => $page_id,
				'post_status' => 'private',
			]
		);
		AI_Summaries::process_queue();

		$this->assertSame( [], $this->calls );
	}

	public function test_summary_is_not_shown_to_a_user_who_cannot_edit_the_post(): void {
		$this->create_changed_page();
		$this->enable_and_generate();

		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $author );

		$this->assertStringNotContainsString( 'Rewrote the second line', $this->render_widget() );
	}

	public function test_turning_summaries_off_clears_the_queue(): void {
		$this->create_changed_page();
		update_option( AI_Summaries::OPTION, true );
		$this->render_widget();
		$this->assertNotFalse( get_option( AI_Summaries::QUEUE_OPTION ) );

		update_option( AI_Summaries::OPTION, false );

		$this->assertFalse( get_option( AI_Summaries::QUEUE_OPTION ) );
		$this->assertFalse( wp_next_scheduled( AI_Summaries::CRON_HOOK ) );
		$this->assertStringNotContainsString( 'revisions-digest-ai-summary', $this->render_widget() );
	}
}
