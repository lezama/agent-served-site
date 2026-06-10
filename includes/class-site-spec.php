<?php
/**
 * Loads the site spec — the short markdown description that is the base of the
 * whole site. Everything else is generated on the fly from this.
 *
 * @package AgentServedSite
 */

namespace AgentServedSite;

defined( 'ABSPATH' ) || exit;

class Site_Spec {

	/**
	 * Read the site spec markdown. Filterable so the spec can be swapped at
	 * runtime (e.g. per request, A/B, or from an option) without editing the file.
	 */
	public static function load(): string {
		$file = AGENT_SERVED_SITE_PATH . 'site-spec.md';
		$spec = is_readable( $file ) ? (string) file_get_contents( $file ) : '';

		/**
		 * Filter the site spec text used to drive every render.
		 *
		 * @param string $spec The markdown spec.
		 */
		return (string) apply_filters( 'agent_served_site_spec', $spec );
	}
}
