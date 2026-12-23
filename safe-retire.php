<?php
/**
 * Plugin Name:       Safe Retire
 * Description:       Checks known references before posts and pages are moved to Trash. Permanent deletion is not protected.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            WeeTech Solution Pvt Ltd
 * Author URI:        https://www.weetechsolution.com/
 * License:           GPL-2.0-or-later
 * Text Domain:       safe-retire
 */

defined( 'ABSPATH' ) || exit;

final class Safe_Retire {

	const LOG_OPTION = 'safe_retire_log';
	const LOG_MAX    = 200;

	/** @var array<int,array> Reports for operations blocked in this request. */
	private static $blocked = array();
	/** @var array<int,string> One-time overrides (post ID => reason). */
	private static $override = array();

	public static function init() {
		add_filter( 'pre_trash_post', array( __CLASS__, 'guard_trash' ), 5, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_feedback' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'load-edit.php', array( __CLASS__, 'admin_bulk_trash' ) );
		add_action( 'load-post.php', array( __CLASS__, 'admin_single_trash' ) );
	}

	// Guard
	public static function guard_trash( $trash, $post, $previous_status = '' ) {
		if ( $post instanceof WP_Post ) {
			unset( self::$blocked[ $post->ID ] );
		}
		if ( null !== $trash ) {
			return $trash; // Another filter already decided; preserve it.
		}
		return self::decide( $post, 'trash' ) ? $trash : false;
	}

	// Returns true to allow the operation, false to block it.
	private static function decide( $post, $action ) {
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return true;
		}

		if ( isset( self::$override[ $post->ID ] ) ) {
			self::log( $post->ID, $action, 'override', null, self::$override[ $post->ID ] );
			unset( self::$override[ $post->ID ] );
			return true;
		}

		// Always scan at the moment of the action, never from an earlier scan.
		$report = self::scan( $post->ID );

		if ( 'complete' === $report['status'] && 0 === $report['count'] ) {
			self::log( $post->ID, $action, 'allowed', $report );
			return true;
		}

		// Fail closed: references found OR inspection incomplete.
		$report['action']          = $action;
		self::$blocked[ $post->ID ] = $report;
		self::log( $post->ID, $action, 'blocked', $report );
		self::notify( $post, $report, $action );
		return false;
	}

	// One-time, capability-checked override with a required reason.
	public static function allow_once( $post_id, $reason ) {
		if ( '' === trim( (string) $reason ) ) {
			return new WP_Error( 'safe_retire_reason', __( 'A reason is required.', 'safe-retire' ) );
		}
		if ( ! current_user_can( 'delete_post', $post_id ) ) {
			return new WP_Error( 'safe_retire_cap', __( 'Not allowed.', 'safe-retire' ) );
		}
		$reason = sanitize_text_field( $reason );
		if ( '' === trim( $reason ) ) {
			return new WP_Error( 'safe_retire_reason', __( 'A reason is required.', 'safe-retire' ) );
		}
		self::$override[ (int) $post_id ] = $reason;
		return true;
	}

