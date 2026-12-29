<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Traces;

use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Severity;
use wpdb;

/** A row-window scan. Read only an explicit content scope, never store source values. */
final class DatabaseScanner {
	private const TABLES  = array(
		'posts'                  => array( 'post_content', 'post_title', 'post_excerpt', 'guid', 'post_content_filtered' ),
		'postmeta'               => array( 'meta_value' ),
		'options'                => array( 'option_value' ),
		'terms'                  => array( 'name', 'slug' ),
		'term_taxonomy'          => array( 'description' ),
		'termmeta'               => array( 'meta_value' ),
		'redirection_items'      => array( 'url', 'action_data' ),
		'rank_math_redirections' => array( 'sources', 'url_to' ),
		'prli_links'             => array( 'url' ),
		'yoast_indexable'        => array( 'permalink', 'canonical', 'open_graph_image', 'twitter_image' ),
		'wc_webhooks'            => array( 'delivery_url' ),
	);
	private const CONTEXT = array(
		'posts'    => array( 'post_type', 'post_status' ),
		'options'  => array( 'option_name' ),
		'postmeta' => array( 'meta_key', 'post_id' ),
		'termmeta' => array( 'meta_key' ),
	);
	/** Names that may hold a secret, an order or a person. Such a row is counted, its value is never read. */
	private const PROTECTED = 'secret|password|passwd|token|oauth|license|licence|session|api[_-]?key|(^|[^a-z])(pass|passphrase|auth|authentication|authorization|payments?|keys?|customers?|billing|shipping|orders?|backups?|cookies?|private|logs?)([^a-z]|$)';
	public function __construct( private wpdb $db, private HostMatcher $matcher, private TraceClassifier $classifier ) {}
	/**
	 * @return list<string>
	 */
	public static function scope(): array {
		return array_keys( self::TABLES );
	}
	/**
	 * @return list<Finding>
	 */
	public function findings(): array {
		$state = array();
		do {
			$done = $this->step( $state );
		} while ( ! $done );
		return self::results( $state );
	}
	/**
	 * @param array<string,mixed> $s
	 * @param list<string> $exclude
	 * @param array<string,list<string>> $custom
	 */
	public function step( array &$s, array $exclude = array(), array $custom = array() ): bool {
		$show = $this->db->suppress_errors( true );
		try {
			if ( ! $s ) {
				$names = $this->db->get_col( $this->db->prepare( 'SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type=%s AND table_name LIKE %s ORDER BY table_name LIMIT 1001', 'BASE TABLE', $this->db->esc_like( $this->db->prefix ) . '%' ) );
				$s     = array(
					'index'    => 0,
					'tables'   => array(),
					'rows'     => 0,
					'batches'  => 0,
					'groups'   => array(),
					'withheld' => array(),
					'unknown'  => array(),
					'excluded' => 0,
					'after'    => null,
				);
				if ( $this->db->last_error || ! $names || count( $names ) > 1000 ) {
					$s['unknown']['inventory'] = 'Table inventory unavailable or exceeds 1,000 tables.';
					return true;
				}
				foreach ( $names as $table ) {
					if ( ! str_starts_with( $table, $this->db->prefix ) ) {
						continue;
					}
					$name = substr( $table, strlen( $this->db->prefix ) );
					if ( ( isset( self::TABLES[ $name ] ) || isset( $custom[ $name ] ) ) && ! in_array( $name, $exclude, true ) ) {
						$s['tables'][] = $name;
					} else {
						++$s['excluded'];
					}
				}
				foreach ( array( 'posts', 'options', 'postmeta' ) as $required ) {
					if ( ! in_array( $required, $s['tables'], true ) ) {
						$s['unknown'][ $required ] = in_array( $required, $exclude, true ) ? 'Core table excluded in the profile.' : 'Core table unavailable.';
					}
				}
				foreach ( array_keys( $custom ) as $name ) {
					if ( ! in_array( $name, $s['tables'], true ) ) {
						$s['unknown'][ $name ] = 'Requested table unavailable.';
					}
				}
				if ( ! $s['tables'] ) {
					$s['unknown']['scope'] = 'No eligible tables.';
				}
			}
			if ( ! isset( $s['tables'][ $s['index'] ] ) ) {
				return true;
			}
			$name = $s['tables'][ $s['index'] ];
			if ( ++$s['batches'] > 100000 ) {
				$s['unknown']['budget'] = 'Scan batch budget reached.';
				return true;
			}
			if ( $this->batch( $s, $name, self::TABLES[ $name ] ?? $custom[ $name ] ) ) {
				++$s['index'];
				$s['after'] = null;
				unset( $s['signature'] );
			}
			return $s['index'] >= count( $s['tables'] );
		} finally {
			$this->db->suppress_errors( $show ); }
	}
	/** @phpstan-impure */
	private function failed(): bool {
		$last_error = $this->db->last_error;
		if ( '' === $last_error ) {
			return false;
		}
		do_action( 'softpro_stagetrace_read_error', 'database' );
		return true;
	}
	/**
	 * @param array<string,mixed> $s
	 * @param list<string> $wanted
	 */
	private function batch( array &$s, string $name, array $wanted ): bool {
		$db    = $this->db;
		$table = $db->prefix . $name;
		$meta  = $db->get_results( $db->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		if ( $this->failed() || ! $meta ) {
			$s['unknown'][ $name ] = 'Cannot inspect table.';
			return true;
		}
		$signature = hash( 'sha256', wp_json_encode( $meta ) );
		if ( isset( $s['signature'] ) && $s['signature'] !== $signature ) {
			$s['unknown'][ $name ] = 'Schema changed during the scan.';
			return true;
		}
		$s['signature'] = $signature;
		$keys           = array_values( array_filter( $meta, static fn( $c ) => 'PRI' === $c['Key'] ) );
		$text           = array_column( array_filter( $meta, static fn( $c ) => preg_match( '/char|text|json/i', $c['Type'] ) ), 'Field' );
		$columns        = array_intersect( $wanted, $text );
		if ( ! isset( self::TABLES[ $name ] ) && array_diff( $wanted, $columns ) ) {
			$s['unknown'][ $name ] = 'A selected custom column is missing or not textual.';
		}
		if ( count( $keys ) !== 1 || ! preg_match( '/int/i', $keys[0]['Type'] ) || ! $columns ) {
			$s['unknown'][ $name ] = 'No supported numeric primary key or content columns.';
			return true;
		}
		$key     = $keys[0]['Field'];
		$context = self::CONTEXT[ $name ] ?? TraceClassifier::context_columns( $name );
		$fields  = array( $db->prepare( '%i AS scan_id', $key ) );
		foreach ( $context as $c ) {
			$fields[] = $db->prepare( 'LEFT(%i,190) AS %i', $c, $c );
		}
		$where = null === $s['after'] ? '1=1' : $db->prepare( '%i > %s', $key, $s['after'] );
		$guard = '1=1';
		$open  = '1=1';
		if ( 'posts' === $name ) {
			$guard = "post_type NOT IN ('shop_order','shop_order_refund','shop_order_placehold','user_request')";
		}
		if ( in_array( $name, array( 'options', 'postmeta', 'termmeta' ), true ) ) {
			$col   = 'options' === $name ? 'option_name' : 'meta_key';
			$guard = $db->prepare( '%i NOT REGEXP %s', $col, '^softpro_stagetrace_|^_(site_)?transient_|^cron$' );
			$open  = $db->prepare( '%i NOT REGEXP %s', $col, self::PROTECTED );
			if ( 'postmeta' === $name ) {
				$guard .= $db->prepare( " AND EXISTS (SELECT 1 FROM %i p WHERE p.ID=post_id AND p.post_type NOT IN ('shop_order','shop_order_refund','shop_order_placehold','user_request'))", $db->posts );
			}
		}
		// Filter after applying the indexed range. Excluded rows still advance the watermark.
		$limits = array();
		$likes  = array();
		foreach ( $columns as $c ) {
			$limits[] = $db->prepare( 'COALESCE(OCTET_LENGTH(%i),0)', $c );
			foreach ( $this->matcher->search_terms() as $term ) {
				$likes[] = $db->prepare( 'LOWER(%i) LIKE %s', $c, '%' . $db->esc_like( $term ) . '%' );
			}
		}
		$bytes  = implode( '+', $limits );
		$found  = implode( ' OR ', $likes );
		$select = "CASE WHEN ($guard) THEN CASE WHEN NOT ($open) THEN CASE WHEN ($found) THEN 2 ELSE 0 END WHEN ($bytes)>524288 THEN -1 WHEN ($found) THEN 1 ELSE 0 END ELSE 0 END AS hit";
		$sql    = 'SELECT ' . implode( ',', $fields ) . ',' . $select . $db->prepare( ' FROM %i WHERE ', $table ) . $where . $db->prepare( ' ORDER BY %i ASC LIMIT %d', $key, 250 );
		$batch  = $db->get_results( $sql, ARRAY_A );
		if ( $this->failed() || ! is_array( $batch ) ) {
			$s['unknown'][ $name ] = 'Failed to read the next window.';
			return true;
		}
		$hits = 0;
		foreach ( $batch as $row ) {
			$id = (string) $row['scan_id'];
			if ( $s['after'] === $id ) {
				$s['unknown'][ $name ] = 'Cursor did not advance.';
				return true;
			}
			$s['after'] = $id;
			++$s['rows'];
			if ( -1 === (int) $row['hit'] ) {
				$s['large'][ $name ] ??= array();
				if ( count( $s['large'][ $name ] ) < 5 ) {
					$s['large'][ $name ][] = (int) $id;
				}
				$s['unknown'][ $name ] = 'Rows above 512 KiB omitted. Sample row IDs ' . implode( ', ', $s['large'][ $name ] );
				continue;
			}
			if ( ! $row['hit'] ) {
				continue;
			}
			if ( 2 === (int) $row['hit'] ) {
				$w          = $s['withheld'][ $name ] ?? array(
					'count' => 0,
					'ids'   => array(),
					'state' => '',
				);
				$w['state'] = hash( 'sha256', $w['state'] . $id );
				if ( ++$w['count'] <= 5 ) {
					$w['ids'][] = (int) ( $row['post_id'] ?? $id );
				}
				$s['withheld'][ $name ] = $w;
				continue;
			}
			$projection = implode( ',', array_map( fn( $c ) => $db->prepare( '%i', $c ), $columns ) );
			$data       = $db->get_row( "SELECT $projection " . $db->prepare( 'FROM %i WHERE %i = %s AND ', $table, $key, $id ) . "($guard) AND ($open) AND ($bytes)<=524288", ARRAY_A );
			if ( ! $data || $this->failed() ) {
				$s['unknown'][ $name ] = 'A matching row could not be inspected.';
				continue;
			}
			if ( 'postmeta' === $name ) {
				$parent = $db->get_row( $db->prepare( 'SELECT post_status,post_type FROM %i WHERE ID=%d', $db->posts, (int) $row['post_id'] ), ARRAY_A );
				if ( $this->failed() ) {
					$s['unknown'][ $name ] = 'Parent lookup failed.';
				}
				$row += ( $parent ? $parent : array() );
			}
			if ( isset( $row['post_type'] ) ) {
				$row['type_registered'] = post_type_exists( $row['post_type'] ) ? '1' : '';
			}
			foreach ( $data as $column => $value ) {
				$value = (string) $value;
				if ( strlen( $value ) > 32768 && substr_count( $value, '.' ) > 2000 ) {
					$s['unknown'][ $name ] = 'High-density content exceeded the matching budget.';
					continue;
				}
				$plain   = html_entity_decode( rawurldecode( rawurldecode( $value ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$plain   = str_ireplace( array( '\\/', '\\u002f', '\\u003a', '\\u0040' ), array( '/', '/', ':', '@' ), $plain );
				$matches = $this->matcher->find( $plain );
				foreach ( $matches as $kind => $hosts ) {
					if ( ! $hosts ) {
						continue;
					}
					$severity = $this->classifier->classify( $name, $column, $row );
					if ( 'emails' === $kind ) {
						$severity = Severity::Warning;
					} elseif ( Severity::Blocker === $severity && in_array( $column, array( 'post_content', 'post_excerpt', 'post_title', 'description' ), true ) ) {

						$linked = false;
						foreach ( array_keys( $hosts ) as $host ) {
							if ( preg_match( '~//(?:[^\s"\'<>/?#@]{1,512}@)?(?:[a-z0-9-]+\.)*' . preg_quote( $host, '~' ) . '~i', $plain ) ) {
								$linked = true;
							}
						}
						if ( ! $linked ) {
							$severity = Severity::Warning;
						}
					}
					$group       = "$name.$column / $kind / " . $severity->value;
					$g           = $s['groups'][ $group ] ?? array(
						'place' => "$name.$column",
						'kind'  => $kind,
						'level' => $severity->value,
						'count' => 0,
						'ids'   => array(),
						'state' => '',
						'hosts' => array(),
					);
					$g['count'] += array_sum( $hosts );
					$g['hosts']  = array_unique( array_merge( $g['hosts'], array_keys( $hosts ) ) );
					$g['state']  = hash( 'sha256', $g['state'] . $id . hash( 'sha256', $value ) );
					if ( count( $g['ids'] ) < 5 ) {
						$g['ids'][] = (int) ( $row['post_id'] ?? $id );
					}
					$s['groups'][ $group ] = $g;
				}
			}
			if ( ++$hits >= 8 ) {
				return false;
			}
		}
		return count( $batch ) < 250;
	}
	/**
	 * @param array<string,mixed> $s
	 * @return list<Finding>
	 */
	public static function results( array $s ): array {
		$out = array();
		foreach ( $s['groups'] as $group => $g ) {
			$state = $g['state'];
			unset( $g['state'] );
			$out[] = new Finding( Severity::from( $g['level'] ), 'traces', sprintf( '%s · %d %s · %s (IDs %s)', $g['place'], $g['count'], ( 'emails' === $g['kind'] ? 'email' : 'host' ) . ( 1 === $g['count'] ? ' reference' : ' references' ), implode( ', ', $g['hosts'] ), implode( ', ', $g['ids'] ) ), $g, $group, $state );
		}
		foreach ( $s['withheld'] as $name => $w ) {
			$state = $w['state'];
			unset( $w['state'] );
			$out[] = new Finding( Severity::Warning, 'traces', sprintf( '%s — %d %s a staging host under a protected name. Values not read. Check by hand (IDs %s)', $name, $w['count'], 1 === $w['count'] ? 'row holds' : 'rows hold', implode( ', ', $w['ids'] ) ), $w, "$name / protected", $state );
		}
		foreach ( $s['unknown'] as $name => $reason ) {
			$out[] = new Finding( Severity::NotVerified, 'traces', "$name — $reason", acceptable:false );
		}
		return $out;
	}
}
