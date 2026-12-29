<?php
/**
 * Reads a redirect map.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use InvalidArgumentException;

/** A CSV with old_url, expected_url and an optional expected_status. Other columns are ignored. */
final class MapFile {

	private const STATUSES = array( '200', '301', '302', '303', '307', '308', '404', '410' );

	/**
	 * @param list<MapRow>      $rows     Usable rows.
	 * @param array<int,string> $problems Reason by line number, for rows that cannot be used.
	 */
	private function __construct( public readonly array $rows, public readonly array $problems ) {}

	/**
	 * @param string $csv  File contents: commas, semicolons or tabs, as spreadsheets export them.
	 * @param string $home Address of the site, for rows that hold only a path.
	 * @throws InvalidArgumentException When the header or the rows are missing.
	 */
	public static function parse( string $csv, string $home ): self {
		if ( strlen( $csv ) > 1048576 || ! preg_match( '//u', $csv ) ) {
			throw new InvalidArgumentException( 'Use a UTF-8 map up to 1 MiB.' );
		}
		$csv       = str_replace( array( "\r\n", "\r" ), "\n", (string) preg_replace( '/^\x{FEFF}/u', '', $csv ) );
		$header    = strstr( $csv . "\n", "\n", true );
		$counts    = array_map(
			static fn( string $delimiter ): int => substr_count( (string) $header, $delimiter ),
			array(
				','  => ',',
				';'  => ';',
				"\t" => "\t",
			)
		);
		$delimiter = (string) array_search( max( $counts ), $counts, true );
		$columns   = null;
		$rows      = array();
		$problems  = array();
		foreach ( self::records( $csv, $delimiter ) as $line => $cells ) {
			if ( null === $columns ) {
				$columns = array_flip( array_map( strtolower( ... ), $cells ) );
				if ( ! isset( $columns['old_url'], $columns['expected_url'] ) ) {
					break;
				}
				continue;
			}
			if ( count( $rows ) + count( $problems ) >= 2000 ) {
				throw new InvalidArgumentException( 'Split the file into parts of up to 2,000 rows.' );
			}
			$row = self::row( $line, $cells[ $columns['old_url'] ] ?? '', $cells[ $columns['expected_url'] ] ?? '', $cells[ $columns['expected_status'] ?? -1 ] ?? '', $home );
			if ( $row instanceof MapRow ) {
				$rows[] = $row;
			} else {
				$problems[ $line ] = $row;
			}
		}
		if ( array() === $rows && array() === $problems ) {
			throw new InvalidArgumentException( 'The map needs a header with old_url and expected_url, and at least one row.' );
		}
		return new self( $rows, $problems );
	}

	/** @return iterable<int,list<string>> Trimmed cells by the line number on which the record starts. */
	private static function records( string $csv, string $delimiter ): iterable {
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- memory, not a file.
		if ( false === $stream ) {
			return;
		}
		fwrite( $stream, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $stream );
		$line = 1;
		while ( true ) {
			$start = (int) ftell( $stream );
			$cells = fgetcsv( $stream, null, $delimiter, '"', '' );
			if ( false === $cells ) {
				break;
			}
			$cells = array_map( static fn( ?string $cell ): string => trim( (string) $cell ), $cells );
			if ( '' !== implode( '', $cells ) ) {
				yield $line => $cells;
			}
			$line += substr_count( $csv, "\n", $start, (int) ftell( $stream ) - $start );
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/** @return MapRow|string The row, or why it cannot be used. */
	private static function row( int $line, string $old, string $expected, string $status, string $home ): MapRow|string {
		$old_url = self::address( $old, $home );
		if ( null === $old_url ) {
			return 'old_url is missing or not a web address';
		}
		if ( '' !== $status && ! in_array( $status, self::STATUSES, true ) ) {
			return 'expected_status is not one of ' . implode( ', ', self::STATUSES );
		}
		$status       = '' === $status ? null : (int) $status;
		$expected_url = self::address( $expected, $home );
		$row          = new MapRow( $line, $old_url, $expected_url, $status );
		if ( $row->is_removed() ) {
			return '' === $expected ? $row : "expected_url must be empty when the address should answer $status";
		}
		if ( 200 === $status ) {
			$kept = '' === $expected || ( null !== $expected_url && Url::same( $old_url, $expected_url ) );
			return $kept ? new MapRow( $line, $old_url, $old_url, $status ) : 'expected_url must be empty or the same address when the page is kept (200)';
		}
		return null === $expected_url ? 'expected_url is missing or not a web address' : $row;
	}

	private static function address( string $value, string $home ): ?string {
		$url = str_starts_with( $value, '/' ) ? Url::resolve( $home, $value ) : $value;
		return null === Url::origin( $url ) ? null : $url;
	}
}
