<?php
/**
 * The shell: a minimal HTML document served at /?served=1 that hosts the
 * agent-rendered content in a sandboxed iframe and ships the client script.
 *
 * @package AgentServedSite
 */

namespace AgentServedSite;

defined( 'ABSPATH' ) || exit;

class Shell {

	const QUERY_VAR = 'served';

	public static function register(): void {
		add_filter(
			'query_vars',
			static function ( array $vars ): array {
				$vars[] = self::QUERY_VAR;
				return $vars;
			}
		);
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ) );
	}

	public static function maybe_render(): void {
		if ( '' === (string) get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		self::render();
		exit;
	}

	private static function render(): void {
		$requested = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( (string) $_GET['type'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only demo selector.
		$active    = Site_Spec::resolve_slug( $requested );

		// Presets as { slug: { label, text } } so the in-page editor can preload
		// any spec's markdown. "custom" carries the saved custom spec (may be empty).
		$specs = array();
		foreach ( Site_Spec::presets() as $slug => $label ) {
			$specs[ $slug ] = array(
				'label' => $label,
				'text'  => Site_Spec::CUSTOM_SLUG === $slug ? (string) get_option( Site_Spec::OPTION_CUSTOM, '' ) : Site_Spec::load( $slug ),
			);
		}

		$config = wp_json_encode(
			array(
				'endpoint' => rest_url( 'agents-api/v1/chat' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'agent'    => SLUG,
				'specType' => $active,
				'specs'    => $specs,
			)
		);

		$css = AGENT_SERVED_SITE_URL . 'assets/shell.css?v=' . VERSION;
		$js  = AGENT_SERVED_SITE_URL . 'assets/shell.js?v=' . VERSION;

		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Agent-Served Site</title>
<link rel="stylesheet" href="<?php echo esc_url( $css ); ?>">
</head>
<body>
<button id="ass-edit" class="ass-edit" type="button">✎ Edit spec</button>

<div id="ass-status" class="ass-status" hidden>
	<span class="ass-spinner" aria-hidden="true"></span>
	<span id="ass-status-text">Loading…</span>
</div>

<iframe id="ass-frame" title="Agent-served content" sandbox="allow-scripts allow-forms allow-same-origin"></iframe>

<div id="ass-modal" class="ass-modal" hidden>
	<div class="ass-modal__panel" role="dialog" aria-modal="true" aria-labelledby="ass-modal-title">
		<header class="ass-modal__head">
			<div>
				<h2 id="ass-modal-title">SITE.md</h2>
				<p class="ass-modal__sub">This spec is the entire site. Edit it, then build — the agent renders every page on the fly from it.</p>
			</div>
			<button id="ass-close" class="ass-modal__close" type="button" aria-label="Close">×</button>
		</header>
		<div class="ass-modal__presets">
			<span class="ass-modal__presets-label">Start from:</span>
			<div id="ass-presets" class="ass-chips"></div>
		</div>
		<textarea id="ass-spec" class="ass-modal__textarea" spellcheck="false" placeholder="# My site&#10;&#10;Describe the brand, pages, and rules…"></textarea>
		<footer class="ass-modal__foot">
			<span class="ass-modal__hint">Tip: keep it short — brand, a few pages/routes, and the rules.</span>
			<button id="ass-build" class="ass-modal__build" type="button">Build site →</button>
		</footer>
	</div>
</div>
<script>window.ASS_CONFIG = <?php echo $config; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode is safe. ?>;</script>
<script src="<?php echo esc_url( $js ); ?>"></script>
</body>
</html>
		<?php
	}
}
