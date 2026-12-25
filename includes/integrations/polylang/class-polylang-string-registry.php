<?php
/**
 * Normalized request-level registry for discovered Polylang strings and metadata.
 *
 * Persists metadata in three normalized WordPress options (`_group`, `_domain`, `_source`)
 * plus the domain-keyed main strings option (`translatesense_discovered_strings`), all
 * non-autoloaded. Maintains bidirectional ID <-> value pointers in memory for O(1) lookups
 * and tracks dirty flags so unchanged options are never written back to the database.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Polylang;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Request-local storage & bidirectional metadata pointer manager.
 */
class Polylang_String_Registry {

	/**
	 * Main option storing strings keyed by text domain.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'translatesense_discovered_strings';

	/**
	 * Normalized group registry option (`id => group_name`).
	 *
	 * @var string
	 */
	const GROUP_OPTION = 'translatesense_discovered_strings_group';

	/**
	 * Normalized domain registry option (`id => domain_name`, with ID 0 reserved for '').
	 *
	 * @var string
	 */
	const DOMAIN_OPTION = 'translatesense_discovered_strings_domain';

	/**
	 * Normalized domain-scoped source registry option (`domain_id => [ next_id, items: [ source_id => source_path ] ]`).
	 *
	 * @var string
	 */
	const SOURCE_OPTION = 'translatesense_discovered_strings_source';

	/**
	 * Reserved domain ID for empty text domains (e.g. pll__(), pll_e(), calls without domain).
	 *
	 * @var int
	 */
	const EMPTY_DOMAIN_ID = 0;

	/**
	 * Current schema version stored per domain bucket.
	 *
	 * @var int
	 */
	const SCHEMA_VERSION = 2;

	/**
	 * Loaded group registry (`next_id`, `items`).
	 *
	 * @var array{next_id:int, items:array<int, string>}|null
	 */
	private static $groups = null;

	/**
	 * Bidirectional group pointers.
	 *
	 * @var array<int, string>
	 */
	private static $group_id_to_value = array();

	/**
	 * Bidirectional group pointers.
	 *
	 * @var array<string, int>
	 */
	private static $group_value_to_id = array();

	/**
	 * Loaded domain registry (`next_id`, `items`).
	 *
	 * @var array{next_id:int, items:array<int, string>}|null
	 */
	private static $domains = null;

	/**
	 * Bidirectional domain pointers.
	 *
	 * @var array<int, string>
	 */
	private static $domain_id_to_value = array();

	/**
	 * Bidirectional domain pointers.
	 *
	 * @var array<string, int>
	 */
	private static $domain_value_to_id = array();

	/**
	 * Loaded domain-scoped source registry.
	 *
	 * @var array<int, array{next_id:int, items:array<int, string>}>|null
	 */
	private static $sources = null;

	/**
	 * Bidirectional domain-scoped source pointers.
	 *
	 * @var array<int, array<int, string>>
	 */
	private static $source_id_to_value = array();

	/**
	 * Bidirectional domain-scoped source pointers.
	 *
	 * @var array<int, array<string, int>>
	 */
	private static $source_value_to_id = array();

	/**
	 * Loaded main strings store keyed by text domain.
	 *
	 * @var array<string, array{version:int, sources:array<int, array{last_scanned:int}>, strings:array<string, array>}>|null
	 */
	private static $store = null;

	/**
	 * Dirty flags so only modified options are written on flush().
	 *
	 * @var array<string, bool>
	 */
	private static $dirty = array(
		'group'  => false,
		'domain' => false,
		'source' => false,
		'store'  => false,
	);

	/**
	 * Lazy runtime indexes (never persisted).
	 *
	 * @var array<string, int>|null
	 */
	private static $source_counts = null;

	/**
	 * Source last scanned (lazy populated).
	 *
	 * @var array<string, int>|null
	 */
	private static $source_last_scanned = null;

	/**
	 * Cache for string hashes mapped to their domain key.
	 * Built lazily on first access and never persisted.
	 *
	 * @var array<string, string>|null
	 */
	private static $hash_to_domain = null;

