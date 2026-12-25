<?php
/**
 * Static PHP and JavaScript string extractor for Polylang string discovery.
 *
 * Never executes or includes scanned files. Preserves exact string formatting,
 * HTML markup, placeholders, and whitespace without stripping content.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Polylang;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extracts statically identifiable translatable strings from PHP/INC and JS/JSX files.
 */
class Polylang_String_Extractor {

	/**
	 * Supported PHP functions mapped to [ string_arg_index, domain_arg_index|null ].
	 *
	 * @var array<string, array{0:int, 1:int|null}>
	 */
	const PHP_SUPPORTED_FUNCTIONS = array(
		'__'         => array( 0, 1 ),
		'_e'         => array( 0, 1 ),
		'esc_html__' => array( 0, 1 ),
		'esc_html_e' => array( 0, 1 ),
		'esc_attr__' => array( 0, 1 ),
		'esc_attr_e' => array( 0, 1 ),
		'pll__'      => array( 0, null ),
		'pll_e'      => array( 0, null ),
	);

	/**
	 * PHP gettext functions recognized but not registered because pll_register_string()
	 * lacks separate context or plural parameters.
	 *
	 * @var array<string, string>
	 */
	const PHP_UNSUPPORTED_FUNCTIONS = array(
		'_x'         => 'context',
		'_ex'        => 'context',
		'esc_html_x' => 'context',
		'esc_attr_x' => 'context',
		'_n'         => 'plural',
		'_nx'        => 'plural',
		'_n_noop'    => 'plural',
		'_nx_noop'   => 'plural',
	);

	/**
	 * Supported @wordpress/i18n JS functions mapped to [ string_arg_index, domain_arg_index|null ].
	 *
	 * @var array<string, array{0:int, 1:int|null}>
	 */
	const JS_SUPPORTED_FUNCTIONS = array(
		'__' => array( 0, 1 ),
		'_e' => array( 0, 1 ),
	);

	/**
	 * Trivia/comment token types skipped during PHP scanning (O(1) lookup).
	 *
	 * @var array<int, bool>
	 */
	const PHP_SKIP_TOKENS = array(
		T_WHITESPACE  => true,
		T_COMMENT     => true,
		T_DOC_COMMENT => true,
	);

	/**
	 * Preceding token types that mean a PHP identifier is not a standalone call.
	 *
	 * @var array<int, bool>
	 */
	const PHP_EXCLUDED_PREV_TOKENS = array(
		T_OBJECT_OPERATOR => true,
		T_DOUBLE_COLON    => true,
		T_FUNCTION        => true,
		T_NEW             => true,
		T_CLASS           => true,
		T_CONST           => true,
		T_NS_SEPARATOR    => true,
	);

	/**
	 * Preceding JS tokens that mean an identifier is not a standalone i18n call.
	 *
	 * @var array<string, bool>
	 */
	const JS_EXCLUDED_PREV_TOKENS = array(
		'.'        => true,
		'function' => true,
		'const'    => true,
		'let'      => true,
		'var'      => true,
	);

	/**
	 * Recognized @wordpress/i18n JS functions that lose context/plural semantics in Polylang.
	 *
	 * @var array<string, string>
	 */
	const JS_UNSUPPORTED_FUNCTIONS = array(
		'_x'       => 'context',
		'_n'       => 'plural',
		'_nx'      => 'plural',
		'_n_noop'  => 'plural',
		'_nx_noop' => 'plural',
	);

	/**
	 * Supported PHP source extensions mapped for O(1) dispatch.
	 *
	 * @var array<string, bool>
	 */
	const PHP_EXTENSIONS_MAP = array(
		'php'   => true,
		'inc'   => true,
		'phtml' => true,
		'php5'  => true,
		'php7'  => true,
	);

	/**
	 * Supported JavaScript & TypeScript source extensions mapped for O(1) dispatch.
	 *
	 * @var array<string, bool>
	 */
	const JS_EXTENSIONS_MAP = array(
		'js'  => true,
		'jsx' => true,
		'mjs' => true,
		'cjs' => true,
		'ts'  => true,
		'tsx' => true,
	);

	/**
	 * Check whether a file path or reference has a supported JS/TS extension.
	 *
	 * @param string $path File path or reference (may include trailing :line).
	 * @return bool
	 */
	public static function is_js_file( string $path ): bool {
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return isset( self::JS_EXTENSIONS_MAP[ $ext ] );
	}

