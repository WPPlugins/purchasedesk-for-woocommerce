<?php
/**
 * CSV import of purchasing data onto products: cost, supplier, supplier SKU,
 * reorder point, default order quantity.
 *
 * The whole design is one rule — NOTHING is written until the merchant has seen
 * what will be written. Parsing, matching and value coercion all happen in the
 * dry run, and the preview shows the coerced value rather than the raw cell, so
 * a mis-read decimal separator or a truncated SKU is visible BEFORE it lands on
 * a thousand products.
 *
 * Two traps this file exists to avoid:
 *
 * 1. SKUs and barcodes are STRINGS. `0012` cast to a number is `12`, which
 *    matches a different product or nothing at all. Every cell stays a string
 *    until it is deliberately turned into a number.
 * 2. Number formats differ per merchant. `1.234,56` and `1,234.56` are the same
 *    amount; a naive (float) reads the first as 1.234. number() decides from the
 *    separators in the cell itself, and the preview prints the result.
 *
 * @package ErenLabs\PurchaseDesk
 */

namespace ErenLabs\PurchaseDesk\Data;

use ErenLabs\PurchaseDesk\Product\Fields;
use ErenLabs\PurchaseDesk\Support\Number;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Cost;
use ErenLabs\PurchaseDesk\Vendor\Hakki\WooCore\Ecosystem\Suite;

defined( 'ABSPATH' ) || exit;

final class Import {

	/** A run this size already takes minutes; beyond it the merchant wants WP-CLI. */
	public const MAX_ROWS = 5000;

	/** How many rows the preview table renders. */
	public const PREVIEW_ROWS = 20;

	/**
	 * The fields a row may carry, keyed by the internal name used everywhere
	 * else. `match` is the identifying column and is never written.
	 */
	public static function fields(): array {
		return array(
			'match'         => __( 'SKU or barcode', 'purchasedesk-for-woocommerce' ),
			'cost'          => __( 'Cost', 'purchasedesk-for-woocommerce' ),
			'supplier'      => __( 'Supplier name', 'purchasedesk-for-woocommerce' ),
			'supplier_sku'  => __( 'Supplier SKU', 'purchasedesk-for-woocommerce' ),
			'reorder_point' => __( 'Reorder point', 'purchasedesk-for-woocommerce' ),
			'min_order_qty' => __( 'Default order qty', 'purchasedesk-for-woocommerce' ),
		);
	}

	/* --------------------------------------------------------------------- *
	 * Parsing
	 * --------------------------------------------------------------------- */

