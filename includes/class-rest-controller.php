<?php
/**
 * REST API Controller for Revisions Digest
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * REST API controller for the Revisions Digest plugin.
 */
class REST_Controller extends WP_REST_Controller {

	/**
	 * Namespace for the REST API.
	 *
	 * @var string
	 */
	protected $namespace = 'revisions-digest/v1';

	/**
	 * Base route for the REST API.
	 *
	 * @var string
	 */
	protected $rest_base = 'digest';

	/**
	 * Register routes for the REST API.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => [ $this, 'get_items_permissions_check' ],
					'args'                => $this->get_collection_params(),
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);
	}

	/**
	 * Check if a given request has access to get items.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error otherwise.
	 */
	public function get_items_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to access this endpoint.', 'revisions-digest' ),
				[ 'status' => 401 ]
			);
		}

		if ( ! current_user_can_view_digest() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to access this endpoint.', 'revisions-digest' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * Get a collection of digest items.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 * @return WP_REST_Response Response object.
	 */
	public function get_items( $request ): WP_REST_Response {
		$period     = $request->get_param( 'period' );
		$group_by   = $request->get_param( 'group_by' );
		$page       = (int) $request->get_param( 'page' );
		$per_page   = (int) $request->get_param( 'per_page' );
		$post_types = array_values( array_filter( (array) $request->get_param( 'post_type' ), 'is_string' ) );
		$author_ids = array_values( array_filter( array_map( 'absint', (array) $request->get_param( 'author' ) ) ) );
		$split_view = (bool) $request->get_param( 'split_view' );

		$digest      = new Digest( $period, $group_by );
		$all_changes = Digest::filter_for_user( $digest->get_changes() );

		// Flatten grouped results into a flat list for pagination.
		// Non-default group_by modes return associative arrays of arrays.
		$flat_changes = [];
		foreach ( $all_changes as $key => $value ) {
			if ( isset( $value['post_id'] ) ) {
				// Already a flat change item.
				$flat_changes[] = $value;
			} else {
				// Grouped bucket — merge individual changes, tagging with group key.
				foreach ( $value as $change ) {
					// PHP turns numeric array keys (a user ID, a numeric term name) into ints.
					$change['group'] = (string) $key;
					$flat_changes[]  = $change;
				}
			}
		}

		// Collected before the filters apply, so the author choices stay put once one is picked.
		$period_authors = $this->get_authors_for_response( $flat_changes );

		$flat_changes = $this->filter_changes( $flat_changes, $post_types, $author_ids );

		$total   = count( $flat_changes );
		$pages   = (int) ceil( $total / $per_page );
		$offset  = ( $page - 1 ) * $per_page;
		$changes = array_slice( $flat_changes, $offset, $per_page );

		$response_data = [];

		foreach ( $changes as $change ) {
			$diffstat = get_change_diffstat( $change );

			// False when the post was deleted while its cached entry is still served.
			$post_url = get_permalink( $change['post_id'] );

			// Empty for added and removed entries, and when the user cannot edit the post.
			$revision_url = get_change_revision_url( $change );

			// Only the page being returned is rendered again, not the whole period.
			$diffs = $split_view ? $digest->render_change_diffs( $change, true ) : null;
			if ( null === $diffs ) {
				$diffs = [
					'rendered'         => $change['rendered'],
					'title_rendered'   => $change['title_rendered'] ?? '',
					'excerpt_rendered' => $change['excerpt_rendered'] ?? '',
				];
			}

			$post_type = get_post_type( $change['post_id'] );

			$item = [
				'post_id'          => $change['post_id'],
				'type'             => $change['type'] ?? 'modified',
				'post_title'       => get_the_title( $change['post_id'] ),
				'post_type'        => false === $post_type ? null : $post_type,
				'post_url'         => false === $post_url ? null : $post_url,
				'edit_url'         => get_edit_post_link( $change['post_id'], 'raw' ),
				'revision_url'     => '' === $revision_url ? null : $revision_url,
				'rendered'         => $diffs['rendered'],
				'diff_format'      => $change['diff_format'] ?? 'lines',
				'title_rendered'   => $diffs['title_rendered'],
				'excerpt_rendered' => $diffs['excerpt_rendered'],
				'lines_added'      => $diffstat['added'],
				'lines_removed'    => $diffstat['removed'],
				'authors'          => $this->get_authors_for_response( [ $change ] ),
				'time_ago'         => get_change_time_ago( $change ),
				'modified_gmt'     => $this->get_modified_gmt_for_response( $change ),
			];

			if ( isset( $change['group'] ) ) {
				$item['group']       = $change['group'];
				$item['group_label'] = $this->get_group_label( $group_by, $change['group'] );
			}

			$response_data[] = $item;
		}

		$response = new WP_REST_Response(
			[
				'period'     => $period,
				'group_by'   => $group_by,
				'split_view' => $split_view,
				'changes'    => $response_data,
				'count'      => count( $response_data ),
				'total'      => $total,
				'omitted'    => $digest->get_omitted_count(),
				'authors'    => $period_authors,
			],
			200
		);

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );

		return $response;
	}

	/**
	 * Keep the changes that match the requested post types and authors.
	 *
	 * An empty list for either filter leaves that filter off. A change matches
	 * the author filter when any one of its authors was asked for.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int, array<mixed>> $changes    Flat list of change entries.
	 * @param string[]                 $post_types Post types to keep.
	 * @param int[]                    $author_ids Author IDs to keep.
	 * @return array<int, array<mixed>> The matching changes, in their original order.
	 */
	private function filter_changes( array $changes, array $post_types, array $author_ids ): array {
		if ( empty( $post_types ) && empty( $author_ids ) ) {
			return $changes;
		}

		$matching = array_filter(
			$changes,
			static function ( array $change ) use ( $post_types, $author_ids ): bool {
				$post_id = is_numeric( $change['post_id'] ?? null ) ? (int) $change['post_id'] : 0;
				if ( ! empty( $post_types ) && ! in_array( get_post_type( $post_id ), $post_types, true ) ) {
					return false;
				}

				if ( ! empty( $author_ids ) ) {
					$change_authors = array_map( 'absint', (array) ( $change['authors'] ?? [] ) );
					if ( empty( array_intersect( $change_authors, $author_ids ) ) ) {
						return false;
					}
				}

				return true;
			}
		);

		return array_values( $matching );
	}

	/**
	 * Get the authors of a set of changes, for a REST response.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int, array<mixed>> $changes Change entries.
	 * @return array<int, array{id: int, display_name: string}> Each author once, in order of first appearance.
	 *                                                           IDs that are not a user are left out.
	 */
	private function get_authors_for_response( array $changes ): array {
		$author_ids = [];
		foreach ( $changes as $change ) {
			foreach ( (array) ( $change['authors'] ?? [] ) as $author_id ) {
				$author_ids[] = $author_id;
			}
		}

		$authors = [];
		foreach ( Digest::get_author_names( array_unique( $author_ids ) ) as $id => $display_name ) {
			$authors[] = [
				'id'           => $id,
				'display_name' => $display_name,
			];
		}

		return $authors;
	}

	/**
	 * Get the site's date format.
	 *
	 * @since 1.2.0
	 *
	 * @return string The date format, or a default when the option is not a string.
	 */
	private function get_date_format(): string {
		$format = get_option( 'date_format' );

		return is_string( $format ) && '' !== $format ? $format : 'F j, Y';
	}

	/**
	 * Get a readable name for a group key.
	 *
	 * @since 1.2.0
	 *
	 * @param string $group_by The grouping method.
	 * @param string $group    The group key: a date, a user ID or a list of term names.
	 * @return string The group's name.
	 */
	private function get_group_label( string $group_by, string $group ): string {
		switch ( $group_by ) {
			case Digest::GROUP_BY_DATE:
				$label = '' === $group ? '' : mysql2date( $this->get_date_format(), $group . ' 00:00:00' );

				return is_string( $label ) && '' !== $label ? $label : __( 'Unknown date', 'revisions-digest' );

			case Digest::GROUP_BY_USER:
				$names = Digest::get_author_names( [ (int) $group ] );

				return $names[ (int) $group ] ?? __( 'Unknown author', 'revisions-digest' );

			case Digest::GROUP_BY_TAXONOMY:
				return 'uncategorized' === $group ? __( 'No terms', 'revisions-digest' ) : $group;

			default:
				return $group;
		}
	}

	/**
	 * Get a change's date in the format used by REST API responses.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return string|null GMT date without a timezone offset, or null when unknown.
	 */
	private function get_modified_gmt_for_response( array $change ): ?string {
		$modified_gmt = get_change_modified_gmt( $change );

		if ( '' === $modified_gmt ) {
			return null;
		}

		return mysql_to_rfc3339( $modified_gmt );
	}

	/**
	 * Get the schema for the digest response.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> Item schema data.
	 */
	public function get_item_schema(): array {
		if ( ! $this->schema ) {
			$this->schema = $this->get_base_schema();
		}

		/**
		 * Schema with any registered additional fields.
		 *
		 * @var array<string, mixed> $schema
		 */
		$schema = $this->add_additional_fields_schema( $this->schema );

		return $schema;
	}

	/**
	 * Get the digest response schema, before additional fields are added.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> Schema data.
	 */
	private function get_base_schema(): array {
		return [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'revisions-digest',
			'type'       => 'object',
			'properties' => [
				'period'     => [
					'description' => __( 'Time period covered by the digest.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => Digest::PERIODS,
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'group_by'   => [
					'description' => __( 'How the changes are grouped.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => Digest::GROUPINGS,
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'changes'    => [
					'description' => __( 'Content changes in the period.', 'revisions-digest' ),
					'type'        => 'array',
					'context'     => [ 'view' ],
					'readonly'    => true,
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'post_id'          => [
								'description' => __( 'ID of the changed post.', 'revisions-digest' ),
								'type'        => 'integer',
							],
							'type'             => [
								'description' => __( 'Kind of change: an edit, newly published content, or content moved to the trash.', 'revisions-digest' ),
								'type'        => 'string',
								'enum'        => [ 'modified', 'added', 'removed' ],
							],
							'post_title'       => [
								'description' => __( 'Title of the changed post.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'post_type'        => [
								'description' => __( 'Post type of the changed post, or null if it no longer exists.', 'revisions-digest' ),
								'type'        => [ 'string', 'null' ],
							],
							'post_url'         => [
								'description' => __( 'URL of the changed post, or null if it no longer exists.', 'revisions-digest' ),
								'type'        => [ 'string', 'null' ],
								'format'      => 'uri',
							],
							'edit_url'         => [
								'description' => __( 'URL to edit the post, if the current user can.', 'revisions-digest' ),
								'type'        => [ 'string', 'null' ],
								'format'      => 'uri',
							],
							'revision_url'     => [
								'description' => __( 'URL of the revisions screen comparing the changes in the period, if the current user can edit the post.', 'revisions-digest' ),
								'type'        => [ 'string', 'null' ],
								'format'      => 'uri',
							],
							'rendered'         => [
								'description' => __( 'Rendered diff of the post content.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'diff_format'      => [
								'description' => __( 'How the content diff was made: "blocks" for the block diff, "lines" for the line diff of the raw content.', 'revisions-digest' ),
								'type'        => 'string',
								'enum'        => [ 'blocks', 'lines' ],
							],
							'title_rendered'   => [
								'description' => __( 'Rendered diff of the post title.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'excerpt_rendered' => [
								'description' => __( 'Rendered diff of the post excerpt.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'lines_added'      => [
								'description' => __( 'Lines added across the content, title and excerpt.', 'revisions-digest' ),
								'type'        => 'integer',
								'minimum'     => 0,
							],
							'lines_removed'    => [
								'description' => __( 'Lines removed across the content, title and excerpt.', 'revisions-digest' ),
								'type'        => 'integer',
								'minimum'     => 0,
							],
							'authors'          => [
								'description' => __( 'Authors of the changes.', 'revisions-digest' ),
								'type'        => 'array',
								'items'       => [
									'type'       => 'object',
									'properties' => [
										'id'           => [
											'type' => 'integer',
										],
										'display_name' => [
											'type' => 'string',
										],
									],
								],
							],
							'time_ago'         => [
								'description' => __( 'Translated relative time of the latest change, eg. "3 hours ago". Empty when unknown.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'modified_gmt'     => [
								'description' => __( 'Date of the latest change, as GMT.', 'revisions-digest' ),
								'type'        => [ 'string', 'null' ],
								'format'      => 'date-time',
							],
							'group'            => [
								'description' => __( 'Group the change belongs to, when the results are grouped.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'group_label'      => [
								'description' => __( 'Readable name of the group, when the results are grouped.', 'revisions-digest' ),
								'type'        => 'string',
							],
						],
					],
				],
				'count'      => [
					'description' => __( 'Number of changes in this page of results.', 'revisions-digest' ),
					'type'        => 'integer',
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'split_view' => [
					'description' => __( 'Whether the diffs are rendered side by side.', 'revisions-digest' ),
					'type'        => 'boolean',
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'authors'    => [
					'description' => __( 'Everyone with a change in the period that the current user can see, before the post type and author filters apply.', 'revisions-digest' ),
					'type'        => 'array',
					'context'     => [ 'view' ],
					'readonly'    => true,
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'id'           => [
								'type' => 'integer',
							],
							'display_name' => [
								'type' => 'string',
							],
						],
					],
				],
				'total'      => [
					'description' => __( 'Number of changes across all pages of results.', 'revisions-digest' ),
					'type'        => 'integer',
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'omitted'    => [
					'description' => __( 'Upper bound on the changes left out of the digest because a query reached its limit. Counted for the whole site.', 'revisions-digest' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
			],
		];
	}

	/**
	 * Get the query params for collections.
	 *
	 * Every arg is validated against its schema, so the declared `enum`,
	 * `minimum` and `maximum` are enforced before the callback runs.
	 *
	 * @return array Collection parameters.
	 */
	public function get_collection_params(): array {
		return [
			'period'     => [
				'description'       => __( 'Time period for the digest.', 'revisions-digest' ),
				'type'              => 'string',
				'default'           => Digest::PERIOD_WEEK,
				'enum'              => Digest::PERIODS,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'group_by'   => [
				'description'       => __( 'How to group the results.', 'revisions-digest' ),
				'type'              => 'string',
				'default'           => Digest::GROUP_BY_POST,
				'enum'              => Digest::GROUPINGS,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'page'       => [
				'description'       => __( 'Current page of the collection.', 'revisions-digest' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'per_page'   => [
				'description'       => __( 'Maximum number of items to return per page.', 'revisions-digest' ),
				'type'              => 'integer',
				'default'           => 10,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'post_type'  => [
				'description'       => __( 'Limit results to changes to these post types.', 'revisions-digest' ),
				'type'              => 'array',
				'items'             => [
					'type' => 'string',
					'enum' => Digest::get_post_types(),
				],
				'default'           => [],
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'author'     => [
				'description'       => __( 'Limit results to changes made by these user IDs.', 'revisions-digest' ),
				'type'              => 'array',
				'items'             => [
					'type'    => 'integer',
					'minimum' => 1,
				],
				'default'           => [],
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'split_view' => [
				'description'       => __( 'Render the diffs side by side instead of in one column.', 'revisions-digest' ),
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
		];
	}
}