	/**
	 * Extract candidate strings from a single source file based on its extension.
	 *
	 * @param string $file_path     Absolute validated file path.
	 * @param string $relative_path Path relative to source root (forward slashes).
	 * @param array  $source_meta   Source metadata (source_id, source_type, source_slug, source_name).
	 * @return array List of raw candidate arrays (may include status = 'unsupported').
	 */
	public static function extract_from_file( string $file_path, string $relative_path, array $source_meta ): array {
		$ext = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

		if ( ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			return array();
		}

		if ( isset( self::PHP_EXTENSIONS_MAP[ $ext ] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local validated plugin/theme source file.
			$code = file_get_contents( $file_path );
			if ( false === $code || '' === $code ) {
				return array();
			}
			return self::extract_php_code( $code, $relative_path, $source_meta );
		}

		if ( isset( self::JS_EXTENSIONS_MAP[ $ext ] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local validated plugin/theme source file.
			$code = file_get_contents( $file_path );
			if ( false === $code || '' === $code ) {
				return array();
			}
			return self::extract_js_code( $code, $relative_path, $source_meta );
		}

		return array();
	}

	/**
	 * Extract translatable candidate strings from a WordPress `.pot` template file
	 * using WordPress core's native PO parser.
	 *
	 * @param string $file_path     Absolute validated path to the .pot file.
	 * @param string $relative_path Path relative to source root (forward slashes).
	 * @param array  $source_meta   Source metadata array.
	 * @return array List of raw candidate arrays (may include status = 'unsupported').
	 */
	public static function extract_from_pot_file( string $file_path, string $relative_path, array $source_meta ): array {
		if ( ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			return array();
		}

		if ( ! class_exists( '\PO', false ) ) {
			$po_file = ABSPATH . WPINC . '/pomo/po.php';
			if ( ! is_readable( $po_file ) ) {
				return array();
			}
			require_once $po_file;
		}

		$po = new \PO();
		if ( ! $po->import_from_file( $file_path ) || empty( $po->entries ) ) {
			return array();
		}

		$text_domain = '';
		if ( isset( $po->headers['X-Domain'] ) && is_string( $po->headers['X-Domain'] ) ) {
			$text_domain = trim( $po->headers['X-Domain'] );
		}
		if ( '' === $text_domain && isset( $source_meta['text_domain'] ) && is_string( $source_meta['text_domain'] ) ) {
			$text_domain = trim( $source_meta['text_domain'] );
		}

		$items = array();
		foreach ( $po->entries as $entry ) {
			if ( ! is_object( $entry ) || ! isset( $entry->singular ) || ! is_string( $entry->singular ) ) {
				continue;
			}

			$singular = $entry->singular;
			if ( '' === trim( $singular ) ) {
				continue;
			}

			$ref_file = $relative_path;
			$ref_line = 0;
			if ( ! empty( $entry->references ) && is_array( $entry->references ) ) {
				$first_ref = null;
				$js_ref    = null;

				foreach ( $entry->references as $ref ) {
					if ( ! is_string( $ref ) || '' === trim( $ref ) ) {
						continue;
					}
					$ref_clean = trim( $ref );
					$colon_pos = strrpos( $ref_clean, ':' );
					$path_part = ( false !== $colon_pos && ctype_digit( substr( $ref_clean, $colon_pos + 1 ) ) )
						? substr( $ref_clean, 0, $colon_pos )
						: $ref_clean;
					$line_part = ( false !== $colon_pos && ctype_digit( substr( $ref_clean, $colon_pos + 1 ) ) )
						? (int) substr( $ref_clean, $colon_pos + 1 )
						: 0;

					if ( null === $first_ref ) {
						$first_ref = array( $path_part, $line_part );
					}
					if ( null === $js_ref && self::is_js_file( $path_part ) ) {
						$js_ref = array( $path_part, $line_part );
						break;
					}
				}

				$chosen = null !== $js_ref ? $js_ref : $first_ref;
				if ( null !== $chosen ) {
					$ref_file = str_replace( '\\', '/', $chosen[0] );
					$ref_line = $chosen[1];
				}
			}

			if ( ! empty( $entry->context ) ) {
				$items[] = self::build_candidate(
					$singular,
					'',
					'pot',
					$ref_file,
					$ref_line,
					$source_meta,
					'unsupported',
					__( 'Contextual gettext calls (_x) cannot be stored with separate context in Polylang.', 'translatesense' )
				);
				continue;
			}

			if ( ! empty( $entry->is_plural ) ) {
				$items[] = self::build_candidate(
					$singular,
					'',
					'pot',
					$ref_file,
					$ref_line,
					$source_meta,
					'unsupported',
					__( 'Plural gettext calls cannot be registered cleanly with pll_register_string().', 'translatesense' )
				);
				continue;
			}

			$items[] = self::build_candidate(
				$singular,
				$text_domain,
				'pot',
				$ref_file,
				$ref_line,
				$source_meta,
				'candidate',
				''
			);
		}

		return $items;
	}

	/**
	 * Extract static translatable strings from PHP code via token_get_all().
	 *
	 * @param string $code          PHP source code.
	 * @param string $relative_path Relative path for attribution.
	 * @param array  $source_meta   Source metadata.
	 * @return array
	 */
	public static function extract_php_code( string $code, string $relative_path, array $source_meta ): array {
		if ( false === strpos( $code, '__' ) && false === strpos( $code, '_e' ) && false === strpos( $code, '_x' ) && false === strpos( $code, '_n' ) && false === strpos( $code, 'pll_' ) ) {
			return array();
		}

		$tokens = token_get_all( $code );
		$count  = count( $tokens );
		$items  = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) ) {
				continue;
			}

			$is_fq_name = defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $token[0];
			if ( T_STRING !== $token[0] && ! $is_fq_name ) {
				continue;
			}

			$raw_name  = $is_fq_name ? ltrim( $token[1], '\\' ) : $token[1];
			$func_name = strtolower( $raw_name );
			$is_supp   = isset( self::PHP_SUPPORTED_FUNCTIONS[ $func_name ] );
			$is_unsupp = isset( self::PHP_UNSUPPORTED_FUNCTIONS[ $func_name ] );

			if ( ! $is_supp && ! $is_unsupp ) {
				continue;
			}

			// Ignore object methods, static calls, declarations, and class references.
			if ( ! $is_fq_name ) {
				$prev_idx = self::prev_significant_token( $tokens, $i - 1 );
				if ( $prev_idx >= 0 ) {
					$prev = $tokens[ $prev_idx ];
					if ( is_array( $prev ) && isset( self::PHP_EXCLUDED_PREV_TOKENS[ $prev[0] ] ) ) {
						// Allow global namespace prefix like \__( ... ), skip Foo\__( ... ).
						if ( T_NS_SEPARATOR === $prev[0] ) {
							$before_ns = self::prev_significant_token( $tokens, $prev_idx - 1 );
							if ( $before_ns >= 0 && is_array( $tokens[ $before_ns ] ) && T_STRING === $tokens[ $before_ns ][0] ) {
								continue;
							}
						} else {
							continue;
						}
					}
				}
			}

			// Next significant token must be '('.
			$open_idx = self::next_significant_token( $tokens, $i + 1, $count );
			if ( $open_idx < 0 || '(' !== $tokens[ $open_idx ] ) {
				continue;
			}

			$line = (int) $token[2];
			$args = self::read_php_call_args( $tokens, $open_idx, $count );
			if ( null === $args || empty( $args ) ) {
				continue;
			}

			if ( $is_unsupp ) {
				$kind   = self::PHP_UNSUPPORTED_FUNCTIONS[ $func_name ];
				$sample = self::eval_php_static_string( $args[0] );
				$reason = ( 'context' === $kind )
					? __( 'Contextual gettext calls (_x) cannot be stored with separate context in Polylang.', 'translatesense' )
					: __( 'Plural gettext calls cannot be registered cleanly with pll_register_string().', 'translatesense' );

				$items[] = self::build_candidate(
					null !== $sample ? $sample : $func_name . '(...)',
					'',
					$token[1],
					$relative_path,
					$line,
					$source_meta,
					'unsupported',
					$reason
				);
				continue;
			}

			$spec      = self::PHP_SUPPORTED_FUNCTIONS[ $func_name ];
			$str_arg   = $args[ $spec[0] ] ?? array();
			$str_value = self::eval_php_static_string( $str_arg );

			if ( null === $str_value ) {
				$items[] = self::build_candidate(
					$token[1] . '(...)',
					'',
					$token[1],
					$relative_path,
					$line,
					$source_meta,
					'unsupported',
					__( 'Dynamic expression cannot be extracted statically.', 'translatesense' )
				);
				continue;
			}

			// Skip empty or whitespace-only strings.
			if ( '' === trim( $str_value ) ) {
				continue;
			}

			$text_domain = '';
			if ( null !== $spec[1] && isset( $args[ $spec[1] ] ) ) {
				$dom_value = self::eval_php_static_string( $args[ $spec[1] ] );
				if ( null !== $dom_value ) {
					$text_domain = trim( $dom_value );
				}
			}

			$items[] = self::build_candidate(
				$str_value,
				$text_domain,
				$token[1],
				$relative_path,
				$line,
				$source_meta,
				'candidate',
				''
			);
		}