	/**
	 * Cache for JS strings per domain key (lazy-populated and cleared on add).
	 *
	 * @var array<string, array<string, array>>
	 */
	private static $js_strings_cache = array();

	/**
	 * Reset all in-memory state (useful for testing or post-flush isolation).
	 */
	public static function reset(): void {
		self::$groups              = null;
		self::$group_id_to_value   = array();
		self::$group_value_to_id   = array();
		self::$domains             = null;
		self::$domain_id_to_value  = array();
		self::$domain_value_to_id  = array();
		self::$sources             = null;
		self::$source_id_to_value  = array();
		self::$source_value_to_id  = array();
		self::$store               = null;
		self::$source_counts       = null;
		self::$source_last_scanned = null;
		self::$hash_to_domain      = null;
		self::$js_strings_cache    = array();
		self::$dirty               = array(
			'group'  => false,
			'domain' => false,
			'source' => false,
			'store'  => false,
		);
	}

	/**
	 * Invalidate lazy runtime indexes after store mutations.
	 */
	private static function invalidate_indexes(): void {
		self::$source_counts       = null;
		self::$source_last_scanned = null;
		self::$hash_to_domain      = null;
		self::$js_strings_cache    = array();
	}

	/**
	 * Load group registry once and build bidirectional pointers in one loop.
	 */
	private static function ensure_groups_loaded(): void {
		if ( null !== self::$groups ) {
			return;
		}

		$raw   = get_option( self::GROUP_OPTION, array() );
		$items = array();
		$next  = 1;

		if ( is_array( $raw ) ) {
			$raw_items = isset( $raw['items'] ) && is_array( $raw['items'] ) ? $raw['items'] : array();
			foreach ( $raw_items as $id => $value ) {
				$int_id = (int) $id;
				if ( $int_id <= 0 || ! is_string( $value ) || '' === $value ) {
					continue;
				}
				$items[ $int_id ]                   = $value;
				self::$group_id_to_value[ $int_id ] = $value;
				self::$group_value_to_id[ $value ]  = $int_id;
				if ( $int_id >= $next ) {
					$next = $int_id + 1;
				}
			}

			if ( isset( $raw['next_id'] ) && (int) $raw['next_id'] > $next ) {
				$next = (int) $raw['next_id'];
			}
		}

		self::$groups = array(
			'next_id' => $next,
			'items'   => $items,
		);
	}

	/**
	 * Load domain registry once and build bidirectional pointers in one loop.
	 * ID 0 is always reserved for the empty domain ('').
	 */
	private static function ensure_domains_loaded(): void {
		if ( null !== self::$domains ) {
			return;
		}

		$raw   = get_option( self::DOMAIN_OPTION, array() );
		$items = array(
			self::EMPTY_DOMAIN_ID => '',
		);
		$next  = 1;

		self::$domain_id_to_value[ self::EMPTY_DOMAIN_ID ] = '';
		self::$domain_value_to_id['']                      = self::EMPTY_DOMAIN_ID;

		if ( is_array( $raw ) ) {
			$raw_items = isset( $raw['items'] ) && is_array( $raw['items'] ) ? $raw['items'] : array();
			foreach ( $raw_items as $id => $value ) {
				$int_id = (int) $id;
				if ( ! is_string( $value ) ) {
					continue;
				}
				if ( self::EMPTY_DOMAIN_ID === $int_id || '' === $value ) {
					continue;
				}
				if ( $int_id < 1 ) {
					continue;
				}
				$items[ $int_id ]                    = $value;
				self::$domain_id_to_value[ $int_id ] = $value;
				self::$domain_value_to_id[ $value ]  = $int_id;
				if ( $int_id >= $next ) {
					$next = $int_id + 1;
				}
			}

			if ( isset( $raw['next_id'] ) && (int) $raw['next_id'] > $next ) {
				$next = (int) $raw['next_id'];
			}
		}

		self::$domains = array(
			'next_id' => $next,
			'items'   => $items,
		);
	}

