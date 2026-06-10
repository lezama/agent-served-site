<?php
/**
 * Plugin Name: Agent-Served Site
 * Description: PoC — a website with no templates. A short site spec drives an agent that renders every page on the fly, reacting to clicks, typing, and navigation. Built on agents-api (canonical agents/chat) + wp-ai-client.
 * Version: 0.1.0
 * Requires at least: 7.0
 * Requires PHP: 8.1
 * Author: Miguel Lezama
 *
 * @package AgentServedSite
 */

namespace AgentServedSite;

defined( 'ABSPATH' ) || exit;

const SLUG    = 'served-site';
const VERSION = '0.1.0';

define( 'AGENT_SERVED_SITE_PATH', plugin_dir_path( __FILE__ ) );
define( 'AGENT_SERVED_SITE_URL', plugin_dir_url( __FILE__ ) );

/**
 * Model preference. Override with the AGENT_SERVED_SITE_MODEL constant in
 * wp-config.php. Accepts a bare model id ("claude-...") or "provider:model".
 * Default targets a model the installed Anthropic provider actually exposes,
 * so wp-ai-client does not silently fall back to a different (pricier) model.
 */
if ( ! defined( 'AGENT_SERVED_SITE_MODEL' ) ) {
	// Haiku 4.5 renders a full page in ~8s vs ~35s for Sonnet (~2.2x faster
	// throughput + more concise output) with quality fine for this PoC. Use the
	// exact dated id: the 'claude-haiku-4-5' alias silently falls back to a
	// default model. Override with the constant for higher-fidelity (slower) output,
	// e.g. 'anthropic:claude-sonnet-4-6'.
	define( 'AGENT_SERVED_SITE_MODEL', 'anthropic:claude-haiku-4-5-20251001' );
}

require_once AGENT_SERVED_SITE_PATH . 'includes/class-site-spec.php';
require_once AGENT_SERVED_SITE_PATH . 'includes/class-session-store.php';
require_once AGENT_SERVED_SITE_PATH . 'includes/class-prompt.php';
require_once AGENT_SERVED_SITE_PATH . 'includes/class-handler.php';
require_once AGENT_SERVED_SITE_PATH . 'includes/class-shell.php';
require_once AGENT_SERVED_SITE_PATH . 'includes/class-admin.php';

add_action(
	'init',
	static function (): void {
		Handler::register();
		Shell::register();
	}
);

if ( is_admin() ) {
	Admin::register();
}

/**
 * Use the agents-api conversation store for session history. The substrate ships
 * a CPT-backed store but leaves it opt-in; enable it so a bare agents-api install
 * persists transcripts. A host that registers its own store still wins. If no
 * store ends up registered, Session_Store falls back to a transient.
 */
add_filter( 'agents_api_enable_default_conversation_store', '__return_true' );

/**
 * Generating a full styled page in one synchronous call takes longer than the
 * default request timeout. Raise it so a render completes (no streaming in v1).
 */
add_filter(
	'wp_ai_client_default_request_timeout',
	static function ( $timeout ) {
		return max( (float) $timeout, 180.0 );
	}
);

/**
 * The AI request runs through WordPress' HTTP API (WP_AI_Client_HTTP_Client →
 * wp_remote_*). Without streaming, no bytes flow until the model finishes (~30s
 * for a full page), which trips cURL's low-speed abort (CURLE_OPERATION_TIMEDOUT,
 * "less than N bytes/sec for 30s"). Disable the low-speed guard and give a
 * generous absolute timeout — scoped to the Anthropic endpoint only.
 */
add_action(
	'http_api_curl',
	static function ( $handle, $args = array(), $url = '' ): void {
		if ( is_string( $url ) && str_contains( $url, 'api.anthropic.com' ) ) {
			curl_setopt( $handle, CURLOPT_LOW_SPEED_LIMIT, 0 );
			curl_setopt( $handle, CURLOPT_LOW_SPEED_TIME, 0 );
			curl_setopt( $handle, CURLOPT_TIMEOUT, 180 );
		}
	},
	10,
	3
);

/**
 * Open public access ONLY for our agent slug. The canonical agents/chat gate
 * defaults to manage_options; this PoC serves anonymous visitors, so we widen
 * it just for 'served-site' and leave every other agent untouched.
 *
 * SECURITY NOTE: this intentionally bypasses auth for our slug. The agent's
 * HTML output is injected into the page (XSS by design — it's the point of the
 * PoC). Do not ship this pattern to production without an output policy.
 */
add_filter(
	'agents_chat_permission',
	static function ( bool $allowed, array $input ): bool {
		return ( ( $input['agent'] ?? '' ) === SLUG ) ? true : $allowed;
	},
	10,
	2
);
