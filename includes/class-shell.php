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
		$config = wp_json_encode(
			array(
				'endpoint' => rest_url( 'agents-api/v1/chat' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'agent'    => SLUG,
			)
		);

		$css = AGENT_SERVED_SITE_URL . 'assets/shell.css?v=' . VERSION;
		$js  = AGENT_SERVED_SITE_URL . 'assets/shell.js?v=' . VERSION;

		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Agent-Served Site</title>
<link rel="stylesheet" href="<?php echo esc_url( $css ); ?>">
</head>
<body>
<div id="ass-status" class="ass-status" hidden>
	<span class="ass-spinner" aria-hidden="true"></span>
	<span id="ass-status-text">Generando…</span>
</div>
<iframe id="ass-frame" title="Agent-served content" sandbox="allow-scripts allow-forms allow-same-origin"></iframe>
<script>window.ASS_CONFIG = <?php echo $config; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode is safe. ?>;</script>
<script src="<?php echo esc_url( $js ); ?>"></script>
</body>
</html>
		<?php
	}
}
