<?php
/**
 * Publish approvals from GitHub.
 *
 * The editor approves a story in chat; the desk commits publish/YYYY/MM/DD/<slug>.json:
 *   { "story_path": "stories/2026/12/01/editor-some-slug.json", "approved_by": "...", "approved_at": "..." }
 * On its next run the importer publishes the matching draft. Off unless
 * "Publish approved stories from GitHub" is ticked in Settings → Daily News Importer.
 *
 * Safety:
 * - Only drafts/pending posts that this importer created (matched by _tdn_source_path) are published.
 * - A trashed or already-published post is left alone.
 * - Each approval file is processed once.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDN_Approvals {
	const DONE      = 'tdn_approvals_done';
	const MAX_TRIES = 12; // ~3 hours of 15-minute runs waiting for the draft to be imported

	/**
	 * Apply editor-approved updates: update/YYYY/MM/DD/<name>.json
	 *   { "story_path": "stories/...json", "replace_image": true, "approved_by": "...", "approved_at": "..." }
	 * Re-reads the story JSON and refreshes title, excerpt, body + sources, tags and editor notes
	 * of the matching post (draft or published; status is not changed). Each file runs once.
	 */
	public static function process_updates( $tree ) {
		$s = TDN_GitHub_Importer::get_settings();
		if ( empty( $s['allow_publish'] ) ) {
			return 0;
		}
		$done = get_option( self::DONE, array() );
		$blobs = array();
		foreach ( (array) ( $tree['tree'] ?? array() ) as $item ) {
			if ( 'blob' === ( $item['type'] ?? '' ) ) {
				$blobs[ $item['path'] ?? '' ] = true;
			}
		}
		$n = 0;
		foreach ( array_keys( $blobs ) as $path ) {
			if ( 0 !== strpos( $path, 'update/' ) || '.json' !== substr( $path, -5 ) ) {
				continue;
			}
			if ( isset( $done[ $path ] ) && ! is_int( $done[ $path ] ) ) {
				continue;
			}
			$tries = isset( $done[ $path ] ) ? (int) $done[ $path ] : 0;
			$raw   = TDN_GitHub_Importer::gh_raw( $path );
			$a     = is_wp_error( $raw ) ? null : json_decode( $raw, true );
			$sp    = is_array( $a ) ? (string) ( $a['story_path'] ?? '' ) : '';
			if ( ! preg_match( '#^stories/\d{4}/\d{2}/\d{2}/[A-Za-z0-9._-]+\.json$#', $sp ) ) {
				TDN_GitHub_Importer::log( 'Update ignored (invalid file): ' . $path );
				$done[ $path ] = 'invalid';
				continue;
			}
			$ids = get_posts(
				array(
					'post_type'   => 'post',
					'post_status' => array( 'draft', 'pending', 'future', 'publish', 'private' ),
					'meta_key'    => '_tdn_source_path',
					'meta_value'  => $sp,
					'fields'      => 'ids',
					'numberposts' => 1,
				)
			);
			if ( ! $ids ) {
				$tries++;
				$done[ $path ] = $tries >= self::MAX_TRIES ? 'not-found' : $tries;
				continue;
			}
			$pid   = (int) $ids[0];
			$sraw  = TDN_GitHub_Importer::gh_raw( $sp );
			$story = is_wp_error( $sraw ) ? null : json_decode( $sraw, true );
			if ( ! is_array( $story ) || empty( $story['title'] ) || empty( $story['content_html'] ) ) {
				TDN_GitHub_Importer::log( 'Update failed (story JSON unreadable): ' . $sp );
				$done[ $path ] = $tries + 1;
				continue;
			}
			$res = wp_update_post(
				array(
					'ID'           => $pid,
					'post_title'   => sanitize_text_field( $story['title'] ),
					'post_excerpt' => sanitize_text_field( $story['excerpt'] ?? '' ),
					'post_content' => TDN_GitHub_Importer::build_content( $story ),
				),
				true
			);
			if ( is_wp_error( $res ) ) {
				TDN_GitHub_Importer::log( 'Update failed for #' . $pid . ': ' . $res->get_error_message() );
				$done[ $path ] = $tries + 1;
				continue;
			}
			wp_set_post_tags( $pid, array_map( 'sanitize_text_field', (array) ( $story['tags'] ?? array() ) ) );
			update_post_meta( $pid, '_tdn_editor_notes', sanitize_textarea_field( $story['editor_notes'] ?? '' ) );
			if ( ! empty( $a['replace_image'] ) ) {
				$png = substr( $sp, 0, -5 ) . '.png';
				TDN_GitHub_Importer::replace_photo( $pid, $story, isset( $blobs[ $png ] ) ? $png : '' );
			}
			TDN_GitHub_Importer::log( 'Updated #' . $pid . ' from ' . $path . ': ' . get_the_title( $pid ) );
			$done[ $path ] = 'updated';
			$n++;
		}
		update_option( self::DONE, $done, false );
		return $n;
	}

	public static function process( $tree ) {
		$s = TDN_GitHub_Importer::get_settings();
		if ( empty( $s['allow_publish'] ) ) {
			return 0;
		}
		$done = get_option( self::DONE, array() );
		$n    = 0;
		foreach ( (array) ( $tree['tree'] ?? array() ) as $item ) {
			$path = $item['path'] ?? '';
			if ( 'blob' !== ( $item['type'] ?? '' ) || 0 !== strpos( $path, 'publish/' ) || '.json' !== substr( $path, -5 ) ) {
				continue;
			}
			if ( isset( $done[ $path ] ) && ! is_int( $done[ $path ] ) ) {
				continue; // finished (string status)
			}
			$tries = isset( $done[ $path ] ) ? (int) $done[ $path ] : 0;

			$raw = TDN_GitHub_Importer::gh_raw( $path );
			$a   = is_wp_error( $raw ) ? null : json_decode( $raw, true );
			$sp  = is_array( $a ) ? (string) ( $a['story_path'] ?? '' ) : '';
			if ( ! preg_match( '#^stories/\d{4}/\d{2}/\d{2}/[A-Za-z0-9._-]+\.json$#', $sp ) ) {
				TDN_GitHub_Importer::log( 'Approval ignored (invalid file): ' . $path );
				$done[ $path ] = 'invalid';
				continue;
			}

			$ids = get_posts(
				array(
					'post_type'   => 'post',
					'post_status' => array( 'draft', 'pending', 'future', 'publish', 'trash', 'private' ),
					'meta_key'    => '_tdn_source_path',
					'meta_value'  => $sp,
					'fields'      => 'ids',
					'numberposts' => 1,
				)
			);
			if ( ! $ids ) {
				$tries++;
				if ( $tries >= self::MAX_TRIES ) {
					TDN_GitHub_Importer::log( 'Approval expired, draft never found: ' . $sp );
					$done[ $path ] = 'not-found';
				} else {
					$done[ $path ] = $tries; // retry next run
				}
				continue;
			}
			$pid    = (int) $ids[0];
			$status = get_post_status( $pid );
			if ( 'publish' === $status ) {
				$done[ $path ] = 'already-published';
				continue;
			}
			if ( ! in_array( $status, array( 'draft', 'pending' ), true ) ) {
				TDN_GitHub_Importer::log( 'Approval skipped (post #' . $pid . ' is ' . $status . '): ' . $sp );
				$done[ $path ] = 'skipped-' . $status;
				continue;
			}

			$res = wp_update_post(
				array(
					'ID'            => $pid,
					'post_status'   => 'publish',
					'post_date'     => current_time( 'mysql' ),
					'post_date_gmt' => current_time( 'mysql', true ),
				),
				true
			);
			if ( is_wp_error( $res ) ) {
				TDN_GitHub_Importer::log( 'Publish failed for #' . $pid . ': ' . $res->get_error_message() );
				$done[ $path ] = $tries + 1;
				continue;
			}
			update_post_meta( $pid, '_tdn_approval', sanitize_text_field( $path ) );
			update_post_meta( $pid, '_tdn_approved_by', sanitize_text_field( $a['approved_by'] ?? '' ) );
			TDN_GitHub_Importer::log( 'Published #' . $pid . ' from approval: ' . get_the_title( $pid ) );
			$done[ $path ] = 'published';
			$n++;
		}
		update_option( self::DONE, $done, false );
		return $n;
	}
}
