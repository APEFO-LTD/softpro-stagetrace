<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\RedirectMap\MapFile;
use SoftPro\Stagetrace\RedirectMap\MapRow;

final class MapFileTest extends TestCase {

	private const HOME = 'https://example.com';

	#[DataProvider( 'dialects' )]
	public function test_reads_common_spreadsheet_exports( string $csv ): void {
		$map = MapFile::parse( $csv, self::HOME );

		self::assertSame( array(), $map->problems );
		self::assertEquals(
			array(
				new MapRow( 2, 'https://example.com/old/', 'https://example.com/new/', 301 ),
				new MapRow( 3, 'https://example.com/a,b;c/', 'https://example.com/d/', null ),
			),
			$map->rows
		);
	}

	/** @return array<string,array{string}> */
	public static function dialects(): array {
		return array(
			'commas'                 => array( "old_url,expected_url,expected_status\n/old/,/new/,301\n\"/a,b;c/\",/d/,\n" ),
			'semicolons, BOM, CRLF'  => array( "\u{FEFF}old_url;expected_url;expected_status\r\n/old/;/new/;301\r\n\"/a,b;c/\";/d/;\r\n" ),
			'tabs, another order'    => array( "expected_status\told_url\tnote\texpected_url\n301\t/old/\tx\t/new/\n\t/a,b;c/\t\t/d/\n" ),
			'spaces and full URLs'   => array( "Old_URL, Expected_URL ,expected_status\n https://example.com/old/ , https://example.com/new/ , 301\n\"/a,b;c/\",/d/\n" ),
		);
	}

	public function test_empty_lines_do_not_shift_line_numbers(): void {
		$map = MapFile::parse( "old_url,expected_url\n\n/a/,/b/\n,\n/c/,/d/\n", self::HOME );

		self::assertSame( array( 3, 5 ), array_map( static fn( MapRow $row ): int => $row->line, $map->rows ) );
		self::assertSame( array(), $map->problems );
	}

	public function test_a_quoted_line_break_does_not_shift_line_numbers(): void {
		$map = MapFile::parse( "old_url,expected_url,note\n/a/,/b/,\"two\nlines\"\n/c/,/d/,\n", self::HOME );

		self::assertSame( array( 2, 4 ), array_map( static fn( MapRow $row ): int => $row->line, $map->rows ) );
	}

	#[DataProvider( 'bad_rows' )]
	public function test_names_the_line_of_a_row_it_cannot_use( string $row, string $reason ): void {
		$map = MapFile::parse( "old_url,expected_url,expected_status\n$row\n/ok/,/fine/,\n", self::HOME );

		self::assertCount( 1, $map->rows );
		self::assertCount( 1, $map->problems );
		self::assertStringContainsString( $reason, $map->problems[2] );
	}

	/** @return array<string,array{string,string}> */
	public static function bad_rows(): array {
		return array(
			'no old address'           => array( ',/b/,', 'old_url' ),
			'no expected address'      => array( '/a/,,', 'expected_url' ),
			'not an address'           => array( 'mailto:x@example.com,/b/,', 'old_url' ),
			'unknown status'           => array( '/a/,/b/,moved', 'expected_status' ),
			'a status it cannot check' => array( '/a/,/b/,500', 'expected_status' ),
			'gone, but with a target'  => array( '/a/,/b/,410', 'expected_url' ),
			'kept, but with a target'  => array( '/a/,/b/,200', 'expected_url' ),
		);
	}

	public function test_a_removed_or_kept_page_needs_no_target(): void {
		$map = MapFile::parse( "old_url,expected_url,expected_status\n/gone/,,410\n/kept/,,200\n/same/,/same/,200\n", self::HOME );

		self::assertSame( array(), $map->problems );
		self::assertSame( array( null, 'https://example.com/kept/', 'https://example.com/same/' ), array_map( static fn( MapRow $row ): ?string => $row->expected, $map->rows ) );
	}

	#[DataProvider( 'bad_files' )]
	public function test_refuses_a_file_without_the_two_columns( string $csv ): void {
		$this->expectException( InvalidArgumentException::class );
		MapFile::parse( $csv, self::HOME );
	}

	/** @return array<string,array{string}> */
	public static function bad_files(): array {
		return array(
			'empty'     => array( '' ),
			'no header' => array( "/a/,/b/\n" ),
			'no rows'   => array( "old_url,expected_url\n" ),
		);
	}
}