	/**
	 * Load domain-scoped source registry once and build bidirectional pointers in one pass.
	 */
	private static function ensure_sources_loaded(): void {
		if ( null !== self::$sources ) {
			return;
		}

		$raw           = get_option( self::SOURCE_OPTION, array() );
		self::$sources = array();

		if ( is_array( $raw ) ) {
			foreach ( $raw as $domain_id => $bucket ) {
				$d_id = (int) $domain_id;
				if ( $d_id < 0 || ! is_array( $bucket ) ) {
					continue;
				}

				$items = array();
				$next  = 1;

				self::$source_id_to_value[ $d_id ] = array();
				self::$source_value_to_id[ $d_id ] = array();

				$raw_items = isset( $bucket['items'] ) && is_array( $bucket['items'] ) ? $bucket['items'] : array();
				foreach ( $raw_items as $source_id => $path ) {
					$s_id = (int) $source_id;
					if ( $s_id <= 0 || ! is_string( $path ) || '' === $path ) {
						continue;
					}
					$items[ $s_id ]                             = $path;
					self::$source_id_to_value[ $d_id ][ $s_id ] = $path;
					self::$source_value_to_id[ $d_id ][ $path ] = $s_id;
					if ( $s_id >= $next ) {
						$next = $s_id + 1;
					}
				}

				if ( isset( $bucket['next_id'] ) && (int) $bucket['next_id'] > $next ) {
					$next = (int) $bucket['next_id'];
				}

				self::$sources[ $d_id ] = array(
					'next_id' => $next,
					'items'   => $items,
				);
			}
		}
	}

	/**
	 * Load main domain-keyed strings store once per request.
	 *
	 * @return array<string, array{version:int, sources:array<int, array{last_scanned:int}>, strings:array<string, array>}>
	 */
	public static function get_store(): array {
		if ( null !== self::$store ) {
			return self::$store;
		}

		$raw         = get_option( self::OPTION_NAME, array() );
		self::$store = array();

		if ( is_array( $raw ) ) {
			foreach ( $raw as $domain_key => $bucket ) {
				if ( ! is_string( $domain_key ) || ! is_array( $bucket ) ) {
					continue;
				}
				self::$store[ $domain_key ] = array(
					'version' => isset( $bucket['version'] ) ? (int) $bucket['version'] : self::SCHEMA_VERSION,
					'sources' => ( isset( $bucket['sources'] ) && is_array( $bucket['sources'] ) ) ? $bucket['sources'] : array(),
					'strings' => ( isset( $bucket['strings'] ) && is_array( $bucket['strings'] ) ) ? $bucket['strings'] : array(),
				);
			}
		}

		return self::$store;
	}

	/**
	 * Return allowed text-domain names using ONLY the tiny domain registry option.
	 * Never loads or deserializes the main strings option.
	 *
	 * @return array<string, bool> Map of domain_name => true (excludes '' and 'default').
	 */
	public static function get_allowed_domains(): array {
		self::ensure_domains_loaded();
		$allowed = array();

		foreach ( self::$domain_id_to_value as $domain ) {
			if ( '' !== $domain && 'default' !== $domain ) {
				$allowed[ $domain ] = true;
			}
		}

		return $allowed;
	}

	/**
	 * Resolve or register a group name, returning its stable numeric ID.
	 *
	 * @param string $group Group name.
	 * @return int
	 */
	public static function register_group( string $group ): int {
		self::ensure_groups_loaded();
		$group = trim( $group );
		if ( '' === $group ) {
			$group = 'TranslateSense';
		}

		if ( isset( self::$group_value_to_id[ $group ] ) ) {
			return self::$group_value_to_id[ $group ];
		}

		$id                                = self::$groups['next_id']++;
		self::$groups['items'][ $id ]      = $group;
		self::$group_id_to_value[ $id ]    = $group;
		self::$group_value_to_id[ $group ] = $id;
		self::$dirty['group']              = true;

		return $id;
	}