	/**
	 * Split raw CSV text into a header row and body rows, every cell a string.
	 *
	 * Uses a stream rather than str_getcsv() per line so a quoted field
	 * containing a newline — an address, a note — survives intact.
	 *
	 * @return array{header: string[], rows: array<int, string[]>, error: string, truncated: bool}
	 */
	public static function parse( string $csv ): array {
		$csv = trim( self::to_utf8( $csv ) );
		if ( '' === $csv ) {
			return self::failure( __( 'That file is empty.', 'purchasedesk-for-woocommerce' ) );
		}

		// php://temp is a MEMORY stream, not the filesystem — WP_Filesystem has no
		// equivalent, and a stream is what fgetcsv() needs to keep a quoted field
		// containing a newline intact.
		// phpcs:disable WordPress.WP.AlternativeFunctions -- in-memory stream, see above.
		$handle = fopen( 'php://temp', 'r+' );
		if ( ! $handle ) {
			return self::failure( __( 'The file could not be read.', 'purchasedesk-for-woocommerce' ) );
		}

		// Excel on Windows writes a UTF-8 BOM, which would otherwise become part
		// of the first header cell and break every auto-match.
		fwrite( $handle, self::strip_bom( $csv ) );
		rewind( $handle );

		$out = self::read( $handle, self::separator( $csv ) );
		fclose( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return $out;
	}

	/**
	 * Parse straight off the uploaded temp file. Same result as parse(), without
	 * holding the whole upload in a string as well as a stream - unless the file
	 * is not UTF-8, which has to be converted as a whole.
	 *
	 * @return array{header: string[], rows: array<int, string[]>, error: string, truncated: bool}
	 */
	public static function parse_file( string $path ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a just-uploaded temp file; WP_Filesystem cannot stream, and get_contents() would hold a 5 MB import in memory twice over.
		$handle = fopen( $path, 'r' );
		if ( ! $handle ) {
			return self::failure( __( 'The file could not be read.', 'purchasedesk-for-woocommerce' ) );
		}

		// "CSV" (not "CSV UTF-8") in Excel saves in the computer's own code page.
		// Such a cell is not valid UTF-8, WordPress empties it, and "Müller" was
		// imported as no supplier at all, on a row reported as updated.
		while ( ! feof( $handle ) ) {
			$chunk = (string) fgets( $handle );
			if ( ! mb_check_encoding( $chunk, 'UTF-8' ) || false !== strpos( $chunk, "\0" ) ) {
				rewind( $handle );
				$all = (string) stream_get_contents( $handle );
				fclose( $handle );

				return self::parse( $all );
			}
		}
		rewind( $handle );

		// Sniff the delimiter from the first line, then rewind and parse for real.
		$first = (string) fgets( $handle );
		$first = self::strip_bom( $first );
		rewind( $handle );

		$out = self::read( $handle, self::separator( $first ), true );
		fclose( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return $out;
	}

	/**
	 * The parser itself, working off an open stream.
	 *
	 * @param resource $handle    Open, rewound stream.
	 * @param string   $separator Field delimiter.
	 * @param bool     $strip_bom Drop a UTF-8 BOM from the first header cell.
	 * @return array{header: string[], rows: array<int, string[]>, error: string, truncated: bool}
	 */
	private static function read( $handle, string $separator, bool $strip_bom = false ): array {
		$out = array(
			'header'    => array(),
			'rows'      => array(),
			'error'     => '',
			'truncated' => false,
		);

		// No escape character (''), matching what Export writes and what every
		// spreadsheet means: a quote is escaped by doubling it and a backslash is
		// just a backslash. With PHP's default, a cell ending in one ( C:\stock\ )
		// swallowed its closing quote and ran on into the next cell.
		$header = fgetcsv( $handle, 0, $separator, '"', '' );
		if ( ! is_array( $header ) ) {
			$out['error'] = __( 'The first line could not be read as a header row.', 'purchasedesk-for-woocommerce' );
			return $out;
		}

		if ( $strip_bom && isset( $header[0] ) ) {
			$header[0] = self::strip_bom( (string) $header[0] );
		}

		$out['header'] = array_map( array( __CLASS__, 'cell' ), $header );
		$width         = count( $out['header'] );

		while ( true ) {
			$row = fgetcsv( $handle, 0, $separator, '"', '' );
			if ( ! is_array( $row ) ) {
				break;
			}

			// fgetcsv returns array( null ) for a blank line.
			if ( 1 === count( $row ) && ( null === $row[0] || '' === trim( (string) $row[0] ) ) ) {
				continue;
			}

			if ( count( $out['rows'] ) >= self::MAX_ROWS ) {
				$out['truncated'] = true;
				break;
			}

			$row = array_map( array( __CLASS__, 'cell' ), $row );

			// Pad or clip to the header width so every later lookup by index is
			// safe without an isset() at each use.
			$out['rows'][] = array_slice( array_pad( $row, $width, '' ), 0, $width );
		}

		if ( ! $out['rows'] && ! $out['truncated'] ) {
			$out['error'] = __( 'The file has a header row but no data rows.', 'purchasedesk-for-woocommerce' );
		}

		return $out;
	}

	/** An empty result carrying one message. */
	private static function failure( string $message ): array {
		return array(
			'header'    => array(),
			'rows'      => array(),
			'error'     => $message,
			'truncated' => false,
		);
	}

	/**
	 * Guess the delimiter from the header line. Comma, semicolon (most of
	 * Europe, because Excel follows the list separator) and tab all occur in the
	 * wild; the winner is simply whichever appears most.
	 */
	private static function separator( string $csv ): string {
		$line   = strtok( $csv, "\r\n" );
		$counts = array(
			','  => substr_count( (string) $line, ',' ),
			';'  => substr_count( (string) $line, ';' ),
			"\t" => substr_count( (string) $line, "\t" ),
		);

		arsort( $counts );
		$best = (string) array_key_first( $counts );

		return $counts[ $best ] > 0 ? $best : ',';
	}

	/**
	 * The text in UTF-8, whatever the spreadsheet saved it in.
	 *
	 * Excel writes "Unicode text" as UTF-16 with a mark, and a plain CSV in the
	 * Windows code page of the computer's language. Nothing in the file names that
	 * code page, so it is taken from the site's language.
	 *
	 * Only the lines that are not UTF-8 are converted. A UTF-8 file with one name
	 * cut in the middle of a letter is still a UTF-8 file, and converting all of it
	 * garbled every other name.
	 */
	private static function to_utf8( string $text ): string {
		if ( 0 === strncmp( $text, "\xFF\xFE", 2 ) || 0 === strncmp( $text, "\xFE\xFF", 2 ) ) {
			$from = "\xFF" === $text[0] ? 'UTF-16LE' : 'UTF-16BE';

			return (string) mb_convert_encoding( substr( $text, 2 ), 'UTF-8', $from );
		}

		if ( self::strip_bom( $text ) !== $text || mb_check_encoding( $text, 'UTF-8' ) ) {
			return $text;
		}

		$pages = array(
			'1250' => array( 'pl', 'cs', 'sk', 'hu', 'sl', 'hr', 'ro', 'bs', 'sq' ),
			'1251' => array( 'ru', 'uk', 'bg', 'sr', 'mk', 'be' ),
			'1253' => array( 'el' ),
			'1254' => array( 'tr', 'az' ),
			'1255' => array( 'he' ),
			'1256' => array( 'ar', 'fa', 'ur' ),
			'1257' => array( 'lt', 'lv', 'et' ),
		);
		$lang  = substr( get_locale(), 0, 2 );
		$page  = '1252';
		foreach ( $pages as $code => $langs ) {
			if ( in_array( $lang, $langs, true ) ) {
				$page = (string) $code;
			}
		}

		$lines = explode( "\n", $text );
		foreach ( $lines as $i => $line ) {
			if ( mb_check_encoding( $line, 'UTF-8' ) ) {
				continue;
			}
			// iconv knows every page above; mbstring only some of them.
			$out         = function_exists( 'iconv' ) ? iconv( 'CP' . $page, 'UTF-8//IGNORE', $line ) : false;
			$lines[ $i ] = is_string( $out ) && '' !== $out ? $out : (string) mb_convert_encoding( $line, 'UTF-8', 'Windows-1252' );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Drop a leading UTF-8 byte-order mark, if the spreadsheet wrote one.
	 *
	 * The mark is built from its bytes rather than pasted in, so this file
	 * never contains a stray BOM of its own for an editor to normalise away.
	 */
	private static function strip_bom( string $text ): string {
		$bom = pack( 'C3', 0xEF, 0xBB, 0xBF );

		return 0 === strncmp( $text, $bom, 3 ) ? substr( $text, 3 ) : $text;
	}

	/** One cell: a trimmed string, never a number. */
	private static function cell( $value ): string {
		return trim( (string) $value );
	}

	/** The number conventions a merchant can pin the file to. */
	public static function formats(): array {
		return array(
			'auto'  => __( 'Detect automatically', 'purchasedesk-for-woocommerce' ),
			'dot'   => __( '1,234.56 — dot is the decimal point', 'purchasedesk-for-woocommerce' ),
			'comma' => __( '1.234,56 — comma is the decimal point', 'purchasedesk-for-woocommerce' ),
		);
	}

	/** Narrow whatever the form sent to a format this class knows. */
	public static function sanitize_format( $raw ): string {
		$raw = is_string( $raw ) ? $raw : '';

		return isset( self::formats()[ $raw ] ) ? $raw : 'auto';
	}

	/* --------------------------------------------------------------------- *
	 * Column mapping
	 * --------------------------------------------------------------------- */

	/**
	 * Auto-map the header against the names real exports actually use. The
	 * merchant can override every one of these on the preview screen — this only
	 * saves the common case from six dropdowns.
	 *
	 * @param string[] $header Header cells.
	 * @return array<string,int> field => column index (-1 = not mapped).
	 */
	public static function guess_map( array $header ): array {
		$aliases = array(
			'match'         => array( 'sku', 'barcode', 'ean', 'gtin', 'upc', 'code', 'product sku', 'item' ),
			'cost'          => array( 'cost', 'cost price', 'purchase price', 'unit cost', 'buy price', 'cogs', 'cost of goods' ),
			'supplier'      => array( 'supplier', 'vendor', 'supplier name', 'manufacturer' ),
			'supplier_sku'  => array( 'supplier sku', 'vendor sku', 'supplier code', 'supplier ref', 'reference' ),
			'reorder_point' => array( 'reorder point', 'reorder level', 'min stock', 'minimum stock', 'restock level', 'low stock' ),
			'min_order_qty' => array( 'min order qty', 'minimum order', 'moq', 'order qty', 'default qty', 'pack size' ),
		);

		$normalised = array();
		foreach ( $header as $i => $label ) {
			$normalised[ $i ] = trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( $label ) ) );
		}

		$map   = array_fill_keys( array_keys( self::fields() ), -1 );
		$taken = array();

		foreach ( $aliases as $field => $names ) {
			foreach ( $normalised as $i => $label ) {
				if ( isset( $taken[ $i ] ) || '' === $label ) {
					continue;
				}
				if ( in_array( $label, $names, true ) ) {
					$map[ $field ] = (int) $i;
					$taken[ $i ]   = true;
					break;
				}
			}
		}

		return $map;
	}

	/**
	 * Sanitize a mapping that came back from the form. Anything out of range
	 * becomes "not mapped" rather than an undefined index later.
	 *
	 * @param array<string,mixed> $raw    Submitted map.
	 * @param int                 $width  Number of header columns.
	 * @return array<string,int>
	 */
	public static function sanitize_map( array $raw, int $width ): array {
		$map = array();

		foreach ( array_keys( self::fields() ) as $field ) {
			$i             = isset( $raw[ $field ] ) ? (int) $raw[ $field ] : -1;
			$map[ $field ] = ( $i >= 0 && $i < $width ) ? $i : -1;
		}

		return $map;
	}

	/* --------------------------------------------------------------------- *
	 * Dry run
	 * --------------------------------------------------------------------- */

	/**
	 * Work out what each row WOULD do. No writes, no side effects.
	 *
	 * @param array<int, string[]> $rows Body rows.
	 * @param array<string,int>    $map  field => column index.
	 * @param bool                 $create_suppliers Whether an unknown supplier name would be created.
	 * @param string               $format           Number convention: auto|dot|comma.
	 * @return array{rows: array<int,array>, counts: array<string,int>}
	 */
	public static function analyse( array $rows, array $map, bool $create_suppliers, string $format = 'auto' ): array {
		$result = array(
			'rows'   => array(),
			'counts' => array(
				'update'   => 0,
				'skip'     => 0,
				'error'    => 0,
				'new_sups' => 0,
			),
		);

		// Suppliers are matched by name, so the lookup is built once rather than
		// once per row — a 5000-row file would otherwise be 5000 queries.
		$known    = self::supplier_index();
		$will_add = array();

		// Resolve every code first, then warm the post cache for the whole batch
		// in ONE query. Without this each row's wc_get_product() went to the
		// database cold — the same prime Catalog::search() and Planning::page()
		// already do.
		$resolved = array();

		foreach ( $rows as $i => $row ) {
			$code = self::col( $row, $map, 'match' );

			if ( '' !== $code ) {
				$resolved[ $i ] = self::find_product( $code );
			}
		}

		$found = array_values( array_filter( $resolved ) );

		if ( $found ) {
			_prime_post_caches( array_unique( $found ), false, true );
		}

		foreach ( $rows as $i => $row ) {
			$line   = $i + 2; // +1 for the header, +1 because humans count from 1.
			$errors = array();
			$values = array();

			$code = self::col( $row, $map, 'match' );

			if ( '' === $code ) {
				++$result['counts']['error'];
				$result['rows'][] = array(
					'line'    => $line,
					'code'    => '',
					'product' => '',
					'action'  => 'error',
					'errors'  => array( __( 'No SKU or barcode in this row.', 'purchasedesk-for-woocommerce' ) ),
					'values'  => array(),
				);
				continue;
			}

			$product_id = $resolved[ $i ] ?? self::find_product( $code );

			if ( ! $product_id ) {
				++$result['counts']['error'];
				$result['rows'][] = array(
					'line'    => $line,
					'code'    => $code,
					'product' => '',
					'action'  => 'error',
					/* translators: %s: SKU or barcode from the file. */
					'errors'  => array( sprintf( __( 'No product matches %s.', 'purchasedesk-for-woocommerce' ), $code ) ),
					'values'  => array(),
				);
				continue;
			}

			$product = wc_get_product( $product_id );
			$name    = $product ? $product->get_name() : '';

			// --- cost ---------------------------------------------------------
			$raw_cost = self::col( $row, $map, 'cost' );
			if ( '' !== $raw_cost ) {
				$cost = self::number( $raw_cost, $format );
				if ( null === $cost || $cost < 0 ) {
					/* translators: %s: the value from the file. */
					$errors[] = sprintf( __( 'Cost "%s" is not a number.', 'purchasedesk-for-woocommerce' ), $raw_cost );
				} elseif ( $cost > Number::MAX ) {
					$errors[] = Number::message( 'number_large' );
				} else {
					$values['cost'] = $cost;
				}
			}

			// --- supplier -----------------------------------------------------
			$raw_sup = self::col( $row, $map, 'supplier' );
			if ( '' !== $raw_sup ) {
				$key = self::supplier_key( $raw_sup );

				if ( isset( $known[ $key ] ) ) {
					$values['supplier_id'] = $known[ $key ];
				} elseif ( $create_suppliers ) {
					$values['supplier_new'] = $raw_sup;
					if ( ! isset( $will_add[ $key ] ) ) {
						$will_add[ $key ] = true;
						++$result['counts']['new_sups'];
					}
				} else {
					/* translators: %s: supplier name from the file. */
					$errors[] = sprintf( __( 'No supplier named "%s". Tick "create missing suppliers" or add it first.', 'purchasedesk-for-woocommerce' ), $raw_sup );
				}
			}

			// --- plain text ---------------------------------------------------
			$raw_ssku = self::col( $row, $map, 'supplier_sku' );
			if ( '' !== $raw_ssku ) {
				$values['supplier_sku'] = $raw_ssku;
			}

			// --- numbers ------------------------------------------------------
			foreach ( array( 'reorder_point', 'min_order_qty' ) as $field ) {
				$raw = self::col( $row, $map, $field );
				if ( '' === $raw ) {
					continue;
				}

				$number = self::number( $raw, $format );
				if ( null === $number || $number < 0 ) {
					$errors[] = sprintf(
						/* translators: 1: column label, 2: the value from the file. */
						__( '%1$s "%2$s" is not a number.', 'purchasedesk-for-woocommerce' ),
						self::fields()[ $field ],
						$raw
					);
					continue;
				}

				if ( $number > Number::MAX ) {
					$errors[] = Number::message( 'number_large' );
				} elseif ( 'min_order_qty' === $field && Number::whole_stock() && floor( $number ) !== $number ) {
					$errors[] = Number::message( 'qty_fraction' );
				}

				$values[ $field ] = $number;
			}

			if ( $errors ) {
				$action = 'error';
				++$result['counts']['error'];
			} elseif ( $values ) {
				$action = 'update';
				++$result['counts']['update'];
			} else {
				$action = 'skip';
				++$result['counts']['skip'];
			}

			$result['rows'][] = array(
				'line'    => $line,
				'code'    => $code,
				'product' => $name,
				'action'  => $action,
				'errors'  => $errors,
				'values'  => $values,
			);
		}

		return $result;
	}

	/* --------------------------------------------------------------------- *
	 * Commit
	 * --------------------------------------------------------------------- */

	/**
	 * How many rows one request writes before handing back for a continuation.
	 *
	 * A product save is a handful of queries plus every hook WooCommerce and its
	 * extensions have on it; a few hundred of them is a comfortable request on
	 * shared hosting, five thousand is not. The screen resumes automatically, so
	 * the merchant sees progress rather than a timeout.
	 */
	public const COMMIT_CHUNK = 200;

	/**
	 * Apply an analysed run.
	 *
	 * Rows that carry an error are skipped, never half-applied: a row is all of
	 * its values or none of them. Writes a bounded SLICE per call — pass the
	 * offset back in to continue — and returns where it stopped.
	 *
	 * @param array<int, string[]> $rows             Body rows.
	 * @param array<string,int>    $map              field => column index.
	 * @param bool                 $create_suppliers Create suppliers named in the file.
	 * @param string               $format           Number convention: auto|dot|comma.
	 * @param int                  $offset           Row to resume from.
	 * @param array<string,int>    $counts           Running totals from earlier slices.
	 * @return array<string,int> counts, plus `offset` (where to resume) and `done`.
	 */
	public static function commit( array $rows, array $map, bool $create_suppliers, string $format = 'auto', int $offset = 0, array $counts = array() ): array {
		$counts = array_merge(
			array(
				'updated'   => 0,
				'skipped'   => 0,
				'failed'    => 0,
				'suppliers' => 0,
			),
			$counts
		);

		$total = count( $rows );
		$slice = array_slice( $rows, $offset, self::COMMIT_CHUNK, true );
		$plan  = self::analyse( $slice, $map, $create_suppliers, $format );

		$created = array();

		foreach ( $plan['rows'] as $row ) {
			if ( 'error' === $row['action'] ) {
				++$counts['failed'];
				continue;
			}

			if ( 'skip' === $row['action'] ) {
				++$counts['skipped'];
				continue;
			}

			$product = wc_get_product( self::find_product( $row['code'] ) );
			if ( ! $product ) {
				++$counts['failed'];
				continue;
			}

			$values = $row['values'];

			// A supplier named in the file but not yet on the site. Created once
			// per name, not once per row that mentions it. The index is rebuilt
			// per slice, so a name first seen in slice 1 is matched — not
			// recreated — in slice 2.
			if ( isset( $values['supplier_new'] ) ) {
				$key = self::supplier_key( $values['supplier_new'] );

				if ( ! isset( $created[ $key ] ) ) {
					$id = Suppliers::create( $values['supplier_new'] );
					if ( $id ) {
						$created[ $key ] = $id;
						++$counts['suppliers'];
					}
				}

				if ( isset( $created[ $key ] ) ) {
					$values['supplier_id'] = $created[ $key ];
				}
			}

			$old_cost = null;
			$new_cost = null;

			if ( array_key_exists( 'cost', $values ) ) {
				// Through the ecosystem resolver, so the imported figure lands on
				// core Cost of Goods and the shared key the sibling plugins read —
				// not in a private table only this plugin can see.
				$old_cost = Cost::get( $product );
				$new_cost = (float) $values['cost'];

				Cost::apply( $product, $new_cost );
			}

			if ( isset( $values['supplier_id'] ) ) {
				$product->update_meta_data( Suite::SUPPLIER_META, (int) $values['supplier_id'] );
			}

			if ( isset( $values['supplier_sku'] ) ) {
				$product->update_meta_data( Suite::SUPPLIER_SKU_META, $values['supplier_sku'] );
			}

			if ( array_key_exists( 'reorder_point', $values ) ) {
				$product->update_meta_data( Fields::META_REORDER, (float) $values['reorder_point'] );
			}

			if ( array_key_exists( 'min_order_qty', $values ) ) {
				$product->update_meta_data( Fields::META_MIN_ORDER, (float) $values['min_order_qty'] );
			}

			$product->save();

			// apply() cannot fire this itself — at the moment it runs the value is
			// not persisted, so a listener would read the old figure. The suite
			// contract promises an event for every successful write, and this is
			// the biggest cost writer in the plugin.
			if ( null !== $new_cost ) {
				Cost::announce(
					$product,
					$new_cost,
					$old_cost,
					array(
						'source' => 'purchasedesk-for-woocommerce',
						'reason' => 'csv_import',
						'ref'    => (int) $row['line'],
					)
				);
			}

			++$counts['updated'];
		}

		$counts['offset'] = min( $total, $offset + self::COMMIT_CHUNK );
		$counts['done']   = $counts['offset'] >= $total ? 1 : 0;

		// A changed reorder point changes what is due; the badge caches that.
		Reorder::flush_count();
		Insights::flush_gaps();

		return $counts;
	}

	/* --------------------------------------------------------------------- *
	 * Helpers
	 * --------------------------------------------------------------------- */

	/**
	 * One mapped cell, or '' when the field is not mapped.
	 *
	 * Sanitized HERE rather than at each use: every value that leaves this class
	 * either becomes post meta or a post title, and a cell arrives from a file the
	 * merchant did not necessarily write.
	 */
	private static function col( array $row, array $map, string $field ): string {
		$i = isset( $map[ $field ] ) ? (int) $map[ $field ] : -1;

		if ( $i < 0 || ! isset( $row[ $i ] ) ) {
			return '';
		}

		return trim( sanitize_text_field( (string) $row[ $i ] ) );
	}

	/**
	 * SKU first, then any barcode key. Both compared as strings.
	 *
	 * Deliberately NOT Catalog::by_code(): that one falls back to treating a bare
	 * number as a product id, which is the right call for a scanner at a
	 * receiving bench and a disaster here — a column of numeric supplier codes
	 * would write costs onto whatever products happen to hold those post ids,
	 * with the preview showing real product names all the way down.
	 */
	private static function find_product( string $code ): int {
		$id = (int) wc_get_product_id_by_sku( $code );

		return $id ? $id : Catalog::by_barcode( $code );
	}

	/**
	 * Read a number written in any of the formats a spreadsheet exports.
	 *
	 * The rule that matters, learned the expensive way: in `auto` mode a LONE DOT
	 * is always a decimal point, never a thousands separator. The obvious-looking
	 * "1-3 digits, dot, exactly 3 digits => thousands group" shortcut also matches
	 * `0.750`, `2.250` and `12.500` — every three-decimal unit cost there is — and
	 * silently multiplied them by a thousand. A merchant importing a 0.750 cost got
	 * 750. There is no shape test that separates `1.234` (one thousand) from
	 * `1.234` (one and a bit), because there isn't one: it is the same string. So
	 * auto takes the reading that cannot destroy a small number, and a file that
	 * really does write thousands with dots is told so through the format select —
	 * which is exactly why that select exists.
	 *
	 * A comma is different: `1,234` is a valid thousands GROUPING and `1,50` is
	 * not, so the grouping shape is real evidence there and is used.
	 *
	 * Anything this cannot read is refused (null) rather than coerced. A rejected
	 * row shows up in the preview as an error the merchant can fix; a silently
	 * coerced one becomes a wrong price nobody notices.
	 *
	 * @param string $raw    The cell.
	 * @param string $format auto|dot|comma.
	 */
	public static function number( string $raw, string $format = 'auto' ): ?float {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return null;
		}

		// A percentage is not an amount. Coercing "12,5%" to 12.5 would write a
		// discount rate into a cost column and look entirely plausible.
		if ( false !== strpos( $raw, '%' ) ) {
			return null;
		}

		$negative = false;

		// Accounting notation: (12.50) means -12.50. Stripping the brackets and
		// keeping the sign is right; stripping them and losing it is not.
		if ( 1 === preg_match( '/^\((.*)\)$/', $raw, $wrapped ) ) {
			$negative = true;
			$raw      = $wrapped[1];
		}

		// Currency symbols, thin spaces, NBSP, thousands spaces — everything but
		// the digits and the three characters that can carry meaning.
		$raw = (string) preg_replace( '/[^0-9,.\-]/u', '', $raw );

		if ( '' === $raw ) {
			return null;
		}

		if ( 0 === strpos( $raw, '-' ) ) {
			$negative = ! $negative;
			$raw      = substr( $raw, 1 );
		}

		// A sign anywhere else means this is not a single number.
		if ( false !== strpos( $raw, '-' ) ) {
			return null;
		}

		$dots   = substr_count( $raw, '.' );
		$commas = substr_count( $raw, ',' );

		if ( 'dot' === $format ) {
			$value = self::assemble( $raw, '.', ',', $dots, $commas );
		} elseif ( 'comma' === $format ) {
			$value = self::assemble( $raw, ',', '.', $commas, $dots );
		} elseif ( $dots > 0 && $commas > 0 ) {
			// Both present: whichever comes LAST is the decimal separator.
			$value = strrpos( $raw, '.' ) > strrpos( $raw, ',' )
				? self::assemble( $raw, '.', ',', $dots, $commas )
				: self::assemble( $raw, ',', '.', $commas, $dots );
		} elseif ( $commas > 0 ) {
			// A lone comma is a decimal point UNLESS the cell is a well-formed
			// thousands grouping ("1,234", "12,345,678").
			$value = preg_match( '/^[0-9]{1,3}(,[0-9]{3})+$/', $raw )
				? str_replace( ',', '', $raw )
				: self::assemble( $raw, ',', '.', $commas, $dots );
		} else {
			// A lone dot is a decimal point. Always. See the docblock.
			$value = self::assemble( $raw, '.', ',', $dots, $commas );
		}

		if ( null === $value || ! is_numeric( $value ) ) {
			return null;
		}

		return $negative ? -( (float) $value ) : (float) $value;
	}

	/**
	 * Turn one cell into a plain decimal string under a KNOWN convention.
	 *
	 * The grouping separator must appear only in well-formed groups; "12.34.56"
	 * and "1,2,3" are not numbers in any convention and are refused rather than
	 * flattened into 123456 and 123.
	 *
	 * @param string $raw          Digits and separators only, unsigned.
	 * @param string $decimal      The separator acting as the decimal point.
	 * @param string $group        The separator acting as the thousands mark.
	 * @param int    $decimal_seen How many times the decimal separator occurs.
	 * @param int    $group_seen   How many times the grouping separator occurs.
	 */
	private static function assemble( string $raw, string $decimal, string $group, int $decimal_seen, int $group_seen ): ?string {
		// Two decimal points is not a number.
		if ( $decimal_seen > 1 ) {
			return null;
		}

		if ( $group_seen > 0 ) {
			$integer = $decimal_seen > 0 ? substr( $raw, 0, (int) strpos( $raw, $decimal ) ) : $raw;

			if ( ! preg_match( '/^[0-9]{1,3}(' . preg_quote( $group, '/' ) . '[0-9]{3})+$/', $integer ) ) {
				return null;
			}

			$raw = str_replace( $group, '', $raw );
		}

		if ( '.' !== $decimal ) {
			$raw = str_replace( $decimal, '.', $raw );
		}

		// "5." and ".5" are both real spreadsheet output; anything else with a
		// stray separator is not.
		return preg_match( '/^[0-9]*\.?[0-9]*$/', $raw ) && preg_match( '/[0-9]/', $raw ) ? $raw : null;
	}

	/**
	 * name => id, for EVERY supplier.
	 *
	 * Suppliers::all() defaults to 200 for screen listings. Inheriting that here
	 * would silently make supplier 201 unmatchable, so an import would create a
	 * duplicate of a supplier that already exists — and the merchant would only
	 * find out later, looking at two identical names.
	 */
	private static function supplier_index(): array {
		$index = array();

		foreach ( Suppliers::all( array( 'posts_per_page' => -1 ) ) as $supplier ) {
			$index[ self::supplier_key( $supplier->post_title ) ] = (int) $supplier->ID;
		}

		return $index;
	}

	/**
	 * Match supplier names the way a human would: case and spacing do not count.
	 *
	 * Turkish has four i's, and they count as one letter here. The capital of
	 * "ı" is "I" and the capital of "i" is "İ", and mb_strtolower() turns "İ"
	 * into an "i" followed by a combining dot - so a file typed in capitals
	 * ("IŞIK TEKSTİL") never matched the supplier "Işık Tekstil", and every
	 * import created that supplier a second time. Folding both to a plain "i"
	 * costs nothing in any other language.
	 */
	private static function supplier_key( string $name ): string {
		$name = str_replace( array( 'İ', 'ı' ), 'i', $name );

		return trim( preg_replace( '/\s+/u', ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name ) ) );
	}
}
