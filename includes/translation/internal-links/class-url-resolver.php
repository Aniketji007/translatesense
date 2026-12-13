<?php
/**
 * Resolves site URLs to posts, terms and translated equivalents.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Translation\InternalLinks;

use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use WP_Post;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * URL Resolver.
 * Identifies, categorizes, and translates internal WordPress URLs (Posts, Pages, CPTs, Taxonomies/Terms, Media).
 * Preserves query parameters and URL fragments.
 */
class URL_Resolver {

	/**
	 * Site home URL components for matching.
	 *
	 * @var array
	 */
	protected $home_parts = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$home             = home_url();
		$this->home_parts = (array) wp_parse_url( $home );
	}

	/**
	 * Check whether a URL is internal to this WordPress site.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public function is_internal_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url || 0 === strpos( $url, '#' ) || 0 === strpos( $url, 'javascript:' ) || 0 === strpos( $url, 'mailto:' ) || 0 === strpos( $url, 'tel:' ) ) {
			return false;
		}

		// Relative URL with path or query.
		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			return true;
		}

		if ( 0 === strpos( $url, '?' ) ) {
			return true;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}

		$home_host = $this->home_parts['host'] ?? '';
		if ( empty( $home_host ) ) {
			return false;
		}

		// Exact host match or www/non-www equivalence.
		$url_host  = strtolower( (string) $parts['host'] );
		$home_host = strtolower( (string) $home_host );

		if ( $url_host === $home_host ) {
			return true;
		}

		return preg_replace( '/^www\./i', '', $url_host ) === preg_replace( '/^www\./i', '', $home_host );
	}

	/**
	 * Resolve an internal URL into its translated counterpart if available.
	 * Returns null if the URL is external, unknown, or has no target translation.
	 *
	 * @param string               $url URL.
	 * @param string               $target_language Target language code.
	 * @param Reference_Cache|null $cache Cache data.
	 * @return string|null
	 */
	public function resolve_translated_url( string $url, string $target_language, ?Reference_Cache $cache = null ): ?string {
		if ( ! $cache instanceof Reference_Cache ) {
			$cache = new Reference_Cache();
		}

		$url = trim( $url );
		if ( ! $this->is_internal_url( $url ) ) {
			return null;
		}

		if ( $cache->has_url( $url ) ) {
			$cached = $cache->get_url( $url );
			return is_string( $cached ) ? $cached : null;
		}

		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) ) {
			$cache->set_url( $url, null );
			return null;
		}

		$query_params = array();
		if ( ! empty( $parsed['query'] ) ) {
			if ( function_exists( 'wp_parse_str' ) ) {
				wp_parse_str( $parsed['query'], $query_params );
			} else {
				parse_str( $parsed['query'], $query_params );
			}
		}
		$fragment = ! empty( $parsed['fragment'] ) ? '#' . $parsed['fragment'] : '';

		// Identify the object referenced by this URL.
		$object = $this->resolve_url_object( $url, $parsed, $query_params );
		if ( ! $object ) {
			// If it is an internal URL that contains percent-encoded characters, decode it so it's readable.
			if ( false !== strpos( $url, '%' ) ) {
				$decoded = $this->decode_url( $url );
				if ( $decoded !== $url ) {
					$cache->set_url( $url, $decoded );
					return $decoded;
				}
			}
			$cache->set_url( $url, null );
			return null;
		}

		$translated_url = null;

		if ( 'post' === $object['type'] || 'media' === $object['type'] ) {
			$post_id       = (int) $object['id'];
			$translated_id = 0;

			if ( $cache->has_post( $post_id, $target_language ) ) {
				$translated_id = $cache->get_post( $post_id, $target_language );
			} elseif ( function_exists( 'pll_get_post' ) ) {
				$translated_id = (int) pll_get_post( $post_id, $target_language );
				$cache->set_post( $post_id, $target_language, $translated_id );
			}

			if ( $translated_id > 0 && $translated_id !== $post_id ) {
				$target_post = get_post( $translated_id );
				if ( $target_post instanceof WP_Post && 'trash' !== $target_post->post_status ) {
					$translated_base = get_permalink( $translated_id );
					if ( is_string( $translated_base ) && '' !== $translated_base ) {
						$translated_url = $this->rebuild_url( $translated_base, $query_params, $fragment, array( 'p', 'page_id', 'post_type' ) );
						$orig_path      = $parsed['path'] ?? '';
						if ( '' !== $orig_path && substr( $orig_path, -1 ) !== '/' && empty( $query_params ) && empty( $fragment ) ) {
							$translated_url = rtrim( $translated_url, '/' );
						}
						// Decode percent-encoded Unicode characters (e.g. Hindi, Arabic, Cyrillic)
						// so that URLs appear clean and readable in href and text.
						$translated_url = $this->decode_url( $translated_url );
					}
				}
			} elseif ( $translated_id === $post_id ) {
				// The URL already references the target language post.
				// If it is percent-encoded, provide the clean decoded version.
				$decoded = $this->decode_url( $url );
				if ( $decoded !== $url ) {
					$translated_url = $decoded;
				}
			}
		} elseif ( 'term' === $object['type'] && ! empty( $object['taxonomy'] ) ) {
			$term_id       = (int) $object['id'];
			$taxonomy      = (string) $object['taxonomy'];
			$translated_id = 0;

			if ( $cache->has_term( $term_id, $taxonomy, $target_language ) ) {
				$translated_id = $cache->get_term( $term_id, $taxonomy, $target_language );
			} elseif ( function_exists( 'pll_get_term' ) ) {
				$translated_id = (int) pll_get_term( $term_id, $target_language );
				$cache->set_term( $term_id, $taxonomy, $target_language, $translated_id );
			}

			if ( $translated_id > 0 && $translated_id !== $term_id ) {
				$term_link = get_term_link( $translated_id, $taxonomy );
				if ( is_string( $term_link ) && ! is_wp_error( $term_link ) ) {
					$translated_url = $this->rebuild_url( $term_link, $query_params, $fragment, array( 'cat', 'tag_id', 'tag', $taxonomy ) );
					$orig_path      = $parsed['path'] ?? '';
					if ( '' !== $orig_path && substr( $orig_path, -1 ) !== '/' && empty( $query_params ) && empty( $fragment ) ) {
						$translated_url = rtrim( $translated_url, '/' );
					}
					// Decode percent-encoded Unicode characters for terms as well.
					$translated_url = $this->decode_url( $translated_url );
				}
			} elseif ( $translated_id === $term_id ) {
				$decoded = $this->decode_url( $url );
				if ( $decoded !== $url ) {
					$translated_url = $decoded;
				}
			}
		}

		$cache->set_url( $url, $translated_url );
		return $translated_url;
	}

	/**
	 * Identify whether a URL references a Post, Page, CPT, Taxonomy/Term, or Media.
	 *
	 * @param string $url URL.
	 * @param array  $parsed Parsed.
	 * @param array  $query_params Query params.
	 * @return array|null { 'type' => 'post'|'term'|'media', 'id' => int, 'taxonomy' => string|null }
	 */
	public function resolve_url_object( string $url, array $parsed, array $query_params ): ?array {
		// 1. Direct query-based post resolution
		if ( ! empty( $query_params['p'] ) && is_numeric( $query_params['p'] ) ) {
			$post_id = absint( $query_params['p'] );
			return $this->build_post_object_result( $post_id );
		}

		if ( ! empty( $query_params['page_id'] ) && is_numeric( $query_params['page_id'] ) ) {
			$post_id = absint( $query_params['page_id'] );
			return $this->build_post_object_result( $post_id );
		}

		// 2. Direct query-based taxonomy resolution
		if ( ! empty( $query_params['cat'] ) && is_numeric( $query_params['cat'] ) ) {
			return array(
				'type'     => 'term',
				'id'       => absint( $query_params['cat'] ),
				'taxonomy' => 'category',
			);
		}

		if ( ! empty( $query_params['tag_id'] ) && is_numeric( $query_params['tag_id'] ) ) {
			return array(
				'type'     => 'term',
				'id'       => absint( $query_params['tag_id'] ),
				'taxonomy' => 'post_tag',
			);
		}

		if ( ! empty( $query_params['tag'] ) && is_string( $query_params['tag'] ) ) {
			$term = get_term_by( 'slug', sanitize_title( $query_params['tag'] ), 'post_tag' );
			if ( $term instanceof WP_Term ) {
				return array(
					'type'     => 'term',
					'id'       => (int) $term->term_id,
					'taxonomy' => 'post_tag',
				);
			}
		}

		// 3. Absolute URL for WordPress URL-to-post ID lookup
		$full_url = $this->make_absolute_url( $url );
		$post_id  = function_exists( 'url_to_postid' ) ? url_to_postid( $full_url ) : 0;
		if ( $post_id <= 0 && false !== strpos( $full_url, '%' ) && function_exists( 'url_to_postid' ) ) {
			// Fallback: try decoded URL in case rewrite rules match decoded Unicode slug.
			$post_id = url_to_postid( $this->decode_url( $full_url ) );
		}
		if ( $post_id > 0 ) {
			return $this->build_post_object_result( $post_id );
		}

		// 4. Taxonomy resolution from pretty permalinks
		$term_result = $this->resolve_taxonomy_url( $full_url, $parsed );
		if ( $term_result ) {
			return $term_result;
		}

		return null;
	}

	/**
	 * Build post object result after validating existence.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	protected function build_post_object_result( int $post_id ): ?array {
		if ( $post_id <= 0 ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
			return null;
		}

		return array(
			'type'     => ( 'attachment' === $post->post_type ) ? 'media' : 'post',
			'id'       => $post_id,
			'taxonomy' => null,
		);
	}

	/**
	 * Resolve pretty taxonomy permalinks using registered taxonomy information.
	 * Supports categories, tags, custom taxonomies, and WooCommerce product categories & tags.
	 *
	 * @param string $full_url Full URL.
	 * @param array  $parsed Parsed.
	 * @return array|null
	 */
	protected function resolve_taxonomy_url( string $full_url, array $parsed ): ?array {
		$home_path = isset( $this->home_parts['path'] ) ? trim( (string) $this->home_parts['path'], '/' ) : '';
		$url_path  = isset( $parsed['path'] ) ? trim( (string) $parsed['path'], '/' ) : '';

		if ( '' !== $home_path && 0 === strpos( $url_path, $home_path ) ) {
			$url_path = trim( substr( $url_path, strlen( $home_path ) ), '/' );
		}

		// Strip leading Polylang language prefix segment (e.g. "fr/category/news" -> "category/news").
		if ( '' !== $url_path && function_exists( 'pll_languages_list' ) ) {
			$lang_slugs = (array) pll_languages_list( array( 'fields' => 'slug' ) );
			$segments   = explode( '/', $url_path, 2 );
			if ( ! empty( $segments[0] ) && in_array( $segments[0], $lang_slugs, true ) && isset( $segments[1] ) ) {
				$url_path = trim( $segments[1], '/' );
			}
		}

		if ( '' === $url_path ) {
			return null;
		}

		// Get all public taxonomies.
		$taxonomies = function_exists( 'get_taxonomies' ) ? get_taxonomies( array( 'public' => true ), 'objects' ) : array();
		if ( empty( $taxonomies ) ) {
			return null;
		}

		foreach ( $taxonomies as $taxonomy => $tax_obj ) {
			$slug = $tax_obj->rewrite['slug'] ?? $taxonomy;
			$slug = trim( (string) $slug, '/' );
			if ( '' === $slug ) {
				continue;
			}

			// Path starts with taxonomy rewrite slug (e.g. "category/news" or "product-category/shoes").
			if ( 0 === strpos( $url_path, $slug . '/' ) || $url_path === $slug ) {
				$term_path = trim( substr( $url_path, strlen( $slug ) ), '/' );
				if ( '' === $term_path ) {
					continue;
				}

				// If hierarchical (e.g. parent/child), get the leaf slug.
				$segments  = explode( '/', $term_path );
				$leaf_slug = sanitize_title( end( $segments ) );

				$term = get_term_by( 'slug', $leaf_slug, $taxonomy );
				if ( $term instanceof WP_Term ) {
					return array(
						'type'     => 'term',
						'id'       => (int) $term->term_id,
						'taxonomy' => $taxonomy,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Make a URL absolute using site home URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public function make_absolute_url( string $url ): string {
		if ( 0 === strpos( $url, 'http://' ) || 0 === strpos( $url, 'https://' ) ) {
			return $url;
		}

		$home = rtrim( home_url(), '/' );
		if ( 0 === strpos( $url, '/' ) ) {
			return $home . $url;
		}

		return $home . '/' . $url;
	}

	/**
	 * Recursively rawurlencode query keys and scalar values before rebuilding a URL.
	 *
	 * Prevents wp_parse_str() + add_query_arg() from writing raw decoded HTML
	 * metacharacters (<, >, ", ', `) back into query strings.
	 *
	 * @param array $params Query parameter array.
	 * @return array
	 */
	protected function encode_query_params( array $params ): array {
		$encoded = array();
		foreach ( $params as $key => $value ) {
			$encoded_key = is_string( $key ) ? rawurlencode( $key ) : $key;
			if ( is_array( $value ) ) {
				$encoded[ $encoded_key ] = $this->encode_query_params( $value );
			} elseif ( is_scalar( $value ) ) {
				$encoded[ $encoded_key ] = rawurlencode( (string) $value );
			}
		}

		return $encoded;
	}

	/**
	 * Decode only valid non-ASCII UTF-8 percent-encoded byte sequences.
	 *
	 * Leaves all ASCII percent-encodings (%00-%7F, such as %3C, %3E, %22, %27,
	 * %20, %25, %2F, %26, %3D, %2B, %23, %3F) and invalid/C1 sequences intact.
	 *
	 * @param string $segment URL component (path, query, or fragment).
	 * @return string
	 */
	protected function decode_utf8_non_ascii( string $segment ): string {
		if ( '' === $segment || false === strpos( $segment, '%' ) ) {
			return $segment;
		}

		return (string) preg_replace_callback(
			'/(?:%[89a-fA-F][0-9a-fA-F])+/',
			static function ( $matches ) {
				$decoded = rawurldecode( $matches[0] );
				if ( '' !== $decoded && 1 === preg_match( '/^[^\x{0080}-\x{009F}]+$/u', $decoded ) ) {
					return $decoded;
				}
				return $matches[0];
			},
			$segment
		);
	}

	/**
	 * Rebuild a URL keeping non-WordPress query parameters and fragment.
	 *
	 * @param string   $base_url Base URL.
	 * @param array    $original_query_params Original query params.
	 * @param string   $fragment HTML fragment.
	 * @param string[] $strip_keys Strip keys.
	 * @return string
	 */
	protected function rebuild_url( string $base_url, array $original_query_params, string $fragment, array $strip_keys = array() ): string {
		$remaining_params = array_diff_key( $original_query_params, array_flip( $strip_keys ) );

		if ( ! empty( $remaining_params ) ) {
			$base_url = add_query_arg( $this->encode_query_params( $remaining_params ), $base_url );
		}

		if ( '' !== $fragment ) {
			$safe_fragment = str_replace(
				array( '<', '>', '"', "'", '`', ' ', "\r", "\n", "\t" ),
				array( '%3C', '%3E', '%22', '%27', '%60', '%20', '%0D', '%0A', '%09' ),
				$fragment
			);
			$base_url     .= $safe_fragment;
		}

		return $base_url;
	}

	/**
	 * Decode a URL so that non-ASCII Unicode characters (e.g. Hindi, Arabic, Cyrillic)
	 * are human-readable instead of %xx percent-encoded sequences.
	 * Preserves all ASCII percent-encodings (%00-%7F) including structural delimiters and
	 * HTML metacharacters.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public function decode_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || false === strpos( $url, '%' ) ) {
			return $url;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return $url;
		}

		$scheme = '';
		if ( 0 === strpos( $url, '//' ) ) {
			$scheme = '//';
		} elseif ( isset( $parts['scheme'] ) ) {
			$scheme = $parts['scheme'] . '://';
		}

		$host     = $parts['host'] ?? '';
		$port     = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$user     = $parts['user'] ?? '';
		$pass     = isset( $parts['pass'] ) ? ':' . $parts['pass'] : '';
		$auth     = ( '' !== $user || '' !== $pass ) ? $user . $pass . '@' : '';
		$path     = isset( $parts['path'] ) ? $this->decode_utf8_non_ascii( (string) $parts['path'] ) : '';
		$query    = isset( $parts['query'] ) ? '?' . $this->decode_utf8_non_ascii( (string) $parts['query'] ) : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $this->decode_utf8_non_ascii( (string) $parts['fragment'] ) : '';

		return $scheme . $auth . $host . $port . $path . $query . $fragment;
	}
}