	/**
	 * Resolve a group name from its numeric ID in O(1).
	 *
	 * @param int $group_id Group ID.
	 * @return string
	 */
	public static function get_group_name( int $group_id ): string {
		self::ensure_groups_loaded();
		return self::$group_id_to_value[ $group_id ] ?? 'TranslateSense';
	}

	/**
	 * Resolve or register a text domain, returning its stable numeric ID.
	 * Empty domain ('') always maps to EMPTY_DOMAIN_ID (0).
	 *
	 * @param string $domain Text domain.
	 * @return int
	 */
	public static function register_domain( string $domain ): int {
		self::ensure_domains_loaded();
		$domain = trim( $domain );
		if ( '' === $domain ) {
			return self::EMPTY_DOMAIN_ID;
		}

		if ( isset( self::$domain_value_to_id[ $domain ] ) ) {
			return self::$domain_value_to_id[ $domain ];
		}

		$id                                  = self::$domains['next_id']++;
		self::$domains['items'][ $id ]       = $domain;
		self::$domain_id_to_value[ $id ]     = $domain;
		self::$domain_value_to_id[ $domain ] = $id;
		self::$dirty['domain']               = true;

		return $id;
	}

	/**
	 * Look up an existing domain ID without registering it.
	 *
	 * @param string $domain Text domain.
	 * @return int|null
	 */
	public static function get_domain_id( string $domain ): ?int {
		self::ensure_domains_loaded();
		$domain = trim( $domain );
		return self::$domain_value_to_id[ $domain ] ?? null;
	}

	/**
	 * Resolve a text domain name from its numeric ID in O(1).
	 *
	 * @param int $domain_id Domain ID.
	 * @return string
	 */
	public static function get_domain_name( int $domain_id ): string {
		self::ensure_domains_loaded();
		return self::$domain_id_to_value[ $domain_id ] ?? '';
	}

	/**
	 * Resolve or register a source identifier scoped under a domain ID.
	 *
	 * @param int    $domain_id Domain ID.
	 * @param string $source    Source path/identifier (e.g. plugin:foo/bar.php).
	 * @return int
	 */
	public static function register_source( int $domain_id, string $source ): int {
		self::ensure_sources_loaded();
		$source = trim( $source );

		if ( ! isset( self::$sources[ $domain_id ] ) ) {
			self::$sources[ $domain_id ]            = array(
				'next_id' => 1,
				'items'   => array(),
			);
			self::$source_id_to_value[ $domain_id ] = array();
			self::$source_value_to_id[ $domain_id ] = array();
		}

		if ( isset( self::$source_value_to_id[ $domain_id ][ $source ] ) ) {
			return self::$source_value_to_id[ $domain_id ][ $source ];
		}

		$id = self::$sources[ $domain_id ]['next_id']++;
		self::$sources[ $domain_id ]['items'][ $id ]       = $source;
		self::$source_id_to_value[ $domain_id ][ $id ]     = $source;
		self::$source_value_to_id[ $domain_id ][ $source ] = $id;
		self::$dirty['source']                             = true;

		return $id;
	}

	/**
	 * Resolve a source path from its domain ID and domain-scoped source ID in O(1).
	 *
	 * @param int $domain_id Domain ID.
	 * @param int $source_id Source ID scoped to $domain_id.
	 * @return string
	 */
	public static function get_source_path( int $domain_id, int $source_id ): string {
		self::ensure_sources_loaded();
		return self::$source_id_to_value[ $domain_id ][ $source_id ] ?? '';
	}

