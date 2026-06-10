<?php
/**
 * Per-session conversation history.
 *
 * agents-api ships no transcript runtime, so the consumer owns history. We keep
 * a bounded list of {role, content} turns in a transient keyed by session_id.
 * To keep token cost sane we store the user events verbatim (they carry the
 * meaningful state: what was clicked, added, submitted) plus a compact note for
 * each assistant render rather than the full HTML.
 *
 * @package AgentServedSite
 */

namespace AgentServedSite;

defined( 'ABSPATH' ) || exit;

class Session_Store {

	const PREFIX   = 'ass_hist_';
	const TTL      = HOUR_IN_SECONDS;
	const MAX_MSGS = 24; // ~12 turns.

	private static function key( string $session_id ): string {
		return self::PREFIX . md5( $session_id );
	}

	/**
	 * @return array<int,array{role:string,content:string}>
	 */
	public static function get( string $session_id ): array {
		if ( '' === $session_id ) {
			return array();
		}
		$history = get_transient( self::key( $session_id ) );
		return is_array( $history ) ? $history : array();
	}

	public static function append( string $session_id, string $role, string $content ): void {
		if ( '' === $session_id || '' === $content ) {
			return;
		}
		$history   = self::get( $session_id );
		$history[] = array(
			'role'    => $role,
			'content' => $content,
		);
		if ( count( $history ) > self::MAX_MSGS ) {
			$history = array_slice( $history, -self::MAX_MSGS );
		}
		set_transient( self::key( $session_id ), $history, self::TTL );
	}
}
