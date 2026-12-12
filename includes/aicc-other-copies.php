<?php
/**
 * The ONE decision "is this plugin list entry another copy of this product?", shared by the Plugins-screen warning (includes/class-aicc-identity.php), the setup guide's duplicate-copy
 * guidance and uninstall.php (which runs without the plugin loaded: it requires this file from its own folder and gets the callable back, so a copy never depends on the code
 * of another copy that is already loaded).
 *
 * Only entries that WordPress lists (get_plugins(): a folder with a real plugin header file) can be another copy. A folder that merely holds leftover product files and no plugin
 * header is not an installed plugin: it is neither warned about nor does it keep the shared data alive.
 *
 * An entry counts when it is NOT this copy and its file still exists on disk, and either
 *  - its Name and Text Domain are a known pair of includes/aicc-identities.php (with $strict = false: its Name alone), or
 *  - its folder (never the plugins folder itself) holds this product's own files includes/class-aicc-settings.php and includes/class-aicc-orders.php, whatever its name or slug.
 * Nothing is read from another plugin (file_exists and realpath only).
 *
 * Callable signature: ( array $plugins, string $my_file, string $my_dir, array $identities, string $plugin_root, bool $strict = true ): array of plugin basename => header data.
 * An empty $plugin_root means "no file system" (unit tests): only the header rule applies.
 */
defined( 'ABSPATH' ) || exit;

return static function ( array $plugins, $my_file, $my_dir, array $identities, $plugin_root, $strict = true ) {
	$real = static function ( $path ) {
		$r = realpath( $path ); // a symlinked plugin folder resolves to the same path as its target.
		return str_replace( '\\', '/', false === $r ? $path : $r );
	};
	$mine  = ( '' !== (string) $my_dir ) ? $real( $my_dir ) : '';
	$found = array();
	foreach ( $plugins as $file => $data ) {
		$file   = (string) $file;
		$folder = dirname( $file );
		if ( '' !== (string) $plugin_root && ! file_exists( $plugin_root . '/' . $file ) ) {
			continue; // already deleted from disk (a stale cache entry).
		}
		if ( '' !== (string) $my_file && $file === (string) $my_file ) {
			continue; // this copy itself.
		}
		if ( '' !== (string) $plugin_root && '' !== $mine && '.' !== $folder && $real( $plugin_root . '/' . $folder ) === $mine ) {
			continue; // this copy, reached through another path (a symlink).
		}
		$known = false;
		foreach ( $identities as $identity ) {
			if ( ! is_array( $data ) || ! isset( $identity['name'], $identity['text_domain'] ) || ! isset( $data['Name'] ) || $identity['name'] !== $data['Name'] ) {
				continue;
			}
			if ( ! $strict || ( isset( $data['TextDomain'] ) && $identity['text_domain'] === $data['TextDomain'] ) ) {
				$known = true;
				break;
			}
		}
		$structural = '' !== (string) $plugin_root && '.' !== $folder
			&& file_exists( $plugin_root . '/' . $folder . '/includes/class-aicc-settings.php' )
			&& file_exists( $plugin_root . '/' . $folder . '/includes/class-aicc-orders.php' );
		if ( $known || $structural ) {
			$found[ $file ] = $data;
		}
	}
	return $found;
};