	/**
	 * Add or skip a discovered string inside its domain bucket using normalized metadata IDs.
	 *
	 * Caller should invoke flush() once after finishing a batch of insertions.
	 *
	 * @param string $hash        md5($text).
	 * @param string $text        Exact original string content.
	 * @param string $domain      Text domain ('' maps to domain_id 0).
	 * @param string $group       Polylang group name.
	 * @param string $source_path Source identifier (e.g. plugin:slug/file.php).
	 * @param int    $timestamp   Scan timestamp.
	 * @param bool   $is_js       Whether the string originated from a JS file.
	 * @return array{name:string, string:string, group_id:int, source_id:int, multiline:bool}|null Null if duplicate.
	 */
	public static function add_string(
		string $hash,
		string $text,
		string $domain,
		string $group,
		string $source_path,
		int $timestamp,
		bool $is_js = false
	): ?array {
		self::get_store();
		self::ensure_hash_index();

		if ( isset( self::$hash_to_domain[ $hash ] ) ) {
			return null;
		}

		$domain_key = trim( $domain );
		$domain_id  = self::register_domain( $domain_key );
		$group_id   = self::register_group( $group );
		$source_id  = self::register_source( $domain_id, $source_path );
		$name       = 'ts_' . substr( $hash, 0, 12 );
		$multiline  = ( false !== strpos( $text, "\n" ) );

		if ( ! isset( self::$store[ $domain_key ] ) ) {
			self::$store[ $domain_key ] = array(
				'version' => self::SCHEMA_VERSION,
				'sources' => array(),
				'strings' => array(),
			);
		}

		$record = array(
			'name'      => $name,
			'string'    => $text,
			'group_id'  => $group_id,
			'source_id' => $source_id,
			'multiline' => $multiline,
		);
		if ( $is_js ) {
			$record['js'] = true;
		}

		self::$store[ $domain_key ]['strings'][ $hash ]      = $record;
		self::$store[ $domain_key ]['sources'][ $source_id ] = array(
			'last_scanned' => $timestamp,
		);

		self::$hash_to_domain[ $hash ] = $domain_key;
		self::$dirty['store']          = true;

		// Keep lazy counters consistent without forcing a full rebuild on every insert.
		self::$source_counts       = null;
		self::$source_last_scanned = null;
		if ( $is_js ) {
			unset( self::$js_strings_cache[ $domain_key ] );
		}

		return $record;
	}

	/**
	 * Build lazy hash -> domain_key index once.
	 */
	private static function ensure_hash_index(): void {
		if ( null !== self::$hash_to_domain ) {
			return;
		}

		$store                = self::get_store();
		self::$hash_to_domain = array();

		foreach ( $store as $domain_key => $bucket ) {
			foreach ( $bucket['strings'] as $hash => $unused ) {
				self::$hash_to_domain[ (string) $hash ] = (string) $domain_key;
			}
		}
	}

