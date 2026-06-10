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

	/**
	 * Abuse caps for a public demo. The chat endpoint is open to anonymous
	 * visitors, so each render is an LLM call on the site's API key — without a
	 * ceiling a bot could drain it. Counts live in short-lived transients.
	 * Override via the matching constants in wp-config.php.
	 */
	const RPM_PER_IP   = 12;   // requests per IP per minute
	const RPH_PER_IP   = 80;   // requests per IP per hour
	const RPD_GLOBAL   = 600;  // total requests per day across all visitors

	/** Max length of a visitor-supplied spec from the in-page editor. */
	const MAX_SPEC_CHARS = 8000;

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

		$limited = self::rate_limit();
		if ( is_wp_error( $limited ) ) {
			// Return a friendly on-brand "limit reached" page rather than an error,
			// so the demo degrades gracefully instead of looking broken.
			return array(
				'session_id' => (string) ( $input['session_id'] ?? wp_generate_uuid4() ),
				'reply'      => self::limit_page( $limited->get_error_message() ),
				'completed'  => true,
				'metadata'   => array( 'agent' => SLUG, 'rate_limited' => true ),
			);
		}

		$session_id = Session_Store::ensure( (string) ( $input['session_id'] ?? '' ) );

		$client_context = is_array( $input['client_context'] ?? null ) ? $input['client_context'] : array();
		$spec_slug      = isset( $client_context['spec_type'] ) ? sanitize_key( (string) $client_context['spec_type'] ) : null;
		// A visitor-supplied spec from the in-page editor (length-bounded). Plain
		// text fed to the model, not rendered as HTML, so no escaping — just a cap.
		$spec_text = isset( $client_context['spec_text'] ) ? mb_substr( (string) $client_context['spec_text'], 0, self::MAX_SPEC_CHARS ) : '';

		$event_json = (string) ( $input['message'] ?? '' );
		$history    = Session_Store::get_messages( $session_id );
		$messages   = Prompt::messages( $history, $event_json );

		$builder = wp_ai_client_prompt( $messages )
			->using_system_instruction( Prompt::system_instruction( $spec_slug, $spec_text ) )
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
	 * Enforce per-IP and global abuse caps using transient counters. Returns a
	 * WP_Error (with a human message) when a limit is hit, true otherwise.
	 *
	 * @return true|\WP_Error
	 */
	private static function rate_limit() {
		$rpm    = (int) ( defined( 'AGENT_SERVED_SITE_RPM_PER_IP' ) ? AGENT_SERVED_SITE_RPM_PER_IP : self::RPM_PER_IP );
		$rph    = (int) ( defined( 'AGENT_SERVED_SITE_RPH_PER_IP' ) ? AGENT_SERVED_SITE_RPH_PER_IP : self::RPH_PER_IP );
		$rpd    = (int) ( defined( 'AGENT_SERVED_SITE_RPD_GLOBAL' ) ? AGENT_SERVED_SITE_RPD_GLOBAL : self::RPD_GLOBAL );
		$ip     = self::client_ip();
		$minute = self::bump( 'ass_rl_m_' . md5( $ip ), MINUTE_IN_SECONDS );
		$hour   = self::bump( 'ass_rl_h_' . md5( $ip ), HOUR_IN_SECONDS );
		$day    = self::bump( 'ass_rl_d_global', DAY_IN_SECONDS );

		if ( $minute > $rpm || $hour > $rph ) {
			return new \WP_Error( 'agent_served_site_rate_limited', 'You are generating pages too quickly. Hold on a moment and try again.' );
		}
		if ( $day > $rpd ) {
			return new \WP_Error( 'agent_served_site_quota', 'This demo has reached its daily generation limit. Come back tomorrow.' );
		}
		return true;
	}

	/**
	 * Increment a transient counter within a window and return the new count.
	 */
	private static function bump( string $key, int $window ): int {
		$count = (int) get_transient( $key );
		++$count;
		set_transient( $key, $count, $window );
		return $count;
	}

	private static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	/**
	 * A friendly on-brand "limit reached" body, shown instead of calling the LLM.
	 */
	private static function limit_page( string $message ): string {
		return '<div style="font-family:system-ui,-apple-system,sans-serif;max-width:560px;margin:14vh auto;padding:2.5rem;text-align:center;color:#1b3a4b">'
			. '<div style="font-size:3rem">⏳</div>'
			. '<h1 style="margin:.5rem 0;font-weight:700">Hold on</h1>'
			. '<p style="font-size:1.1rem;line-height:1.5;color:#475569">' . esc_html( $message ) . '</p>'
			. '</div>';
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
