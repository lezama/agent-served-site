<?php
/**
 * Admin settings: pick the default site type (preset) and edit a custom spec.
 * Settings → Agent-Served Site.
 *
 * @package AgentServedSite
 */

namespace AgentServedSite;

defined( 'ABSPATH' ) || exit;

class Admin {

	const PAGE  = 'agent-served-site';
	const GROUP = 'agent_served_site_settings';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	public static function add_page(): void {
		add_options_page(
			__( 'Agent-Served Site', 'agent-served-site' ),
			__( 'Agent-Served Site', 'agent-served-site' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings(): void {
		register_setting(
			self::GROUP,
			Site_Spec::OPTION_ACTIVE,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
				'default'           => '',
			)
		);
		register_setting(
			self::GROUP,
			Site_Spec::OPTION_CUSTOM,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_spec' ),
				'default'           => '',
			)
		);
	}

	public static function sanitize_spec( $value ): string {
		// The spec is plain markdown fed to the model — keep it as text, just bounded.
		return mb_substr( (string) wp_unslash( $value ), 0, 8000 );
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$presets   = Site_Spec::presets();
		$active     = Site_Spec::default_slug();
		$custom     = (string) get_option( Site_Spec::OPTION_CUSTOM, '' );
		$shell_url  = add_query_arg( array( Shell::QUERY_VAR => '1' ), home_url( '/' ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Agent-Served Site', 'agent-served-site' ); ?></h1>
			<p>
				<?php esc_html_e( 'Pick the type of site the agent renders. The whole site is generated on the fly from the selected spec.', 'agent-served-site' ); ?>
				<a href="<?php echo esc_url( $shell_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the live site →', 'agent-served-site' ); ?></a>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ass-active"><?php esc_html_e( 'Site type', 'agent-served-site' ); ?></label></th>
						<td>
							<select id="ass-active" name="<?php echo esc_attr( Site_Spec::OPTION_ACTIVE ); ?>">
								<?php foreach ( $presets as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $active, $slug ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php esc_html_e( 'This is the spec the in-page editor opens with by default. Visitors can edit it live (or load another preset) from the editor, and ?type=<slug> preselects one.', 'agent-served-site' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ass-custom"><?php esc_html_e( 'Custom spec', 'agent-served-site' ); ?></label></th>
						<td>
							<textarea id="ass-custom" name="<?php echo esc_attr( Site_Spec::OPTION_CUSTOM ); ?>" rows="16" class="large-text code" placeholder="# My site&#10;&#10;Describe the brand, pages, and rules…"><?php echo esc_textarea( $custom ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'Used when "Custom" is selected above. Plain markdown — describe what the site is, its brand, pages/routes, and business rules.', 'agent-served-site' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