	/**
	 * Build lazy per-source counts and latest scan timestamps in ONE O(N) pass.
	 */
	private static function ensure_source_stats(): void {
		if ( null !== self::$source_counts && null !== self::$source_last_scanned ) {
			return;
		}

		$store = self::get_store();
		self::ensure_domains_loaded();
		self::ensure_sources_loaded();

		self::$source_counts       = array();
		self::$source_last_scanned = array();

		foreach ( $store as $domain_key => $bucket ) {
			$domain_id = self::$domain_value_to_id[ $domain_key ] ?? null;
			if ( null === $domain_id ) {
				continue;
			}

			$source_map = self::$source_id_to_value[ $domain_id ] ?? array();

			foreach ( $bucket['sources'] as $source_id => $meta ) {
				$path = $source_map[ (int) $source_id ] ?? '';
				if ( '' === $path || ! is_array( $meta ) ) {
					continue;
				}
				$ts = isset( $meta['last_scanned'] ) ? (int) $meta['last_scanned'] : 0;
				if ( ! isset( self::$source_last_scanned[ $path ] ) || $ts > self::$source_last_scanned[ $path ] ) {
					self::$source_last_scanned[ $path ] = $ts;
				}
			}

			foreach ( $bucket['strings'] as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['source_id'] ) ) {
					continue;
				}
				$path = $source_map[ (int) $entry['source_id'] ] ?? '';
				if ( '' === $path ) {
					continue;
				}
				self::$source_counts[ $path ] = ( self::$source_counts[ $path ] ?? 0 ) + 1;
			}
		}
	}

	/**
	 * Return registered string count per source path (computed in one O(N) pass).
	 *
	 * @return array<string, int>
	 */
	public static function get_source_counts(): array {
		self::ensure_source_stats();
		return self::$source_counts;
	}

	/**
	 * Return latest scan timestamp per source path.
	 *
	 * @return array<string, int>
	 */
	public static function get_source_last_scanned(): array {
		self::ensure_source_stats();
		return self::$source_last_scanned;
	}

	/**
	 * Return map of md5_hash => group name across all persisted discovered strings.
	 *
	 * @return array<string, string>
	 */
	public static function get_known_hashes(): array {
		$store = self::get_store();
		self::ensure_groups_loaded();
		$known = array();

		foreach ( $store as $bucket ) {
			foreach ( $bucket['strings'] as $hash => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$group_id                = isset( $entry['group_id'] ) ? (int) $entry['group_id'] : 0;
				$known[ (string) $hash ] = self::$group_id_to_value[ $group_id ] ?? '';
			}
		}

		return $known;
	}

	/**
	 * Check whether a string hash is already stored.
	 *
	 * @param string $hash md5($text).
	 * @return bool
	 */
	public static function has_hash( string $hash ): bool {
		self::ensure_hash_index();
		return isset( self::$hash_to_domain[ $hash ] );
	}

	/**
	 * Retrieve a single stored string resolved into Polylang's entry format in O(1).
	 *
	 * @param string $hash md5($text).
	 * @return array{name:string, string:string, context:string, multiline:bool}|null
	 */
	public static function get_string_by_hash( string $hash ): ?array {
		self::ensure_hash_index();
		if ( ! isset( self::$hash_to_domain[ $hash ] ) ) {
			return null;
		}

		$domain_key = self::$hash_to_domain[ $hash ];
		$entry      = self::$store[ $domain_key ]['strings'][ $hash ] ?? null;
		if ( ! is_array( $entry ) || empty( $entry['string'] ) || ! is_string( $entry['string'] ) ) {
			return null;
		}

		self::ensure_groups_loaded();
		$group_id = isset( $entry['group_id'] ) ? (int) $entry['group_id'] : 0;

		return array(
			'name'      => ! empty( $entry['name'] ) ? (string) $entry['name'] : 'ts_' . substr( $hash, 0, 12 ),
			'string'    => $entry['string'],
			'context'   => self::$group_id_to_value[ $group_id ] ?? 'TranslateSense',
			'multiline' => ! empty( $entry['multiline'] ),
		);
	}

	/**
	 * Retrieve multiple strings by their md5 hashes in O(K) without rebuilding the full store.
	 *
	 * @param string[] $hashes Requested string hashes.
	 * @return array<string, array{name:string, string:string, context:string, multiline:bool}>
	 */
	public static function get_strings_by_hashes( array $hashes ): array {
		self::ensure_hash_index();
		self::ensure_groups_loaded();
		$out = array();

		foreach ( $hashes as $raw_hash ) {
			$hash = (string) $raw_hash;
			if ( ! isset( self::$hash_to_domain[ $hash ] ) || isset( $out[ $hash ] ) ) {
				continue;
			}

			$domain_key = self::$hash_to_domain[ $hash ];
			$entry      = self::$store[ $domain_key ]['strings'][ $hash ] ?? null;
			if ( ! is_array( $entry ) || empty( $entry['string'] ) || ! is_string( $entry['string'] ) ) {
				continue;
			}

			$group_id     = isset( $entry['group_id'] ) ? (int) $entry['group_id'] : 0;
			$out[ $hash ] = array(
				'name'      => ! empty( $entry['name'] ) ? (string) $entry['name'] : 'ts_' . substr( $hash, 0, 12 ),
				'string'    => $entry['string'],
				'context'   => self::$group_id_to_value[ $group_id ] ?? 'TranslateSense',
				'multiline' => ! empty( $entry['multiline'] ),
			);
		}

		return $out;
	}

	/**
	 * Retrieve all persisted strings (optionally filtered by domain, group_id, or source_id)
	 * resolved into Polylang's entry format.
	 *
	 * @param array{domain?:string, group_id?:int, source_id?:int} $filters Optional filters.
	 * @return array<string, array{name:string, string:string, context:string, multiline:bool}>
	 */
	public static function get_resolved_strings( array $filters = array() ): array {
		$store = self::get_store();
		self::ensure_groups_loaded();

		$filter_domain = isset( $filters['domain'] ) ? trim( (string) $filters['domain'] ) : null;
		$filter_group  = isset( $filters['group_id'] ) ? (int) $filters['group_id'] : null;
		$filter_source = isset( $filters['source_id'] ) ? (int) $filters['source_id'] : null;

		$buckets = null !== $filter_domain
			? ( isset( $store[ $filter_domain ] ) ? array( $filter_domain => $store[ $filter_domain ] ) : array() )
			: $store;

		$out = array();
		foreach ( $buckets as $bucket ) {
			foreach ( $bucket['strings'] as $hash => $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['string'] ) || ! is_string( $entry['string'] ) ) {
					continue;
				}
				$group_id  = isset( $entry['group_id'] ) ? (int) $entry['group_id'] : 0;
				$source_id = isset( $entry['source_id'] ) ? (int) $entry['source_id'] : 0;

				if ( null !== $filter_group && $group_id !== $filter_group ) {
					continue;
				}
				if ( null !== $filter_source && $source_id !== $filter_source ) {
					continue;
				}

				$hash_key         = (string) $hash;
				$out[ $hash_key ] = array(
					'name'      => ! empty( $entry['name'] ) ? (string) $entry['name'] : 'ts_' . substr( $hash_key, 0, 12 ),
					'string'    => $entry['string'],
					'context'   => self::$group_id_to_value[ $group_id ] ?? 'TranslateSense',
					'multiline' => ! empty( $entry['multiline'] ),
				);
			}
		}

		return $out;
	}

	/**
	 * Retrieve JavaScript-origin strings for a single text domain only.
	 * Cached per request per domain; excludes unrelated PHP strings.
	 *
	 * @param string $domain Text domain name.
	 * @return array<string, string> Map of md5_hash => original string text.
	 */
	public static function get_js_strings_for_domain( string $domain ): array {
		$domain = trim( $domain );
		if ( '' === $domain || 'default' === $domain ) {
			return array();
		}

		if ( isset( self::$js_strings_cache[ $domain ] ) ) {
			return self::$js_strings_cache[ $domain ];
		}

		$store   = self::get_store();
		$strings = array();

		if ( isset( $store[ $domain ]['strings'] ) ) {
			foreach ( $store[ $domain ]['strings'] as $hash => $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['js'] ) || empty( $entry['string'] ) || ! is_string( $entry['string'] ) ) {
					continue;
				}
				$strings[ (string) $hash ] = $entry['string'];
			}
		}

		self::$js_strings_cache[ $domain ] = $strings;
		return $strings;
	}

	/**
	 * Persist only registries that changed during this request (all non-autoloaded).
	 */
	public static function flush(): void {
		if ( self::$dirty['group'] && null !== self::$groups ) {
			update_option( self::GROUP_OPTION, self::$groups, false );
			self::$dirty['group'] = false;
		}

		if ( self::$dirty['domain'] && null !== self::$domains ) {
			update_option( self::DOMAIN_OPTION, self::$domains, false );
			self::$dirty['domain'] = false;
		}

		if ( self::$dirty['source'] && null !== self::$sources ) {
			update_option( self::SOURCE_OPTION, self::$sources, false );
			self::$dirty['source'] = false;
		}

		if ( self::$dirty['store'] && null !== self::$store ) {
			update_option( self::OPTION_NAME, self::$store, false );
			self::$dirty['store'] = false;
			self::invalidate_indexes();
		}
	}
}
