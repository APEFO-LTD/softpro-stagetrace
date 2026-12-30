<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\RedirectMap\Response;

final class ResponseTest extends TestCase {

	#[DataProvider( 'answers' )]
	public function test_a_refusal_is_not_an_answer_about_the_page( Response $response, bool $refused ): void {
		self::assertSame( $refused, $response->is_refusal() );
	}

	/** @return array<string,array{Response,bool}> */
	public static function answers(): array {
		return array(
			'timeout'            => array( new Response( 0 ), true ),
			'login needed'       => array( new Response( 401 ), true ),
			'forbidden'          => array( new Response( 403 ), true ),
			'too many requests'  => array( new Response( 429 ), true ),
			'gateway error'      => array( new Response( 502 ), true ),
			'unavailable'        => array( new Response( 503 ), true ),
			'gateway timeout'    => array( new Response( 504 ), true ),
			'challenge with 200' => array( new Response( 200, challenge: true ), true ),
			'page'               => array( new Response( 200 ), false ),
			'missing page'       => array( new Response( 404 ), false ),
			'removed page'       => array( new Response( 410 ), false ),
			'fatal error'        => array( new Response( 500 ), false ),
			'redirect'           => array( new Response( 301, '/x/' ), false ),
		);
	}

	#[DataProvider( 'bodies' )]
	public function test_reads_the_canonical( string $html, ?string $canonical ): void {
		self::assertSame( $canonical, Response::canonical_in( $html ) );
	}

	/** @return array<string,array{string,?string}> */
	public static function bodies(): array {
		return array(
			'usual'             => array( '<head><link rel="canonical" href="https://example.com/a/" /></head>', 'https://example.com/a/' ),
			'other order'       => array( "<link href='https://example.com/a/?x=1&amp;y=2' rel='canonical'>", 'https://example.com/a/?x=1&y=2' ),
			'no quotes'         => array( '<link rel=canonical href=https://example.com/a/>', 'https://example.com/a/' ),
			'other links first' => array( '<link rel="stylesheet" href="/x.css"><link rel="canonical" href="/a/">', '/a/' ),
			'in a comment'      => array( '<!-- <link rel="canonical" href="/old/"> --><p>x</p>', null ),
			'none'              => array( '<head></head>', null ),
			'long comment'      => array( '<!--' . str_repeat( 'x', 1500000 ) . '--><link rel="canonical" href="/a/">', '/a/' ),
		);
	}
}
