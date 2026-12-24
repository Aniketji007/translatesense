<?php
/**
 * Theme and plugin string discovery and persistent Polylang registration.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Polylang;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Orchestrates source resolution, bounded scanning, deduplication, Polylang comparison,
 * preview pagination, and persistent registration via pll_register_string().
 */
class Polylang_String_Discovery {

	/**
	 * Non-autoloaded option storing persisted discovered strings and source scan metadata.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'translatesense_discovered_strings';

	/**
	 * Option schema version.
	 *
	 * @var int
	 */
	const OPTION_VERSION = Polylang_String_Registry::SCHEMA_VERSION;

	/**
	 * Transient holding a short-lived snapshot of existing Polylang string hashes
	 * captured on the mlang_strings admin screen (since REST requests skip PLL_Admin_Base).
	 *
	 * @var string
	 */
	const KNOWN_HASHES_TRANSIENT = 'ts_pll_known_hashes';

	/**
	 * Group prefix used when registering discovered strings in Polylang.
	 *
	 * @var string
	 */
	const GROUP_PREFIX = 'TranslateSense: ';

	/**
	 * Maximum single source file size in bytes (512 KB).
	 *
	 * @var int
	 */
	const MAX_FILE_SIZE = 524288;

	/**
	 * Maximum `.pot` template file size in bytes (5 MB).
	 *
	 * @var int
	 */
	const MAX_POT_FILE_SIZE = 5242880;

	/**
	 * Maximum number of files scanned per source.
	 *
	 * @var int
	 */
	const MAX_FILES_PER_SOURCE = 2000;

	/**
	 * Maximum wall-clock seconds spent scanning a single source request.
	 *
	 * @var int
	 */
	const MAX_SCAN_SECONDS = 90;

	/**
	 * Allowed file extensions lookup map for O(1) checks.
	 *
	 * @var array<string, bool>
	 */
	const ALLOWED_EXTENSIONS_MAP = array(
		// PHP files.
		'php'   => true,
		'inc'   => true,
		'phtml' => true,
		'php5'  => true,
		'php7'  => true,

		// JavaScript files.
		'js'    => true,
		'jsx'   => true,
		'mjs'   => true,
		'cjs'   => true,

		// TypeScript files.
		'ts'    => true,
		'tsx'   => true,
	);

	/**
	 * Directory names excluded from scanning lookup map for O(1) checks.
	 *
	 * @var array<string, bool>
	 */
	const EXCLUDED_DIRS_MAP = array(
		'vendor'           => true,
		'node_modules'     => true,
		'lib'              => true,
		'libs'             => true,
		'library'          => true,
		'libraries'        => true,
		'bower_components' => true,
		'third-party'      => true,
		'third_party'      => true,
		'build'            => true,
		'dist'             => true,
		'cache'            => true,
		'languages'        => true,
		'tests'            => true,
		'test'             => true,
		'__tests__'        => true,
		'__mocks__'        => true,
		'.git'             => true,
		'.github'          => true,
		'.svn'             => true,
	);

	/**
	 * Initialize admin hooks to re-register persisted strings with Polylang.
	 */
	public static function init(): void {
		// Priority 20 ensures Polylang is initialized before re-registering strings.
		add_action( 'admin_init', array( __CLASS__, 'register_persisted_strings' ), 20 );
	}

	/**
	 * Read the normalized domain-keyed discovery store via Polylang_String_Registry.
	 *
	 * @return array
	 */
	public static function get_store(): array {
		return Polylang_String_Registry::get_store();
	}

	/**
	 * Re-register persisted discovered strings with Polylang only on the
	 * mlang_strings admin screen (avoids loading the option on other admin pages).
	 */
	public static function register_persisted_strings(): void {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'admin.php' !== $pagenow || 'mlang_strings' !== $page ) {
			return;
		}

		if ( ! Polylang_Bridge::is_polylang_active() || ! function_exists( 'pll_register_string' ) ) {
			return;
		}

		$store = Polylang_String_Registry::get_store();
		if ( empty( $store ) ) {
			return;
		}

