<?php
/**
 * Loads the site spec — the short markdown description that is the base of the
 * whole site. Everything else is generated on the fly from this.
 *
 * The spec can be one of several bundled presets (presets/*.md), or a custom one
 * stored in an option and edited from the admin settings page. A per-request
 * override (the `spec_type` passed in client_context, set from the `?type=` URL
 * param) lets a visitor switch site type live without touching settings.
 *
 * @package AgentServedSite
 */

namespace AgentServedSite;

defined( 'ABSPATH' ) || exit;

class Site_Spec {

	const OPTION_ACTIVE = 'agent_served_site_active_spec';
	const OPTION_CUSTOM = 'agent_served_site_custom_spec';
	const CUSTOM_SLUG   = 'custom';

	/**
	 * Available presets as slug => human label, discovered from presets/*.md
	 * (label = the file's first H1, or a humanized slug), plus "Custom".
	 *
	 * @return array<string,string>
	 */
	public static function presets(): array {
		$presets = array();
		foreach ( (array) glob( AGENT_SERVED_SITE_PATH . 'presets/*.md' ) as $file ) {
			$slug  = sanitize_key( basename( $file, '.md' ) );
			$label = self::label_from_file( $file, $slug );
			if ( '' !== $slug ) {
				$presets[ $slug ] = $label;
			}
		}
		$presets[ self::CUSTOM_SLUG ] = __( 'Custom', 'agent-served-site' );
		return $presets;
	}

	/**
	 * The configured default spec slug (admin setting), falling back to the first
	 * preset.
	 */
	public static function default_slug(): string {
		$presets = self::presets();
		$active  = sanitize_key( (string) get_option( self::OPTION_ACTIVE, '' ) );
		if ( '' !== $active && isset( $presets[ $active ] ) ) {
			return $active;
		}
		return (string) array_key_first( $presets );
	}

	/**
	 * Resolve a requested slug (e.g. a `?type=` override) against the available
	 * specs, falling back to the configured default when invalid/empty.
	 */
	public static function resolve_slug( ?string $requested ): string {
		$requested = null === $requested ? '' : sanitize_key( $requested );
		$presets   = self::presets();
		if ( '' !== $requested && isset( $presets[ $requested ] ) ) {
			return $requested;
		}
		return self::default_slug();
	}

	/**
	 * Load the spec markdown for the given slug (or the default when null).
	 *
	 * @param string|null $slug Optional spec slug override (validated).
	 */
	public static function load( ?string $slug = null ): string {
		$slug = self::resolve_slug( $slug );

		if ( self::CUSTOM_SLUG === $slug ) {
			$spec = (string) get_option( self::OPTION_CUSTOM, '' );
			if ( '' === trim( $spec ) ) {
				// No custom spec saved yet — fall back to the first preset so the demo still works.
				$first = (string) array_key_first( self::presets() );
				$spec  = self::CUSTOM_SLUG === $first ? '' : self::read_preset( $first );
			}
		} else {
			$spec = self::read_preset( $slug );
		}

		/**
		 * Filter the site spec text used to drive every render.
		 *
		 * @param string $spec The markdown spec.
		 * @param string $slug The resolved spec slug.
		 */
		return (string) apply_filters( 'agent_served_site_spec', $spec, $slug );
	}

	private static function read_preset( string $slug ): string {
		$file = AGENT_SERVED_SITE_PATH . 'presets/' . sanitize_file_name( $slug ) . '.md';
		return is_readable( $file ) ? (string) file_get_contents( $file ) : '';
	}

	private static function label_from_file( string $file, string $slug ): string {
		$contents = is_readable( $file ) ? (string) file_get_contents( $file ) : '';
		if ( preg_match( '/^#\s+(.+)$/m', $contents, $m ) ) {
			return trim( $m[1] );
		}
		return ucwords( str_replace( '-', ' ', $slug ) );
	}
}