	// Reference scan (one post)
	public static function scan( $post_id, $time_budget = 5.0 ) {
		global $wpdb;
		$start = microtime( true );

		$report = array(
			'post_id'     => (int) $post_id,
			'status'      => 'complete',
			'count'       => 0,
			'truncated'   => false,
			'references'  => array(),
			'checked'     => array(
				__( 'Stored content, including content in Trash: posts, pages, block navigation, templates and template parts; links by URL, ?p= / ?page_id= and core navigation-link IDs', 'safe-retire' ),
				__( 'Classic navigation menus: items pointing to this content, or custom links to its URL', 'safe-retire' ),
			),
			'not_checked' => array(
				__( 'Custom fields and page-builder data (for example Elementor, JetEngine)', 'safe-retire' ),
				__( 'Widgets and Customizer settings', 'safe-retire' ),
				__( 'Theme and plugin code, comments, term descriptions', 'safe-retire' ),
				__( 'Other websites and external backlinks', 'safe-retire' ),
			),
			'error'       => null,
		);

		$post = get_post( $post_id );
		if ( ! $post ) {
			$report['status'] = 'incomplete';
			$report['error']  = __( 'Post not found.', 'safe-retire' );
			return $report;
		}

		try {
			$id         = (int) $post->ID;
			$permalinks = self::permalinks( $post );
			$limit      = 1000;
			if ( ! $permalinks ) {
				throw new RuntimeException( __( 'Could not determine the content URL.', 'safe-retire' ) );
			}

			// 1) Content references. SQL pre-filter, then exact verification in PHP.
			// Boundary-aware patterns keep ID 5 from matching "step=5" or "p=50" and flooding the candidate limit.
			$regexes = array(
				'(^|[^[:alnum:]_])p=' . $id . '([^0-9]|$)',
				'(^|[^[:alnum:]_])page_id=' . $id . '([^0-9]|$)',
				'wp:navigation-[^>]*"id"[[:space:]]*:[[:space:]]*' . $id . '([^0-9]|$)',
			);
			$likes   = array();
			foreach ( $permalinks as $pl ) {
				$rel     = wp_make_link_relative( $pl );
				$likes[] = '%' . $wpdb->esc_like( $pl ) . '%';
				$likes[] = '%' . $wpdb->esc_like( untrailingslashit( $rel ) ) . '%';
				$likes[] = '%' . $wpdb->esc_like( str_replace( '/', '\\/', untrailingslashit( $rel ) ) ) . '%';
			}
			$like_where  = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
			$regex_where = implode( ' OR ', array_fill( 0, count( $regexes ), 'post_content REGEXP %s' ) );
			// Only generated placeholders are interpolated; every value is bound by prepare().
			// Fresh stored-content queries are required at mutation time; cached results can miss new links.
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
					 WHERE ID <> %d
					   AND post_status NOT IN ('auto-draft','inherit')
					   AND post_type NOT IN ('revision','nav_menu_item','attachment')
					   AND ( $like_where OR $regex_where )
					 LIMIT %d",
					array_merge( array( $id ), $likes, $regexes, array( $limit + 1 ) )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->last_error ) {
				throw new RuntimeException( __( 'The content reference query failed.', 'safe-retire' ) );
			}

			foreach ( (array) $rows as $row ) {
				$how = self::content_match( $row->post_content, $id, $permalinks );
				if ( $how ) {
					$report['references'][] = array(
						'source_id'    => (int) $row->ID,
						'source_title' => $row->post_title,
						'source_type'  => $row->post_type,
						'how'          => $how,
					);
				}
			}

			// 2) Classic navigation menu items.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect current menu metadata, not cached results.
			$items = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_title FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = '_menu_item_object_id' AND o.meta_value = %s
					 INNER JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_menu_item_type' AND t.meta_value = 'post_type'
					 WHERE p.post_type = 'nav_menu_item' AND p.post_status IN ('publish','draft')",
					(string) $id
				)
			);
			if ( $wpdb->last_error ) {
				throw new RuntimeException( __( 'The menu object reference query failed.', 'safe-retire' ) );
			}
			$menu_urls = $permalinks;
			foreach ( $permalinks as $url ) {
				$menu_urls[] = wp_make_link_relative( $url );
			}
			$in     = implode( ',', array_fill( 0, count( $menu_urls ), '%s' ) );
			// The IN list contains generated placeholders only; URLs are bound by prepare().
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect current custom-menu metadata.
			$custom = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_title FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = '_menu_item_url' AND u.meta_value IN ($in)
					 WHERE p.post_type = 'nav_menu_item' AND p.post_status IN ('publish','draft')",
					$menu_urls
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			if ( $wpdb->last_error ) {
				throw new RuntimeException( __( 'The custom menu reference query failed.', 'safe-retire' ) );
			}
			$seen = array();
			foreach ( array_merge( (array) $items, (array) $custom ) as $item ) {
				if ( isset( $seen[ $item->ID ] ) ) {
					continue;
				}
				$seen[ $item->ID ] = true;
				$menus = wp_get_object_terms( $item->ID, 'nav_menu', array( 'fields' => 'names' ) );
				if ( is_wp_error( $menus ) ) {
					throw new RuntimeException( __( 'Could not inspect a navigation menu.', 'safe-retire' ) );
				}
				$report['references'][] = array(
					'source_id'    => (int) $item->ID,
					'source_title' => $item->post_title,
					'source_type'  => 'nav_menu_item',
					'how'          => __( 'Classic menu', 'safe-retire' ) . ( $menus ? ': ' . implode( ', ', $menus ) : '' ),
				);
			}

			if ( count( (array) $rows ) > $limit ) {
				$report['truncated'] = true;
				throw new RuntimeException( __( 'The candidate limit was reached; inspection is incomplete.', 'safe-retire' ) );
			}
			if ( ( microtime( true ) - $start ) > $time_budget ) {
				throw new RuntimeException( __( 'Scan time budget exceeded.', 'safe-retire' ) );
			}
		} catch ( Throwable $e ) {
			$report['status'] = 'incomplete';
			$report['error']  = $e->getMessage();
		}

		$report['count']       = count( $report['references'] );
		$report['elapsed_ms']  = (int) round( ( microtime( true ) - $start ) * 1000 );
		return $report;
	}

	// Exact verification of a candidate row. Returns a description or ''.
	private static function content_match( $content, $id, $permalinks ) {
		foreach ( parse_blocks( $content ) as $block ) {
			if ( self::block_references_post( $block, $id ) ) {
				return __( 'Block navigation link (ID)', 'safe-retire' );
			}
		}
		$content = html_entity_decode( str_replace( '\\/', '/', $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		preg_match_all( '~(?:https?:)?//[^\s<>"\'`]+|(?<=["\'=])(?:/|\?)[^\s<>"\']*~i', $content, $matches );
		foreach ( $matches[0] as $url ) {
			foreach ( $permalinks as $permalink ) {
				if ( self::url_matches( $url, $permalink ) ) {
					return __( 'Content link (URL)', 'safe-retire' );
				}
			}
			if ( self::url_matches( $url, add_query_arg( 'p', $id, home_url( '/' ) ) )
				|| self::url_matches( $url, add_query_arg( 'page_id', $id, home_url( '/' ) ) ) ) {
				return __( 'Content link (?p= / ?page_id=)', 'safe-retire' );
			}
		}
		return '';
	}

	private static function block_references_post( $block, $id ) {
		if ( in_array( $block['blockName'], array( 'core/navigation-link', 'core/navigation-submenu' ), true )
			&& isset( $block['attrs']['id'], $block['attrs']['kind'] )
			&& 'post-type' === $block['attrs']['kind']
			&& $id === (int) $block['attrs']['id'] ) {
			return true;
		}
		foreach ( $block['innerBlocks'] as $inner ) {
			if ( self::block_references_post( $inner, $id ) ) {
				return true;
			}
		}
		return false;
	}

	private static function url_matches( $url, $target ) {
		$base = wp_parse_url( home_url( '/' ) );
		$link = wp_parse_url( $url );
		$dest = wp_parse_url( $target );
		if ( false === $link || false === $dest || false === $base ) {
			return false;
		}
		if ( isset( $link['scheme'] ) && ! in_array( strtolower( $link['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host = isset( $link['host'] ) ? $link['host'] : $base['host'];
		$port = isset( $link['host'] ) ? ( $link['port'] ?? null ) : ( $base['port'] ?? null );
		$path = $link['path'] ?? ( $base['path'] ?? '/' );
		if ( strtolower( $host ) !== strtolower( $dest['host'] ?? $base['host'] )
			|| $port !== ( $dest['port'] ?? null )
			|| untrailingslashit( $path ) !== untrailingslashit( $dest['path'] ?? '/' ) ) {
			return false;
		}
		wp_parse_str( $link['query'] ?? '', $query );
		wp_parse_str( $dest['query'] ?? '', $required );
		foreach ( $required as $key => $value ) {
			if ( ! isset( $query[ $key ] ) || $value !== $query[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	// Every URL this content is, or recently was, reachable at. A trashed post has its slug renamed (name__trashed), so the original URL must be rebuilt, otherwise links to the real URL are missed.
	private static function permalinks( WP_Post $post ) {
		$clone = clone $post;
		if ( 'trash' === $post->post_status ) {
			$desired = get_post_meta( $post->ID, '_wp_desired_post_slug', true );
			if ( $desired ) {
				$clone->post_name = $desired;
			}
			$prev               = get_post_meta( $post->ID, '_wp_trash_meta_status', true );
			$clone->post_status = $prev ? $prev : 'publish';
		}
		$urls = array( get_permalink( $clone ) );
		foreach ( (array) get_post_meta( $post->ID, '_wp_old_slug' ) as $old ) {
			$c2            = clone $clone;
			$c2->post_name = $old;
			$urls[]        = get_permalink( $c2 );
		}
		return array_values( array_unique( array_filter( $urls ) ) );
	}

	public static function admin_bulk_trash() {
		// Routing only: these reads decide whether this request is a bulk Trash. The nonce is verified below, before any request data is used or anything is changed.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if ( ! EMPTY_TRASH_DAYS || ! empty( $_REQUEST['filter_action'] ) || ! empty( $_REQUEST['delete_all'] ) ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( '' === $action || '-1' === $action ) {
			$action = isset( $_REQUEST['action2'] ) && is_scalar( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		$screen = get_current_screen();
		if ( 'trash' !== $action || ! $screen || ! in_array( $screen->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}
		check_admin_referer( 'bulk-posts' );
		$ids = array();
		if ( isset( $_REQUEST['post'] ) ) {
			$ids = wp_parse_id_list( (array) wp_unslash( $_REQUEST['post'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; wp_parse_id_list() casts every value to a positive integer.
		}
		if ( ! $ids && isset( $_REQUEST['ids'] ) && is_scalar( $_REQUEST['ids'] ) ) {
			$ids = wp_parse_id_list( sanitize_text_field( wp_unslash( $_REQUEST['ids'] ) ) );
		}
		self::validate_admin_targets( $ids, $screen->post_type );
		$result = self::trash_many( $ids );
		if ( $result['blocked'] || $result['failed'] || $result['locked'] ) {
			self::queue_notice( array( 'bulk' => $result ) );
		}
		self::redirect_to_list( $screen->post_type, $result );
	}

	public static function admin_single_trash() {
		// Routing only: the nonce for this exact post is verified below before anything changes.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! EMPTY_TRASH_DAYS || ! isset( $_REQUEST['action'], $_REQUEST['post'] )
			|| ! is_scalar( $_REQUEST['action'] ) || ! is_scalar( $_REQUEST['post'] )
			|| 'trash' !== sanitize_key( wp_unslash( $_REQUEST['action'] ) ) ) {
			return;
		}
		$id = absint( wp_unslash( $_REQUEST['post'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}
		check_admin_referer( 'trash-post_' . $id );
		self::validate_admin_targets( array( $id ), $post->post_type );
		$result = self::trash_many( array( $id ) );
		if ( $result['failed'] || $result['locked'] ) {
			self::queue_notice( array( 'bulk' => $result ) );
		}
		self::redirect_to_list( $post->post_type, $result );
	}

	private static function validate_admin_targets( $ids, $post_type ) {
		$type = get_post_type_object( $post_type );
		if ( ! $type || ! current_user_can( $type->cap->edit_posts ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these items.', 'safe-retire' ), '', array( 'response' => 403 ) );
		}
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || $post_type !== $post->post_type || ! current_user_can( 'delete_post', $id ) ) {
				wp_die( esc_html__( 'An item no longer exists or you are not allowed to move it to Trash.', 'safe-retire' ), '', array( 'response' => 403 ) );
			}
		}
	}

	// Process independently so a blocked item does not abort the remaining items. Each guard scans at mutation time; no earlier report is reused.
	public static function trash_many( $ids ) {
		$result = array( 'trashed' => array(), 'blocked' => 0, 'failed' => 0, 'locked' => 0 );
		foreach ( wp_parse_id_list( $ids ) as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true )
				|| ! current_user_can( 'delete_post', $id ) || 'trash' === $post->post_status ) {
				++$result['failed'];
				continue;
			}
			if ( wp_check_post_lock( $id ) ) {
				++$result['locked'];
				continue;
			}
			unset( self::$blocked[ $id ] );
			if ( wp_trash_post( $id ) ) {
				$result['trashed'][] = $id;
			} elseif ( isset( self::$blocked[ $id ] ) ) {
				++$result['blocked'];
			} else {
				++$result['failed'];
			}
		}
		return $result;
	}

	private static function redirect_to_list( $post_type, $result ) {
		$url = wp_get_referer();
		if ( ! $url || false === strpos( $url, 'edit.php' ) ) {
			$url = admin_url( 'edit.php' );
		}
		$url = remove_query_arg( array( 'action', 'action2', '_wpnonce', 'trashed', 'untrashed', 'deleted', 'locked', 'ids' ), $url );
		$args = array( 'post_type' => $post_type );
		if ( $result['trashed'] ) {
			$args['trashed'] = count( $result['trashed'] );
			$args['ids']     = implode( ',', $result['trashed'] );
		}
		wp_safe_redirect( add_query_arg( $args, $url ) );
		exit;
	}

	// Feedback and log
	public static function summary( $report ) {
		if ( 'complete' !== $report['status'] ) {
			/* translators: %s: Inspection failure description. */
			return sprintf( __( 'Inspection incomplete (%s). This item was not changed.', 'safe-retire' ), $report['error'] );
		}
		/* translators: %d: Number of referencing items. */
		return sprintf( _n( '%d reference found. This item was not changed.', '%d references found. This item was not changed.', $report['count'], 'safe-retire' ), $report['count'] );
	}

	private static function notify( $post, $report, $action ) {
		/* translators: 1: Post title, 2: Post ID, 3: Inspection summary. */
		$msg = sprintf( __( 'Safe Retire blocked Trash for "%1$s" (ID %2$d): %3$s', 'safe-retire' ), $post->post_title, $post->ID, self::summary( $report ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::warning( $msg );
		}
		if ( is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			$report['references'] = array_slice( $report['references'], 0, 20 );
			self::queue_notice( array( 'post_id' => $post->ID, 'message' => $msg, 'report' => $report ) );
		}
	}

	private static function queue_notice( $notice ) {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$key     = 'safe_retire_notice_' . get_current_user_id();
		$notes   = get_transient( $key );
		$notes   = is_array( $notes ) ? $notes : array();
		$notes[] = $notice;
		set_transient( $key, array_slice( $notes, -200 ), 120 );
	}

	public static function admin_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}
		// Read-only display context; no action or saved state depends on this value.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_status = isset( $_GET['post_status'] ) && is_string( $_GET['post_status'] ) ? sanitize_key( wp_unslash( $_GET['post_status'] ) ) : '';
		if ( 'edit' === $screen->base && ( 'trash' === $post_status || ! EMPTY_TRASH_DAYS ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Safe Retire checks only moves to Trash. Permanent deletion, Empty Trash and automatic trash cleanup are not protected. If WordPress Trash is disabled, Safe Retire cannot protect deletion.', 'safe-retire' ) . '</p></div>';
		}
		$key   = 'safe_retire_notice_' . get_current_user_id();
		$notes = get_transient( $key );
		if ( ! $notes ) {
			return;
		}
		delete_transient( $key );
		$blocked = array();
		foreach ( (array) $notes as $n ) {
			if ( is_string( $n ) ) {
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $n ) . '</p></div>';
				continue;
			}
			if ( isset( $n['bulk'] ) ) {
				$r = $n['bulk'];
				/* translators: 1: Trashed count, 2: Blocked count, 3: Locked count, 4: Failed count. */
				$text = sprintf( __( 'Safe Retire: %1$d moved to Trash; %2$d blocked; %3$d locked; %4$d failed.', 'safe-retire' ), count( $r['trashed'] ), $r['blocked'], $r['locked'], $r['failed'] );
				if ( $r['blocked'] ) {
					$text .= ' ' . __( 'Blocked items still have references and were not moved to Trash.', 'safe-retire' );
				}
				if ( $r['locked'] ) {
					$text .= ' ' . __( 'Locked items are being edited by another user and were not moved to Trash.', 'safe-retire' );
				}
				if ( $r['failed'] ) {
					$text .= ' ' . __( 'Failed items could not be processed; check permissions and other plugins before retrying.', 'safe-retire' );
				}
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
				continue;
			}
			if ( isset( $n['post_id'], $n['report'], $n['message'] ) && current_user_can( 'delete_post', $n['post_id'] ) ) {
				$blocked[] = $n;
			}
		}
		self::render_blocked( $blocked );
	}

	// One notice for all blocked items; the coverage lists are identical, so they are shown once.
	private static function render_blocked( $items ) {
		if ( ! $items ) {
			return;
		}
		echo '<div class="notice notice-warning is-dismissible">';
		foreach ( $items as $n ) {
			$report = $n['report'];
			echo '<p style="margin-bottom:0"><strong>' . esc_html( $n['message'] ) . '</strong></p>';
			if ( ! $report['references'] ) {
				continue;
			}
			echo '<ul style="margin-top:4px;margin-bottom:16px">';
			foreach ( $report['references'] as $ref ) {
				echo '<li>';
				if ( current_user_can( 'edit_post', $ref['source_id'] ) ) {
					$link = get_edit_post_link( $ref['source_id'] );
					if ( $link ) {
						echo '<a href="' . esc_url( $link ) . '">' . esc_html( $ref['source_title'] ) . '</a>';
					} else {
						echo esc_html( $ref['source_title'] );
					}
					echo ' &mdash; ' . esc_html( $ref['how'] );
				} else {
					echo esc_html__( 'A reference exists in content you cannot edit.', 'safe-retire' );
				}
				echo '</li>';
			}
			echo '</ul>';
			if ( $report['count'] > count( $report['references'] ) ) {
				echo '<p>' . esc_html__( 'Only the first 20 reference details are displayed.', 'safe-retire' ) . '</p>';
			}
		}
		$report = $items[0]['report'];
		echo '<details><summary>' . esc_html__( 'Inspection coverage', 'safe-retire' ) . '</summary>';
		echo '<p><strong>' . esc_html__( 'Checked', 'safe-retire' ) . '</strong></p><ul>';
		foreach ( $report['checked'] as $checked ) {
			echo '<li>' . esc_html( $checked ) . '</li>';
		}
		echo '</ul><p><strong>' . esc_html__( 'Not checked', 'safe-retire' ) . '</strong></p><ul>';
		foreach ( $report['not_checked'] as $omitted ) {
			echo '<li>' . esc_html( $omitted ) . '</li>';
		}
		echo '</ul><p>' . esc_html__( 'No references found does not mean safe to delete. Permanent deletion is not protected.', 'safe-retire' ) . '</p></details></div>';
	}

	public static function rest_feedback( $response, $server, $request ) {
		if ( 'DELETE' === $request->get_method() && $response->get_status() >= 400
			&& preg_match( '#^/wp/v2/(?:posts|pages)/(\d+)$#', $request->get_route(), $m )
			&& isset( self::$blocked[ (int) $m[1] ] ) ) {
			$r    = self::$blocked[ (int) $m[1] ];
			$data = array(
				'code'       => 'complete' === $r['status'] ? 'safe_retire_references_found' : 'safe_retire_inspection_incomplete',
				'message'    => self::summary( $r ),
				'data'       => array( 'status' => 409 ),
			);
			$data['safe_retire'] = array(
				'blocked'     => true,
				'summary'     => self::summary( $r ),
				'status'      => $r['status'],
				'references'  => $r['count'],
				'checked'     => $r['checked'],
				'not_checked' => $r['not_checked'],
			);
			$response->set_data( $data );
			$response->set_status( 409 );
		}
		return $response;
	}

	private static function caller() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'wp-cli';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}
		return is_admin() ? 'admin' : 'code';
	}

	private static function log( $post_id, $action, $result, $report = null, $reason = '' ) {
		$log   = get_option( self::LOG_OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'time'   => time(),
			'user'   => get_current_user_id(),
			'post'   => (int) $post_id,
			'action' => $action,
			'result' => $result,
			'caller' => self::caller(),
			'refs'   => $report ? $report['count'] : null,
			'status' => $report ? $report['status'] : null,
			'reason' => $reason,
		);
		update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_MAX ), false );
	}
}

Safe_Retire::init();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/** Inspect a post or page without changing it: wp safe-retire check <id>. */
	WP_CLI::add_command(
		'safe-retire check',
		function ( $args ) {
			if ( empty( $args[0] ) || ! ctype_digit( (string) $args[0] ) || (int) $args[0] < 1 ) {
				WP_CLI::error( __( 'Provide a positive post ID: wp safe-retire check <id>.', 'safe-retire' ) );
			}
			$r = Safe_Retire::scan( (int) $args[0] );
			WP_CLI::line( wp_json_encode( $r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		}
	);
}