		foreach ( $store as $bucket ) {
			if ( empty( $bucket['strings'] ) ) {
				continue;
			}
			foreach ( $bucket['strings'] as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['string'] ) || ! is_string( $entry['string'] ) ) {
					continue;
				}

				$name      = ! empty( $entry['name'] ) ? (string) $entry['name'] : 'ts_' . substr( md5( $entry['string'] ), 0, 12 );
				$group     = Polylang_String_Registry::get_group_name( isset( $entry['group_id'] ) ? (int) $entry['group_id'] : 0 );
				$multiline = ! empty( $entry['multiline'] );

				pll_register_string( $name, $entry['string'], $group, $multiline );
			}
		}
	}

	/**
	 * Snapshot currently registered Polylang string hashes when visiting mlang_strings.
	 *
	 * Gives REST /scan and /register visibility into strings registered by other
	 * plugins/themes during admin requests.
	 */
	public static function snapshot_registered_hashes(): void {
		if ( ! class_exists( '\PLL_Admin_Strings' ) ) {
			return;
		}

		$registered = \PLL_Admin_Strings::get_strings();
		$map        = array();

		if ( is_array( $registered ) ) {
			foreach ( $registered as $hash => $entry ) {
				$map[ (string) $hash ] = isset( $entry['context'] ) ? (string) $entry['context'] : '';
			}
		}

		$existing = get_transient( self::KNOWN_HASHES_TRANSIENT );
		if ( is_array( $existing ) && $existing === $map ) {
			return;
		}

		set_transient( self::KNOWN_HASHES_TRANSIENT, $map, 900 );
	}

	/**
	 * Return the combined known Polylang string hash map (snapshot + live admin + persisted option).
	 *
	 * @return array<string, string> Map of md5_hash => group/context name.
	 */
	private static function get_known_registered_hashes(): array {
		$known = array();

		// 1. Live admin registry if available in the current request.
		if ( class_exists( '\PLL_Admin_Strings' ) && function_exists( 'PLL' ) && PLL() instanceof \PLL_Admin_Base ) {
			foreach ( \PLL_Admin_Strings::get_strings() as $hash => $entry ) {
				$known[ (string) $hash ] = isset( $entry['context'] ) ? (string) $entry['context'] : '';
			}
		}

		// 2. Snapshot captured on the mlang_strings admin screen (covers REST requests).
		$snapshot = get_transient( self::KNOWN_HASHES_TRANSIENT );
		if ( is_array( $snapshot ) ) {
			foreach ( $snapshot as $hash => $group ) {
				if ( ! isset( $known[ $hash ] ) ) {
					$known[ (string) $hash ] = (string) $group;
				}
			}
		}

		// 3. Always include strings persisted by TranslateSense itself.
		$persisted_hashes = Polylang_String_Registry::get_known_hashes();
		foreach ( $persisted_hashes as $hash => $group ) {
			if ( ! isset( $known[ $hash ] ) ) {
				$known[ $hash ] = $group;
			}
		}

		return $known;
	}

	/**
	 * Resolve all installed plugins and themes with safe server-side IDs and metadata.
	 *
	 * Never returns filesystem paths to the client.
	 *
	 * @return array<string, array>
	 */
	public static function get_sources_map(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// Compute counts and latest scan timestamps in ONE O(N) pass.
		$source_counts       = Polylang_String_Registry::get_source_counts();
		$source_last_scanned = Polylang_String_Registry::get_source_last_scanned();

		$active_plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$network_active = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
			$active_plugins = array_merge( $active_plugins, $network_active );
		}
		$active_plugins_map = array_fill_keys( $active_plugins, true );

		$active_stylesheet = get_stylesheet();
		$active_template   = get_template();
		$sources           = array();

		// Plugins.
		foreach ( get_plugins() as $plugin_file => $data ) {
			$dir_name = dirname( $plugin_file );
			$is_file  = ( '.' === $dir_name );
			$slug     = $is_file
				? sanitize_key( pathinfo( $plugin_file, PATHINFO_FILENAME ) )
				: sanitize_key( $dir_name );
			$root     = $is_file
				? WP_PLUGIN_DIR . '/' . $plugin_file
				: WP_PLUGIN_DIR . '/' . $dir_name;

			$id = 'plugin:' . $plugin_file;

			$sources[ $id ] = array(
				'id'               => $id,
				'type'             => 'plugin',
				'slug'             => '' !== $slug ? $slug : 'plugin',
				'name'             => isset( $data['Name'] ) ? wp_strip_all_tags( (string) $data['Name'] ) : $plugin_file,
				'version'          => isset( $data['Version'] ) ? sanitize_text_field( (string) $data['Version'] ) : '',
				'active'           => isset( $active_plugins_map[ $plugin_file ] ),
				'text_domain'      => isset( $data['TextDomain'] ) ? sanitize_text_field( (string) $data['TextDomain'] ) : '',
				'last_scanned'     => $source_last_scanned[ $id ] ?? 0,
				'registered_count' => $source_counts[ $id ] ?? 0,
				'_root'            => $root,
				'_is_single_file'  => $is_file,
				'_allowed_base'    => WP_PLUGIN_DIR,
			);
		}

		// Themes.
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$slug = sanitize_key( (string) $stylesheet );
			$id   = 'theme:' . $stylesheet;

			$sources[ $id ] = array(
				'id'               => $id,
				'type'             => 'theme',
				'slug'             => '' !== $slug ? $slug : 'theme',
				'name'             => wp_strip_all_tags( (string) $theme->get( 'Name' ) ),
				'version'          => sanitize_text_field( (string) $theme->get( 'Version' ) ),
				'active'           => ( $stylesheet === $active_stylesheet || $stylesheet === $active_template ),
				'text_domain'      => sanitize_text_field( (string) $theme->get( 'TextDomain' ) ),
				'last_scanned'     => $source_last_scanned[ $id ] ?? 0,
				'registered_count' => $source_counts[ $id ] ?? 0,
				'_root'            => $theme->get_stylesheet_directory(),
				'_is_single_file'  => false,
				'_allowed_base'    => dirname( $theme->get_stylesheet_directory() ),
			);
		}

		return $sources;
	}

	/**
	 * Return public-safe source list (strips internal filesystem paths).
	 *
	 * @return array{plugins:array, themes:array}
	 */
	public static function get_sources(): array {
		$plugins = array();
		$themes  = array();

		foreach ( self::get_sources_map() as $source ) {
			unset( $source['_root'], $source['_is_single_file'], $source['_allowed_base'] );
			if ( 'plugin' === $source['type'] ) {
				$plugins[] = $source;
			} else {
				$themes[] = $source;
			}
		}

		usort(
			$plugins,
			static function ( array $a, array $b ): int {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		usort(
			$themes,
			static function ( array $a, array $b ): int {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		return array(
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	/**
	 * Scan a single server-validated source and return deduplicated candidates directly.
	 *
	 * Stateless: does not write scan results to transients or wp_options. Each new candidate
	 * carries an HMAC signature bound to the current user so register_selected() can reject
	 * any client-modified string, domain, or source metadata.
	 *
	 * @param string $source_id Installed source ID (plugin:... or theme:...).
	 * @return array|WP_Error
	 */
	public static function scan_source( string $source_id ) {
		$sources = self::get_sources_map();
		if ( ! isset( $sources[ $source_id ] ) ) {
			return new WP_Error(
				'invalid_source',
				__( 'Selected plugin or theme was not found.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$source       = $sources[ $source_id ];
		$known_hashes = self::get_known_registered_hashes();

		$files_result = self::find_source_files( $source );
		$started_at   = microtime( true );
		$raw_items    = array();
		$warnings     = $files_result['warnings'];
		$files_done   = 0;
		$truncated    = $files_result['truncated'];

		foreach ( $files_result['files'] as $file_entry ) {
			if ( ( microtime( true ) - $started_at ) >= self::MAX_SCAN_SECONDS ) {
				$truncated  = true;
				$warnings[] = __( 'Scan time limit reached for this source; some files were skipped.', 'translatesense' );
				break;
			}

			$extracted = Polylang_String_Extractor::extract_from_file(
				$file_entry['abs'],
				$file_entry['rel'],
				$source
			);
			foreach ( $extracted as $item ) {
				$raw_items[] = $item;
			}
			++$files_done;
		}

		// Merge strings from root-level languages/*.pot or language/*.pot files when present.
		foreach ( self::find_pot_files( $source ) as $pot_entry ) {
			if ( ( microtime( true ) - $started_at ) >= self::MAX_SCAN_SECONDS ) {
				$truncated  = true;
				$warnings[] = __( 'Scan time limit reached for this source; some files were skipped.', 'translatesense' );
				break;
			}

			$extracted = Polylang_String_Extractor::extract_from_pot_file(
				$pot_entry['abs'],
				$pot_entry['rel'],
				$source
			);
			foreach ( $extracted as $item ) {
				$raw_items[] = $item;
			}
			++$files_done;
		}

		$items = self::deduplicate_and_sign( $raw_items, $known_hashes, $source );

		return array(
			'source_id'     => $source_id,
			'source_name'   => $source['name'],
			'files_scanned' => $files_done,
			'truncated'     => $truncated,
			'warnings'      => $warnings,
			'items'         => $items,
		);
	}

	/**
	 * Safely locate eligible source files inside a validated plugin or theme root.
	 *
	 * @param array $source Internal source entry from get_sources_map().
	 * @return array{files:array, warnings:string[], truncated:bool}
	 */
	private static function find_source_files( array $source ): array {
		$files    = array();
		$warnings = array();
		$truncate = false;

		$allowed_base = realpath( (string) $source['_allowed_base'] );
		$root_real    = realpath( (string) $source['_root'] );

		if ( false === $allowed_base || false === $root_real ) {
			$warnings[] = __( 'Source path could not be resolved safely.', 'translatesense' );
			return array(
				'files'     => array(),
				'warnings'  => $warnings,
				'truncated' => false,
			);
		}

		$base_prefix = rtrim( $allowed_base, '/\\' ) . DIRECTORY_SEPARATOR;

		if ( ! empty( $source['_is_single_file'] ) ) {
			if ( 0 !== strpos( $root_real, $base_prefix ) || is_link( (string) $source['_root'] ) ) {
				$warnings[] = __( 'Single-file plugin rejected by path safety check.', 'translatesense' );
				return array(
					'files'     => array(),
					'warnings'  => $warnings,
					'truncated' => false,
				);
			}

			if ( is_file( $root_real ) && is_readable( $root_real ) ) {
				$size = filesize( $root_real );
				if ( false !== $size && $size <= self::MAX_FILE_SIZE ) {
					$files[] = array(
						'abs' => $root_real,
						'rel' => basename( $root_real ),
					);
				}
			}

			return array(
				'files'     => $files,
				'warnings'  => $warnings,
				'truncated' => false,
			);
		}

		$root_prefix = rtrim( $root_real, '/\\' ) . DIRECTORY_SEPARATOR;
		if ( 0 !== strpos( $root_prefix, $base_prefix ) ) {
			$warnings[] = __( 'Source directory rejected by path safety check.', 'translatesense' );
			return array(
				'files'     => array(),
				'warnings'  => $warnings,
				'truncated' => false,
			);
		}

		try {
			$dir_iterator = new RecursiveDirectoryIterator(
				$root_real,
				FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO
			);

			// Prune excluded directories and symlinks before descending into them.
			$filter_iterator = new RecursiveCallbackFilterIterator(
				$dir_iterator,
				static function ( $file_info ): bool {
					if ( $file_info->isLink() ) {
						return false;
					}
					if ( $file_info->isDir() ) {
						return ! isset( self::EXCLUDED_DIRS_MAP[ strtolower( $file_info->getFilename() ) ] );
					}
					return true;
				}
			);

			$iterator = new RecursiveIteratorIterator(
				$filter_iterator,
				RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $iterator as $file_info ) {
				$pathname = $file_info->getPathname();

				if ( $file_info->isLink() ) {
					continue;
				}

				if ( $file_info->isDir() ) {
					continue;
				}

				if ( count( $files ) >= self::MAX_FILES_PER_SOURCE ) {
					$truncate   = true;
					$warnings[] = sprintf(
						/* translators: %d: Maximum file count. */
						__( 'Reached maximum limit of %d files for this source.', 'translatesense' ),
						self::MAX_FILES_PER_SOURCE
					);
					break;
				}

				$file_real = realpath( $pathname );
				if ( false === $file_real || 0 !== strpos( $file_real, $root_prefix ) ) {
					continue;
				}

				$rel = str_replace( '\\', '/', substr( $file_real, strlen( $root_prefix ) ) );
				if ( self::is_excluded_relative_path( $rel ) ) {
					continue;
				}

				$ext = strtolower( pathinfo( $file_real, PATHINFO_EXTENSION ) );
				if ( ! isset( self::ALLOWED_EXTENSIONS_MAP[ $ext ] ) ) {
					continue;
				}

				$size = $file_info->getSize();
				if ( $size <= 0 || $size > self::MAX_FILE_SIZE || ! $file_info->isReadable() ) {
					continue;
				}

				$files[] = array(
					'abs' => $file_real,
					'rel' => $rel,
				);
			}
		} catch ( UnexpectedValueException $e ) {
			$warnings[] = __( 'Some subdirectories could not be read and were skipped.', 'translatesense' );
		}

		return array(
			'files'     => $files,
			'warnings'  => $warnings,
			'truncated' => $truncate,
		);
	}

	/**
	 * Safely locate `.pot` template files inside root-level `languages/` or `language/`.
	 *
	 * @param array $source Internal source entry from get_sources_map().
	 * @return array<int, array{abs:string, rel:string}>
	 */
	private static function find_pot_files( array $source ): array {
		if ( ! empty( $source['_is_single_file'] ) ) {
			return array();
		}

		$allowed_base = realpath( (string) $source['_allowed_base'] );
		$root_real    = realpath( (string) $source['_root'] );
		if ( false === $allowed_base || false === $root_real ) {
			return array();
		}

		$base_prefix = rtrim( $allowed_base, '/\\' ) . DIRECTORY_SEPARATOR;
		$root_prefix = rtrim( $root_real, '/\\' ) . DIRECTORY_SEPARATOR;
		if ( 0 !== strpos( $root_prefix, $base_prefix ) ) {
			return array();
		}

		$pot_files = array();
		foreach ( array( 'languages', 'language' ) as $dir_name ) {
			$lang_dir = $root_real . DIRECTORY_SEPARATOR . $dir_name;
			if ( ! is_dir( $lang_dir ) || is_link( $lang_dir ) ) {
				continue;
			}

			$matches = glob( $lang_dir . DIRECTORY_SEPARATOR . '*.pot' );
			if ( ! is_array( $matches ) ) {
				continue;
			}

			foreach ( $matches as $match ) {
				if ( is_link( $match ) || ! is_file( $match ) || ! is_readable( $match ) ) {
					continue;
				}
				$file_real = realpath( $match );
				if ( false === $file_real || 0 !== strpos( $file_real, $root_prefix ) ) {
					continue;
				}
				$size = filesize( $file_real );
				if ( false === $size || $size <= 0 || $size > self::MAX_POT_FILE_SIZE ) {
					continue;
				}
				$pot_files[] = array(
					'abs' => $file_real,
					'rel' => str_replace( '\\', '/', substr( $file_real, strlen( $root_prefix ) ) ),
				);
			}
		}

		return $pot_files;
	}

	/**
	 * Determine whether a relative path falls inside excluded vendor/build/cache directories
	 * or is a minified/generated bundle.
	 *
	 * @param string $relative_path Forward-slash relative path.
	 * @return bool
	 */
	private static function is_excluded_relative_path( string $relative_path ): bool {
		$lower = strtolower( $relative_path );

		if (
			'.min.js' === substr( $lower, -7 )
			|| '.asset.php' === substr( $lower, -10 )
			|| '.map' === substr( $lower, -4 )
		) {
			return true;
		}

		$parts = explode( '/', $lower );
		array_pop( $parts ); // Check directory segments only.

		foreach ( $parts as $segment ) {
			if ( isset( self::EXCLUDED_DIRS_MAP[ $segment ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Deduplicate raw extracted items for one source, classify against known Polylang
	 * registrations, and attach an HMAC token to each new candidate.
	 *
	 * @param array $raw_items    Extracted items from one source.
	 * @param array $known_hashes Map of md5_hash => group/context.
	 * @param array $source       Internal source entry.
	 * @return array
	 */
	private static function deduplicate_and_sign( array $raw_items, array $known_hashes, array $source ): array {
		$items       = array();
		$source_id   = (string) $source['id'];
		$source_slug = (string) $source['slug'];
		$source_name = (string) $source['name'];
		$source_type = (string) $source['type'];

		foreach ( $raw_items as $item ) {
			if ( 'unsupported' === $item['kind'] ) {
				$cid = 'u_' . substr( md5( $source_id . '|' . $item['file'] . '|' . $item['line'] . '|' . $item['function'] ), 0, 14 );
				if ( ! isset( $items[ $cid ] ) ) {
					$items[ $cid ] = array(
						'id'          => $cid,
						'string'      => $item['string'],
						'text_domain' => '',
						'function'    => $item['function'],
						'source_id'   => $source_id,
						'source_slug' => $source_slug,
						'source_name' => $source_name,
						'source_type' => $source_type,
						'file'        => $item['file'],
						'line'        => (int) $item['line'],
						'occurrences' => 1,
						'status'      => 'unsupported',
						'reason'      => $item['reason'],
						'existing_in' => '',
					);
				}
				continue;
			}

			$str_hash = md5( $item['string'] );
			$cid      = 'c_' . substr( md5( $source_id . '|' . $str_hash ), 0, 16 );
			$is_js    = Polylang_String_Extractor::is_js_file( (string) $item['file'] );

			if ( isset( $items[ $cid ] ) ) {
				++$items[ $cid ]['occurrences'];
				if ( $is_js && empty( $items[ $cid ]['is_js'] ) ) {
					$items[ $cid ]['is_js'] = true;
					if ( 'new' === $items[ $cid ]['status'] ) {
						$items[ $cid ]['token'] = self::sign_candidate(
							$source_id,
							$source_slug,
							$items[ $cid ]['string'],
							$items[ $cid ]['text_domain'],
							true
						);
					}
				}
				continue;
			}

			$is_existing = isset( $known_hashes[ $str_hash ] );
			$row         = array(
				'id'          => $cid,
				'hash'        => $str_hash,
				'string'      => $item['string'],
				'text_domain' => $item['text_domain'],
				'function'    => $item['function'],
				'source_id'   => $source_id,
				'source_slug' => $source_slug,
				'source_name' => $source_name,
				'source_type' => $source_type,
				'file'        => $item['file'],
				'line'        => (int) $item['line'],
				'is_js'       => $is_js,
				'occurrences' => 1,
				'status'      => $is_existing ? 'existing' : 'new',
				'reason'      => $is_existing ? __( 'Already registered in Polylang.', 'translatesense' ) : '',
				'existing_in' => $is_existing ? (string) $known_hashes[ $str_hash ] : '',
			);

			if ( ! $is_existing ) {
				$row['token'] = self::sign_candidate( $source_id, $source_slug, $item['string'], $item['text_domain'], $is_js );
			}

			$items[ $cid ] = $row;
		}

		return array_values( $items );
	}

	/**
	 * Generate a user-bound HMAC-SHA256 signature for a discovered candidate.
	 *
	 * @param string $source_id   Installed source ID.
	 * @param string $source_slug Source slug used in Polylang group name.
	 * @param string $text        Exact original string content.
	 * @param string $text_domain Detected text domain.
	 * @param bool   $is_js       Whether candidate originated from a JS file.
	 * @return string
	 */
	private static function sign_candidate( string $source_id, string $source_slug, string $text, string $text_domain, bool $is_js = false ): string {
		$payload = wp_json_encode(
			array(
				get_current_user_id(),
				$source_id,
				$source_slug,
				$text,
				$text_domain,
				$is_js,
			)
		);

		return hash_hmac( 'sha256', is_string( $payload ) ? $payload : '', wp_salt( 'auth' ) );
	}

	/**
	 * Register selected HMAC-verified candidate items by persisting them in normalized
	 * options via Polylang_String_Registry (and registering immediately via
	 * pll_register_string() if running under PLL_Admin_Base).
	 *
	 * @param array $items List of candidate payloads with token.
	 * @return array|WP_Error
	 */
	public static function register_selected( array $items ) {
		if ( empty( $items ) ) {
			return new WP_Error( 'empty_selection', __( 'No strings were selected for registration.', 'translatesense' ), array( 'status' => 400 ) );
		}

		$known_hashes     = self::get_known_registered_hashes();
		$registered_count = 0;
		$existing_count   = 0;
		$skipped_count    = 0;
		$failed_count     = 0;
		$seen_hashes      = array();
		$now              = time();
		$new_hashes       = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				++$failed_count;
				continue;
			}

			$source_id   = isset( $item['source_id'] ) && is_string( $item['source_id'] ) ? sanitize_text_field( $item['source_id'] ) : '';
			$source_slug = isset( $item['source_slug'] ) && is_string( $item['source_slug'] ) ? sanitize_key( $item['source_slug'] ) : '';
			$text        = isset( $item['string'] ) && is_string( $item['string'] ) ? wp_kses_post( $item['string'] ) : '';
			$text_domain = isset( $item['text_domain'] ) && is_string( $item['text_domain'] ) ? sanitize_text_field( $item['text_domain'] ) : '';
			$token       = isset( $item['token'] ) && is_string( $item['token'] ) ? sanitize_text_field( $item['token'] ) : '';
			$is_js       = ! empty( $item['is_js'] );

			if ( '' === $source_id || '' === $token || '' === trim( $text ) ) {
				++$failed_count;
				continue;
			}

			$expected = self::sign_candidate( $source_id, $source_slug, $text, $text_domain, $is_js );
			if ( ! hash_equals( $expected, $token ) ) {
				++$failed_count;
				continue;
			}

			$hash = md5( $text );
			if ( isset( $seen_hashes[ $hash ] ) ) {
				++$skipped_count;
				continue;
			}
			$seen_hashes[ $hash ] = true;

			// Re-check right before writing (prevents duplicates if registered since scan).
			if ( isset( $known_hashes[ $hash ] ) || Polylang_String_Registry::has_hash( $hash ) ) {
				++$existing_count;
				continue;
			}

			$slug   = sanitize_key( $source_slug );
			$group  = self::GROUP_PREFIX . ( '' !== $slug ? $slug : 'source' );
			$domain = sanitize_text_field( $text_domain );

			$record = Polylang_String_Registry::add_string( $hash, $text, $domain, $group, $source_id, $now, $is_js );
			if ( null === $record ) {
				++$existing_count;
				continue;
			}

			$known_hashes[ $hash ] = $group;
			$new_hashes[ $hash ]   = $group;

			if ( function_exists( 'pll_register_string' ) ) {
				pll_register_string( $record['name'], $text, $group, $record['multiline'] );
			}

			++$registered_count;
		}

		if ( $registered_count > 0 ) {
			Polylang_String_Registry::flush();
			$snapshot = get_transient( self::KNOWN_HASHES_TRANSIENT );
			if ( is_array( $snapshot ) ) {
				set_transient( self::KNOWN_HASHES_TRANSIENT, $new_hashes + $snapshot, 900 );
			}
		}

		return array(
			'registered'         => $registered_count,
			'already_registered' => $existing_count,
			'skipped'            => $skipped_count,
			'failed'             => $failed_count,
		);
	}
}
