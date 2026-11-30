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
