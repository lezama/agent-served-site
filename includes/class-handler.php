<?php
/**
 * The chat runtime for the 'served-site' agent.
 *
 * Registers itself on the canonical `wp_agent_chat_handler` filter, but ONLY
 * claims our slug (priority 5, ahead of any greedy first-wins handler): for any
 * other agent it passes the existing handler through, so this plugin coexists
 * with other agents-api runtimes on the same site.
 *
 * For our slug it assembles the prompt, calls wp-ai-client synchronously, and
 * returns the generated HTML as the canonical agents/chat `reply`.
 *
 * @package AgentServedSite
 */

namespace AgentServedSite;

defined( 'ABSPATH' ) || exit;

class Handler {

	/**
	 * Output token cap per render. A compact page lands well under this; the cap
	 * just bounds worst-case latency/cost. Override the model via
	 * AGENT_SERVED_SITE_MODEL if you want higher-fidelity (slower) output.
	 */
	const MAX_TOKENS = 4000;

	public static function register(): void {
		add_filter(
			'wp_agent_chat_handler',
			static function ( $handler, array $input ) {
				if ( ( $input['agent'] ?? '' ) === SLUG ) {
					return array( __CLASS__, 'handle' );
				}
				return $handler;
			},
			5,
			2
		);
	}

	/**
	 * Handle one render turn.
	 *
	 * @param array<string,mixed> $input Canonical agents/chat input.
	 * @return array<string,mixed>|\WP_Error Canonical agents/chat output.
	 */
	public static function handle( array $input ) {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new \WP_Error(
				'agent_served_site_no_ai_client',
				'wp-ai-client is unavailable. This PoC needs WordPress 7.0+ with an AI provider configured.'
			);
		}

		$session_id = Session_Store::ensure( (string) ( $input['session_id'] ?? '' ) );

		$event_json = (string) ( $input['message'] ?? '' );
		$history    = Session_Store::get_messages( $session_id );
		$messages   = Prompt::messages( $history, $event_json );

		$builder = wp_ai_client_prompt( $messages )
			->using_system_instruction( Prompt::system_instruction() )
			->using_max_tokens( self::MAX_TOKENS );

		$preference = Prompt::model_preference();
		if ( ! empty( $preference ) ) {
			$builder = $builder->using_model_preference( $preference );
		}

		$result = $builder->generate_text_result();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$html  = self::strip_fences( (string) $result->toText() );
		$model = is_array( $preference ) ? ( $preference[1] ?? '' ) : (string) $preference;

		// Persist the turn. User events verbatim (they carry the state) plus a
		// compact note for the render to keep history small.
		$history[] = array(
			'role'    => 'user',
			'content' => $event_json,
		);
		$history[] = array(
			'role'    => 'assistant',
			'content' => self::render_note( $event_json, $html ),
		);
		Session_Store::set_messages( $session_id, $history, array( 'model' => $model ) );

		return array(
			'session_id' => $session_id,
			'reply'      => $html,
			'completed'  => true,
			'metadata'   => array(
				'agent' => SLUG,
				'model' => $model,
			),
		);
	}

	/**
	 * Strip a stray ```html fence if the model wrapped its output despite the
	 * instruction not to.
	 */
	private static function strip_fences( string $html ): string {
		$html = trim( $html );
		$html = (string) preg_replace( '/^```[a-zA-Z]*\s*\n?/', '', $html );
		$html = (string) preg_replace( '/\n?```\s*$/', '', $html );
		return trim( $html );
	}

	/**
	 * Compact assistant-side memory of a render: the event plus the page heading,
	 * so future turns know what was shown without storing the full HTML.
	 */
	private static function render_note( string $event_json, string $html ): string {
		$note = 'Rendered the page for event: ' . $event_json;
		if ( preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', $html, $m ) ) {
			$heading = trim( wp_strip_all_tags( $m[1] ) );
			if ( '' !== $heading ) {
				$note .= ' (heading: "' . $heading . '")';
			}
		}
		return $note;
	}
}