		return $items;
	}

	/**
	 * Find previous non-whitespace, non-comment token index.
	 *
	 * @param array $tokens Token list.
	 * @param int   $idx    Start index.
	 * @return int
	 */
	private static function prev_significant_token( array $tokens, int $idx ): int {
		while ( $idx >= 0 ) {
			$tok = $tokens[ $idx ];
			if ( is_array( $tok ) && isset( self::PHP_SKIP_TOKENS[ $tok[0] ] ) ) {
				--$idx;
				continue;
			}
			return $idx;
		}
		return -1;
	}

	/**
	 * Find next non-whitespace, non-comment token index.
	 *
	 * @param array $tokens Token list.
	 * @param int   $idx    Start index.
	 * @param int   $count  Total token count.
	 * @return int
	 */
	private static function next_significant_token( array $tokens, int $idx, int $count ): int {
		while ( $idx < $count ) {
			$tok = $tokens[ $idx ];
			if ( is_array( $tok ) && isset( self::PHP_SKIP_TOKENS[ $tok[0] ] ) ) {
				++$idx;
				continue;
			}
			return $idx;
		}
		return -1;
	}

	/**
	 * Read balanced top-level argument token arrays inside a PHP call starting at '('.
	 *
	 * @param array $tokens   Token list.
	 * @param int   $open_idx Index of opening '('.
	 * @param int   $count    Total token count.
	 * @return array|null Array of argument token arrays, or null if unbalanced.
	 */
	private static function read_php_call_args( array $tokens, int $open_idx, int $count ): ?array {
		$args    = array();
		$current = array();
		$depth   = 0;

		for ( $i = $open_idx + 1; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];

			if ( is_string( $tok ) ) {
				if ( '(' === $tok || '[' === $tok || '{' === $tok ) {
					++$depth;
					$current[] = $tok;
				} elseif ( ')' === $tok ) {
					if ( 0 === $depth ) {
						if ( ! empty( $current ) ) {
							$args[] = $current;
						}
						return $args;
					}
					--$depth;
					$current[] = $tok;
				} elseif ( ']' === $tok || '}' === $tok ) {
					if ( $depth > 0 ) {
						--$depth;
					}
					$current[] = $tok;
				} elseif ( ',' === $tok && 0 === $depth ) {
					$args[]  = $current;
					$current = array();
				} else {
					$current[] = $tok;
				}
			} else {
				if ( isset( self::PHP_SKIP_TOKENS[ $tok[0] ] ) ) {
					continue;
				}
				if ( T_CURLY_OPEN === $tok[0] || T_DOLLAR_OPEN_CURLY_BRACES === $tok[0] ) {
					++$depth;
				}
				$current[] = $tok;
			}
		}

		return null;
	}

	/**
	 * Evaluate a PHP argument strictly if it consists only of static string literals
	 * (optionally concatenated with '.'). Returns null for any dynamic expression.
	 *
	 * @param array $arg_tokens Significant tokens for one argument.
	 * @return string|null
	 */
	private static function eval_php_static_string( array $arg_tokens ): ?string {
		if ( empty( $arg_tokens ) ) {
			return null;
		}

		$expect_string = true;
		$result        = '';
		$len           = count( $arg_tokens );

		for ( $i = 0; $i < $len; $i++ ) {
			$tok = $arg_tokens[ $i ];

			if ( $expect_string ) {
				if ( is_array( $tok ) && T_CONSTANT_ENCAPSED_STRING === $tok[0] ) {
					$decoded = self::decode_php_string_literal( $tok[1] );
					if ( null === $decoded ) {
						return null;
					}
					$result       .= $decoded;
					$expect_string = false;
					continue;
				}

				// Static nowdoc / non-interpolated heredoc.
				if ( is_array( $tok ) && T_START_HEREDOC === $tok[0] ) {
					$is_nowdoc = ( false !== strpos( $tok[1], "'" ) );
					$body      = '';
					$closed    = false;
					++$i;
					while ( $i < $len ) {
						$htok = $arg_tokens[ $i ];
						if ( is_array( $htok ) && T_END_HEREDOC === $htok[0] ) {
							$closed = true;
							break;
						}
						if ( is_array( $htok ) && T_ENCAPSED_AND_WHITESPACE === $htok[0] ) {
							$body .= $is_nowdoc ? $htok[1] : self::unescape_double_quoted( $htok[1] );
							++$i;
							continue;
						}
						// Variable interpolation or expression inside heredoc.
						return null;
					}
					if ( ! $closed ) {
						return null;
					}
					$result       .= rtrim( $body, "\r\n" );
					$expect_string = false;
					continue;
				}

				return null;
			}

			if ( '.' === $tok ) {
				$expect_string = true;
				continue;
			}

			return null;
		}

		return $expect_string ? null : $result;
	}

	/**
	 * Safely decode a PHP single- or double-quoted literal without eval().
	 *
	 * @param string $raw Raw token text including quotes.
	 * @return string|null
	 */
	private static function decode_php_string_literal( string $raw ): ?string {
		$len = strlen( $raw );
		if ( $len < 2 ) {
			return null;
		}

		$quote = $raw[0];
		if ( $raw[ $len - 1 ] !== $quote ) {
			return null;
		}

		$inner = substr( $raw, 1, -1 );
		if ( "'" === $quote ) {
			return str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $inner );
		}

		if ( '"' === $quote ) {
			return self::unescape_double_quoted( $inner );
		}

		return null;
	}

	/**
	 * Unescape PHP double-quoted escape sequences.
	 *
	 * @param string $str Inner string content.
	 * @return string
	 */
	private static function unescape_double_quoted( string $str ): string {
		$result = preg_replace_callback(
			'/\\\\([nrtvef\\\\$"]|[0-7]{1,3}|x[0-9A-Fa-f]{1,2}|u\{[0-9A-Fa-f]+\})/',
			static function ( array $m ): string {
				$seq = $m[1];
				switch ( $seq ) {
					case 'n':
						return "\n";
					case 'r':
						return "\r";
					case 't':
						return "\t";
					case 'v':
						return "\v";
					case 'e':
						return "\e";
					case 'f':
						return "\f";
					case '\\':
						return '\\';
					case '$':
						return '$';
					case '"':
						return '"';
				}
				if ( 'x' === $seq[0] ) {
					return chr( (int) hexdec( substr( $seq, 1 ) ) );
				}
				if ( 'u' === $seq[0] ) {
					$codepoint = (int) hexdec( trim( substr( $seq, 1 ), '{}' ) );
					if ( function_exists( 'mb_chr' ) ) {
						$ch = mb_chr( $codepoint, 'UTF-8' );
						return false !== $ch ? $ch : $m[0];
					}
					return html_entity_decode( '&#' . $codepoint . ';', ENT_NOQUOTES, 'UTF-8' );
				}
				return chr( (int) octdec( $seq ) );
			},
			$str
		);

		return is_string( $result ) ? $result : $str;
	}

	/**
	 * Extract static @wordpress/i18n translation calls from JS/JSX source code.
	 *
	 * Only extracts calls when the file explicitly imports/requires @wordpress/i18n
	 * (tracking aliases), or calls wp.i18n.<fn>() / destructured wp.i18n helpers.
	 *
	 * @param string $code          JavaScript/JSX source code.
	 * @param string $relative_path Relative path for attribution.
	 * @param array  $source_meta   Source metadata.
	 * @return array
	 */
	public static function extract_js_code( string $code, string $relative_path, array $source_meta ): array {
		if ( false === strpos( $code, '@wordpress/i18n' ) && false === strpos( $code, 'wp.i18n' ) ) {
			return array();
		}

		$alias_map = self::parse_js_i18n_aliases( $code );
		$tokens    = self::tokenize_js( $code );
		$count     = count( $tokens );
		$items     = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];
			if ( 'ident' !== $tok[0] ) {
				continue;
			}

			$canonical = '';
			$display   = $tok[1];
			$line      = $tok[2];
			$call_idx  = $i;

			// Pattern 1: wp.i18n translation call.
			if ( 'wp' === $tok[1]
				&& isset( $tokens[ $i + 1 ], $tokens[ $i + 2 ], $tokens[ $i + 3 ], $tokens[ $i + 4 ] )
				&& '.' === $tokens[ $i + 1 ][1]
				&& 'ident' === $tokens[ $i + 2 ][0] && 'i18n' === $tokens[ $i + 2 ][1]
				&& '.' === $tokens[ $i + 3 ][1]
				&& 'ident' === $tokens[ $i + 4 ][0]
			) {
				$canonical = $tokens[ $i + 4 ][1];
				$display   = 'wp.i18n.' . $canonical;
				$call_idx  = $i + 4;
				$line      = $tokens[ $i + 4 ][2];
			} elseif ( isset( $alias_map[ $tok[1] ] ) ) {
				// Skip property access (foo.__) and object key declarations (__.bar or { __: ... }).
				$prev = $i > 0 ? $tokens[ $i - 1 ] : null;
				if ( null !== $prev && isset( self::JS_EXCLUDED_PREV_TOKENS[ $prev[1] ] ) ) {
					continue;
				}
				$canonical = $alias_map[ $tok[1] ];
			} else {
				continue;
			}

			$is_supp   = isset( self::JS_SUPPORTED_FUNCTIONS[ $canonical ] );
			$is_unsupp = isset( self::JS_UNSUPPORTED_FUNCTIONS[ $canonical ] );
			if ( ! $is_supp && ! $is_unsupp ) {
				continue;
			}

			if ( ! isset( $tokens[ $call_idx + 1 ] ) || '(' !== $tokens[ $call_idx + 1 ][1] ) {
				continue;
			}

			$args = self::read_js_call_args( $tokens, $call_idx + 1, $count );
			if ( null === $args || empty( $args ) ) {
				continue;
			}

			if ( $is_unsupp ) {
				$kind   = self::JS_UNSUPPORTED_FUNCTIONS[ $canonical ];
				$sample = self::eval_js_static_string( $args[0] );
				$reason = ( 'context' === $kind )
					? __( 'Contextual gettext calls (_x) cannot be stored with separate context in Polylang.', 'translatesense' )
					: __( 'Plural gettext calls cannot be registered cleanly with pll_register_string().', 'translatesense' );

				$items[] = self::build_candidate(
					null !== $sample ? $sample : $display . '(...)',
					'',
					$display,
					$relative_path,
					$line,
					$source_meta,
					'unsupported',
					$reason
				);
				continue;
			}

			$spec      = self::JS_SUPPORTED_FUNCTIONS[ $canonical ];
			$str_value = isset( $args[ $spec[0] ] ) ? self::eval_js_static_string( $args[ $spec[0] ] ) : null;

			if ( null === $str_value ) {
				$items[] = self::build_candidate(
					$display . '(...)',
					'',
					$display,
					$relative_path,
					$line,
					$source_meta,
					'unsupported',
					__( 'Dynamic JS expression or template literal cannot be extracted statically.', 'translatesense' )
				);
				continue;
			}

			if ( '' === trim( $str_value ) ) {
				continue;
			}

			$text_domain = '';
			if ( null !== $spec[1] && isset( $args[ $spec[1] ] ) ) {
				$dom_value = self::eval_js_static_string( $args[ $spec[1] ] );
				if ( null !== $dom_value ) {
					$text_domain = trim( $dom_value );
				}
			}

			$items[] = self::build_candidate(
				$str_value,
				$text_domain,
				$display,
				$relative_path,
				$line,
				$source_meta,
				'candidate',
				''
			);
		}

		return $items;
	}

	/**
	 * Parse explicit @wordpress/i18n imports, requires, and wp.i18n destructuring.
	 *
	 * @param string $code JS source code.
	 * @return array<string, string> Map of local_alias => canonical_fn_name.
	 */
	private static function parse_js_i18n_aliases( string $code ): array {
		$aliases = array();
		$known   = self::JS_SUPPORTED_FUNCTIONS + self::JS_UNSUPPORTED_FUNCTIONS;

		// Named ESM imports: import { __, _x as tx } from '@wordpress/i18n'.
		if ( preg_match_all( '/import\s*\{([^}]+)\}\s*from\s*[\'"]@wordpress\/i18n[\'"]/s', $code, $matches ) ) {
			foreach ( $matches[1] as $list ) {
				foreach ( explode( ',', $list ) as $entry ) {
					$entry = trim( $entry );
					if ( preg_match( '/^([A-Za-z_$][A-Za-z0-9_$]*)(?:\s+as\s+([A-Za-z_$][A-Za-z0-9_$]*))?$/', $entry, $m ) ) {
						$orig  = $m[1];
						$local = isset( $m[2] ) && '' !== $m[2] ? $m[2] : $orig;
						if ( isset( $known[ $orig ] ) ) {
							$aliases[ $local ] = $orig;
						}
					}
				}
			}
		}

		// CommonJS / wp.i18n destructuring: const { __, _n: tn } = require('@wordpress/i18n') | wp.i18n.
		if ( preg_match_all( '/\{([^}]+)\}\s*=\s*(?:require\s*\(\s*[\'"]@wordpress\/i18n[\'"]\s*\)|wp\.i18n)\b/s', $code, $matches ) ) {
			foreach ( $matches[1] as $list ) {
				foreach ( explode( ',', $list ) as $entry ) {
					$entry = trim( $entry );
					if ( preg_match( '/^([A-Za-z_$][A-Za-z0-9_$]*)(?:\s*:\s*([A-Za-z_$][A-Za-z0-9_$]*))?$/', $entry, $m ) ) {
						$orig  = $m[1];
						$local = isset( $m[2] ) && '' !== $m[2] ? $m[2] : $orig;
						if ( isset( $known[ $orig ] ) ) {
							$aliases[ $local ] = $orig;
						}
					}
				}
			}
		}

		return $aliases;
	}

	/**
	 * Lightweight JS tokenizer that skips comments and captures strings, templates,
	 * identifiers, and punctuation with accurate line numbers.
	 *
	 * @param string $code JS source code.
	 * @return array<int, array{0:string, 1:string, 2:int}>
	 */
	private static function tokenize_js( string $code ): array {
		$tokens = array();
		$len    = strlen( $code );
		$i      = 0;
		$line   = 1;

		while ( $i < $len ) {
			$ch = $code[ $i ];

			// Whitespace.
			if ( ' ' === $ch || "\t" === $ch || "\r" === $ch || "\n" === $ch ) {
				if ( "\n" === $ch ) {
					++$line;
				}
				++$i;
				continue;
			}

			// Single-line comment.
			if ( '/' === $ch && $i + 1 < $len && '/' === $code[ $i + 1 ] ) {
				$i += 2;
				while ( $i < $len && "\n" !== $code[ $i ] ) {
					++$i;
				}
				continue;
			}

			// Block comment.
			if ( '/' === $ch && $i + 1 < $len && '*' === $code[ $i + 1 ] ) {
				$i += 2;
				while ( $i + 1 < $len ) {
					if ( "\n" === $code[ $i ] ) {
						++$line;
					}
					if ( '*' === $code[ $i ] && '/' === $code[ $i + 1 ] ) {
						$i += 2;
						break;
					}
					++$i;
				}
				continue;
			}

			// Single- or double-quoted string literal.
			if ( "'" === $ch || '"' === $ch ) {
				$start_line = $line;
				$quote      = $ch;
				$buf        = '';
				++$i;
				while ( $i < $len ) {
					$c = $code[ $i ];
					if ( '\\' === $c && $i + 1 < $len ) {
						$next = $code[ $i + 1 ];
						if ( "\n" === $next ) {
							++$line;
						}
						$buf .= self::unescape_js_char( $next );
						$i   += 2;
						continue;
					}
					if ( "\n" === $c ) {
						++$line;
					}
					if ( $c === $quote ) {
						++$i;
						break;
					}
					$buf .= $c;
					++$i;
				}
				$tokens[] = array( 'string', $buf, $start_line );
				continue;
			}

			// Template literal (mark dynamic if it contains ${...}).
			if ( '`' === $ch ) {
				$start_line = $line;
				$buf        = '';
				$is_dynamic = false;
				++$i;
				while ( $i < $len ) {
					$c = $code[ $i ];
					if ( '\\' === $c && $i + 1 < $len ) {
						$next = $code[ $i + 1 ];
						if ( "\n" === $next ) {
							++$line;
						}
						$buf .= self::unescape_js_char( $next );
						$i   += 2;
						continue;
					}
					if ( '$' === $c && $i + 1 < $len && '{' === $code[ $i + 1 ] ) {
						$is_dynamic = true;
					}
					if ( "\n" === $c ) {
						++$line;
					}
					if ( '`' === $c ) {
						++$i;
						break;
					}
					$buf .= $c;
					++$i;
				}
				$tokens[] = array( $is_dynamic ? 'template_dynamic' : 'string', $buf, $start_line );
				continue;
			}

			// Identifier.
			if ( ctype_alpha( $ch ) || '_' === $ch || '$' === $ch ) {
				$start_line = $line;
				$start      = $i;
				++$i;
				while ( $i < $len && ( ctype_alnum( $code[ $i ] ) || '_' === $code[ $i ] || '$' === $code[ $i ] ) ) {
					++$i;
				}
				$tokens[] = array( 'ident', substr( $code, $start, $i - $start ), $start_line );
				continue;
			}

			// Punctuation / operators.
			$tokens[] = array( 'punct', $ch, $line );
			++$i;
		}

		return $tokens;
	}

	/**
	 * Decode a single JS escape sequence character.
	 *
	 * @param string $next Escaped character after backslash.
	 * @return string
	 */
	private static function unescape_js_char( string $next ): string {
		switch ( $next ) {
			case 'n':
				return "\n";
			case 'r':
				return "\r";
			case 't':
				return "\t";
			case '\\':
				return '\\';
			case "'":
				return "'";
			case '"':
				return '"';
			case '`':
				return '`';
			case "\n":
				return '';
			default:
				return $next;
		}
	}

	/**
	 * Read balanced argument token arrays inside a JS call starting at '('.
	 *
	 * @param array $tokens   JS tokens.
	 * @param int   $open_idx Index of '('.
	 * @param int   $count    Total token count.
	 * @return array|null
	 */
	private static function read_js_call_args( array $tokens, int $open_idx, int $count ): ?array {
		$args    = array();
		$current = array();
		$depth   = 0;

		for ( $i = $open_idx + 1; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];
			if ( 'punct' === $tok[0] ) {
				$p = $tok[1];
				if ( '(' === $p || '[' === $p || '{' === $p ) {
					++$depth;
					$current[] = $tok;
				} elseif ( ')' === $p ) {
					if ( 0 === $depth ) {
						if ( ! empty( $current ) ) {
							$args[] = $current;
						}
						return $args;
					}
					--$depth;
					$current[] = $tok;
				} elseif ( ']' === $p || '}' === $p ) {
					if ( $depth > 0 ) {
						--$depth;
					}
					$current[] = $tok;
				} elseif ( ',' === $p && 0 === $depth ) {
					$args[]  = $current;
					$current = array();
				} else {
					$current[] = $tok;
				}
			} else {
				$current[] = $tok;
			}
		}

		return null;
	}

	/**
	 * Evaluate a JS argument strictly if it contains only static string literals
	 * (optionally concatenated with '+'). Returns null for any dynamic expression.
	 *
	 * @param array $arg_tokens Tokens for one JS argument.
	 * @return string|null
	 */
	private static function eval_js_static_string( array $arg_tokens ): ?string {
		if ( empty( $arg_tokens ) ) {
			return null;
		}

		$expect_string = true;
		$result        = '';

		foreach ( $arg_tokens as $tok ) {
			if ( $expect_string ) {
				if ( 'string' !== $tok[0] ) {
					return null;
				}
				$result       .= $tok[1];
				$expect_string = false;
			} else {
				if ( 'punct' !== $tok[0] || '+' !== $tok[1] ) {
					return null;
				}
				$expect_string = true;
			}
		}

		return $expect_string ? null : $result;
	}

	/**
	 * Build a normalized raw candidate preserving the exact original string content.
	 *
	 * @param string $text          Exact extracted string (or short label for unsupported).
	 * @param string $text_domain   Detected text domain if available.
	 * @param string $func_name     Function name matched.
	 * @param string $relative_path Relative file path inside source root.
	 * @param int    $line          Line number.
	 * @param array  $source_meta   Source metadata.
	 * @param string $kind          'candidate' or 'unsupported'.
	 * @param string $reason        Explanation when unsupported.
	 * @return array
	 */
	private static function build_candidate(
		string $text,
		string $text_domain,
		string $func_name,
		string $relative_path,
		int $line,
		array $source_meta,
		string $kind,
		string $reason
	): array {
		return array(
			'string'      => $text,
			'text_domain' => $text_domain,
			'function'    => $func_name,
			'source_id'   => (string) ( $source_meta['id'] ?? '' ),
			'source_type' => (string) ( $source_meta['type'] ?? '' ),
			'source_slug' => (string) ( $source_meta['slug'] ?? '' ),
			'source_name' => (string) ( $source_meta['name'] ?? '' ),
			'file'        => $relative_path,
			'line'        => $line,
			'kind'        => $kind,
			'reason'      => $reason,
		);
	}
}
