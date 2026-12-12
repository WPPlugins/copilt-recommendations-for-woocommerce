<?php
/**
 * Which edition of the plugin this copy is, and which other installed plugins are the same product (see includes/aicc-identities.php).
 *
 * The private build and the WordPress.org build are two plugin folders that share every saved option. Nothing here deletes, deactivates or changes anything: it only answers
 * questions (own text domain, "is this plugin list entry another copy of us?") and prints one warning notice on the Plugins screen.
 */
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'AICC_Identity' ) ) {
	final class AICC_Identity {

		/** The slug used when the main file name is not one of the known identities (a renamed file in a development checkout). */
		const DEFAULT_SLUG = 'ai-commerce-copilot';

		/** @var array|null */
		private static $all = null;

		/** @return array slug => array( name, text_domain, main_file, guarded_from ) */
		public static function all() {
			if ( null === self::$all ) {
				$list      = require __DIR__ . '/aicc-identities.php';
				self::$all = is_array( $list ) ? $list : array();
			}
			return self::$all;
		}

		/** The slug of THIS copy: its main file name without ".php", when that is a known identity. */
		public static function own_slug( $main_file = '' ) {
			if ( '' === $main_file && defined( 'AICC_PLUGIN_FILE' ) ) {
				$main_file = AICC_PLUGIN_FILE;
			}
			$slug = basename( (string) $main_file, '.php' );
			return isset( self::all()[ $slug ] ) ? $slug : self::DEFAULT_SLUG;
		}

		/** The Text Domain of THIS copy (the same string as its `Text Domain` header and as the last argument of its translation calls). */
		public static function text_domain() {
			$all = self::all();
			return $all[ self::own_slug() ]['text_domain'];
		}

		/**
		 * True when a get_plugins() entry is one of the editions of this plugin. Strict (the default, the rule uninstall.php uses before it keeps or erases data): Name AND Text Domain
		 * are a known pair. Not strict (the duplicate-copy warning, which only informs): the Name alone is enough.
		 */
		public static function is_edition( $data, $strict = true ) {
			if ( ! is_array( $data ) || ! isset( $data['Name'] ) ) {
				return false;
			}
			foreach ( self::all() as $identity ) {
				if ( $identity['name'] === $data['Name'] && ( ! $strict || ( isset( $data['TextDomain'] ) && $identity['text_domain'] === $data['TextDomain'] ) ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Other installed copies (any edition, active or not) from a get_plugins() array: the ONE decision, includes/aicc-other-copies.php, which uninstall.php uses as well. A
		 * listed entry counts when it is a known edition (Name and Text Domain: see $strict) or its folder holds this product's own files (a plugin of an unknown slug); a folder
		 * without a plugin header file is not listed by WordPress and is not a copy.
		 *
		 * @param array  $plugins  plugin basename => header data
		 * @param string $mine     plugin basename of this copy
		 * @param bool   $strict   false: the Name alone identifies an edition (the setup guide's wording only informs)
		 * @return array plugin basename => header data
		 */
		public static function other_copies( $plugins, $mine, $strict = true ) {
			static $detect = null;
			if ( null === $detect ) {
				$detect = require __DIR__ . '/aicc-other-copies.php';
			}
			$root = ( defined( 'WP_PLUGIN_DIR' ) && defined( 'AICC_PLUGIN_DIR' ) ) ? rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) : '';
			return $detect( (array) $plugins, (string) $mine, defined( 'AICC_PLUGIN_DIR' ) ? AICC_PLUGIN_DIR : '', array_values( self::all() ), $root, (bool) $strict );
		}

		/**
		 * Other copies whose uninstall step would erase the shared data (their version is older than the first one that knows both editions) although THIS copy is installed.
		 * A copy whose version cannot be read is listed with the version '' (the warning words it neutrally: nothing is claimed about its age).
		 *
		 * @return array plugin basename => version
		 */
		public static function unsafe_to_delete( $plugins, $mine ) {
			$out = array();
			foreach ( self::other_copies( $plugins, $mine ) as $file => $data ) {
				$version = ( is_array( $data ) && isset( $data['Version'] ) ) ? (string) $data['Version'] : '';
				if ( '' === $version || version_compare( $version, self::guarded_from_for( $data ), '<' ) ) {
					$out[ $file ] = $version;
				}
			}
			return $out;
		}

		/**
		 * The first version of the edition that a plugin list entry belongs to (by its Name) whose uninstall knows both editions. An entry of an UNKNOWN name (a copy found by its files)
		 * gets the EARLIEST of the guarded versions: code at or after the first release that protects the shared data is not "an older version".
		 */
		public static function guarded_from_for( $data ) {
			$earliest = null;
			foreach ( self::all() as $identity ) {
				if ( is_array( $data ) && isset( $data['Name'] ) && $identity['name'] === $data['Name'] ) {
					return $identity['guarded_from'];
				}
				if ( null === $earliest || version_compare( $identity['guarded_from'], $earliest, '<' ) ) {
					$earliest = $identity['guarded_from'];
				}
			}
			return null === $earliest ? '0' : $earliest;
		}

		/** The version from which a copy protects the shared data of the other edition when it is deleted. */
		public static function guarded_from() {
			$all = self::all();
			return $all[ self::own_slug() ]['guarded_from'];
		}

		/** Registers the one notice (Plugins screen, administrators only). */
		public static function init() {
			add_action( 'admin_notices', array( __CLASS__, 'render_delete_warning' ) );
		}

		/**
		 * A warning, only on the Plugins screen, when another copy of this plugin is installed whose deletion would erase the saved settings and the store connection that this
		 * copy uses too (an older edition, before the version that knows both). Nothing is deactivated or deleted for the merchant.
		 */
		public static function render_delete_warning() {
			if ( ! current_user_can( 'activate_plugins' ) || ! function_exists( 'get_current_screen' ) ) {
				return;
			}
			$screen = get_current_screen();
			if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
				return;
			}
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$mine = defined( 'AICC_PLUGIN_FILE' ) ? plugin_basename( AICC_PLUGIN_FILE ) : '';
			$risk = self::unsafe_to_delete( get_plugins(), $mine );
			if ( ! $risk ) {
				return;
			}
			$older   = array();
			$unknown = array();
			foreach ( $risk as $file => $version ) {
				$name = '.' === dirname( $file ) ? basename( $file ) : dirname( $file );
				if ( '' === $version ) {
					$unknown[] = $name;
				} else {
					$older[] = $name;
				}
			}
			if ( $older ) {
				echo '<div class="notice notice-warning"><p>' . esc_html(
					sprintf(
						/* translators: %s: the folder name of the other copy (several are separated by a comma) */
						__( 'Another copy of this plugin is installed in "%s". It is an older version: if you delete it, it also erases the saved settings and the store connection that this copy uses. Deactivate it and leave it installed (do not delete it).', 'copilt-recommendations-for-woocommerce' ),
						implode( '", "', $older )
					)
				) . '</p></div>';
			}
			if ( $unknown ) {
				echo '<div class="notice notice-warning"><p>' . esc_html(
					sprintf(
						/* translators: %s: the folder name of the other copy (several are separated by a comma) */
						__( 'Another copy of this plugin is installed in "%s", and its version could not be read. If you delete it, it may also erase the saved settings and the store connection that this copy uses. Deactivate it and leave it installed (do not delete it).', 'copilt-recommendations-for-woocommerce' ),
						implode( '", "', $unknown )
					)
				) . '</p></div>';
			}
		}
	}
}
