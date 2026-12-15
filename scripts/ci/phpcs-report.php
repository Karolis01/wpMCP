<?php
/**
 * PHPCS report classifier and baseline comparator (baseline format v2).
 *
 * Usage (cwd = the directory that contains kapp-mcp/, so source lines can be read):
 *   php phpcs-report.php <report.json> <report-raw.json> <baseline.json> <out-dir> [--write-baseline] [--security-report=<json>]
 *
 *   report.json      normal PHPCS run (annotations honoured)
 *   report-raw.json  same run with --ignore-annotations (what suppressions hide)
 *   --security-report=<json>  run of a FIXED,
 *                    repo-independent ruleset (every WordPress.Security.* and
 *                    WordPress.DB.* sniff of the installed WPCS) over the same
 *                    files. Nothing in phpcs.xml.dist can narrow it.
 *
 * Fingerprint = file + sniff source + message + context, where context is a short
 * hash of the whitespace-normalised source line. Line numbers are excluded, so
 * shifting code is not "new"; the context hash means fixing one occurrence while
 * adding another identical violation elsewhere is still reported as NEW.
 *
 * Gates (exit 1 when any is non-empty):
 *   1. new violations in the normal run
 *   2. new SECURITY violations in the --ignore-annotations run: a security sniff
 *      silenced by any phpcs:ignore/disable still fails
 *   3. new suppression annotations that are bare (no sniff code), whole-file, or
 *      name a security sniff/prefix. New explicit non-security annotations
 *      are listed for review but do not fail.
 *   4. (with --security-report) a WordPress.Security.* / WordPress.DB.* violation
 *      in the fixed-ruleset run that is not in the baseline (entries or
 *      security_raw): catches <exclude>, <severity>0, properties, <arg ignore>
 *      and any other ruleset narrowing of those sniffs (NEW-FIXED-SECURITY)
 *   5. (with --security-report) a file sniffed by the fixed run but absent from
 *      the normal run: the repo ruleset skipped a plugin file (NOT-SNIFFED)
 * Exit codes: 0 pass, 1 gate failed, 2 usage/input error.
 *
 * Categories: security = WordPress.Security.* + WordPress.DB.PreparedSQL*;
 * compat = PHPCompatibility.* (testVersion 8.2-); wpcs-other = the rest.
 */

if ( $argc < 5 ) {
	fwrite( STDERR, "usage: php phpcs-report.php <report.json> <report-raw.json> <baseline.json> <out-dir> [--write-baseline] [--security-report=<json>]\n" );
	exit( 2 );
}
list( , $report_path, $raw_path, $baseline_path, $out_dir ) = $argv;
$out_dir  = rtrim( $out_dir, '/' );
$write    = false;
$sec_path = null;
foreach ( array_slice( $argv, 5 ) as $opt ) {
	if ( '--write-baseline' === $opt ) {
		$write = true;
	} elseif ( 0 === strpos( $opt, '--security-report=' ) ) {
		$sec_path = substr( $opt, strlen( '--security-report=' ) );
	} else {
		fwrite( STDERR, "unknown option: $opt\n" );
		exit( 2 );
	}
}
// Sniff families gated by the fixed-ruleset run .
const FIXED_PREFIXES = array( 'WordPress.Security.', 'WordPress.DB.' );

const SECURITY_PREFIXES = array( 'WordPress.Security.', 'WordPress.DB.PreparedSQL' );

function kapp_category( $source ) {
	foreach ( SECURITY_PREFIXES as $p ) {
		if ( 0 === strpos( $source, $p ) ) {
			return 'security';
		}
	}
	return 0 === strpos( $source, 'PHPCompatibility' ) ? 'compat' : 'wpcs-other';
}

function kapp_load_report( $path ) {
	$raw = @file_get_contents( $path );
	$rep = is_string( $raw ) ? json_decode( $raw, true ) : null;
	if ( ! is_array( $rep ) || ! isset( $rep['files'] ) || ! is_array( $rep['files'] ) ) {
		fwrite( STDERR, "invalid or missing PHPCS JSON report: $path\n" );
		exit( 2 );
	}
	return $rep['files'];
}

/** Whitespace-normalised source line of a file (cached). */
function kapp_line( $file, $line ) {
	static $cache = array();
	if ( ! isset( $cache[ $file ] ) ) {
		$cache[ $file ] = is_file( $file ) ? file( $file, FILE_IGNORE_NEW_LINES ) : array();
	}
	$text = isset( $cache[ $file ][ $line - 1 ] ) ? $cache[ $file ][ $line - 1 ] : '';
	return preg_replace( '/\s+/', ' ', trim( $text ) );
}

function kapp_ctx( $text ) {
	return substr( sha1( $text ), 0, 12 );
}

function kapp_norm_file( $file ) {
	return preg_replace( '#^\./#', '', str_replace( '\\', '/', $file ) );
}

/**
 * Collect violations: fp => [meta, count]. $only_security restricts to that category.
 */
function kapp_collect( $files, $only_security, &$totals, &$by_source, &$by_file ) {
	$out = array();
	ksort( $files, SORT_STRING );
	foreach ( $files as $file => $info ) {
		$file = kapp_norm_file( $file );
		foreach ( $info['messages'] as $m ) {
			$source = (string) $m['source'];
			$cat    = kapp_category( $source );
			if ( $only_security && 'security' !== $cat ) {
				continue;
			}
			$type = 'ERROR' === $m['type'] ? 'ERROR' : 'WARNING';
			$ctx  = kapp_ctx( kapp_line( $file, (int) $m['line'] ) );
			$fp   = implode( "\x1f", array( $file, $source, $m['message'], $ctx ) );
			if ( ! isset( $out[ $fp ] ) ) {
				$out[ $fp ] = array(
					'file'     => $file,
					'source'   => $source,
					'message'  => $m['message'],
					'context'  => $ctx,
					'category' => $cat,
					'lines'    => array(),
					'count'    => 0,
				);
			}
			$out[ $fp ]['count']++;
			$out[ $fp ]['lines'][] = (int) $m['line'];
			if ( null !== $totals ) {
				$totals['all'][ $type ]++;
				$totals[ $cat ][ $type ]++;
				$by_source[ $source ] = ( isset( $by_source[ $source ] ) ? $by_source[ $source ] : 0 ) + 1;
				if ( ! isset( $by_file[ $file ] ) ) {
					$by_file[ $file ] = array( 'ERROR' => 0, 'WARNING' => 0 );
				}
				$by_file[ $file ][ $type ]++;
			}
		}
	}
	return $out;
}

/**
 * Suppression annotations in the scanned files: fp => meta.
 */
function kapp_annotations( $files ) {
	$out = array();
	foreach ( array_keys( $files ) as $file ) {
		$file = kapp_norm_file( $file );
		if ( ! is_file( $file ) ) {
			continue;
		}
		foreach ( file( $file, FILE_IGNORE_NEW_LINES ) as $i => $l ) {
			if ( ! preg_match( '/(phpcs:(?:ignoreFile|ignore|disable)|@codingStandardsIgnore(?:File|Start|Line))\b([^\n]*)/i', $l, $m ) ) {
				continue;
			}
			$codes_txt = preg_replace( '/\s--.*$|\*\/.*$/', '', $m[2] );
			$codes     = array_values( array_filter( array_map( 'trim', preg_split( '/[\s,]+/', trim( $codes_txt ) ) ) ) );
			$kind      = strtolower( $m[1] );
			$reason    = null;
			if ( 'phpcs:ignorefile' === $kind || 0 === strpos( $kind, '@codingstandardsignore' ) ) {
				$reason = 'whole-file or legacy annotation';
			} elseif ( ! $codes ) {
				$reason = 'bare annotation without sniff code';
			} else {
				foreach ( $codes as $c ) {
					foreach ( SECURITY_PREFIXES as $p ) {
						$pp = rtrim( $p, '.' );
						if ( 0 === strpos( $c, $pp ) || 0 === strpos( $pp, rtrim( $c, '.' ) ) ) {
							$reason = "names security sniff/prefix $c";
						}
					}
				}
			}
			$text = preg_replace( '/\s+/', ' ', trim( $m[0] ) );
			$ctx  = kapp_ctx( preg_replace( '/\s+/', ' ', trim( $l ) ) );
			$fp   = implode( "\x1f", array( $file, $text, $ctx ) );
			if ( ! isset( $out[ $fp ] ) ) {
				$out[ $fp ] = array( 'file' => $file, 'annotation' => $text, 'context' => $ctx, 'gating_reason' => $reason, 'lines' => array(), 'count' => 0 );
			}
			$out[ $fp ]['count']++;
			$out[ $fp ]['lines'][] = $i + 1;
		}
	}
	return $out;
}

function kapp_entries( $set, $keys ) {
	$e = array();
	foreach ( $set as $v ) {
		$row = array();
		foreach ( $keys as $k ) {
			$row[ $k ] = $v[ $k ];
		}
		$e[] = $row;
	}
	usort(
		$e,
		function ( $a, $b ) {
			return strcmp( json_encode( $a ), json_encode( $b ) );
		}
	);
	return $e;
}

function kapp_base_map( $entries, $keys ) {
	$m = array();
	foreach ( $entries as $e ) {
		$parts = array();
		foreach ( $keys as $k ) {
			$parts[] = $e[ $k ];
		}
		$m[ implode( "\x1f", $parts ) ] = (int) $e['count'];
	}
	return $m;
}

function kapp_diff( $current, $base ) {
	$new = array();
	$res = array();
	foreach ( $current as $fp => $v ) {
		$b = isset( $base[ $fp ] ) ? $base[ $fp ] : 0;
		if ( $v['count'] > $b ) {
			$new[ $fp ] = $v['count'] - $b;
		}
	}
	foreach ( $base as $fp => $count ) {
		$c = isset( $current[ $fp ] ) ? $current[ $fp ]['count'] : 0;
		if ( $c < $count ) {
			$res[ $fp ] = $count - $c;
		}
	}
	return array( $new, $res );
}

$zero      = array( 'ERROR' => 0, 'WARNING' => 0 );
$totals    = array( 'all' => $zero, 'security' => $zero, 'compat' => $zero, 'wpcs-other' => $zero );
$by_source = array();
$by_file   = array();
$files     = kapp_load_report( $report_path );
$current   = kapp_collect( $files, false, $totals, $by_source, $by_file );
$null      = null;
$dummy1    = array();
$dummy2    = array();
$raw_sec   = kapp_collect( kapp_load_report( $raw_path ), true, $null, $dummy1, $dummy2 );
$annots    = kapp_annotations( $files );
ksort( $by_source, SORT_STRING );
ksort( $by_file, SORT_STRING );

$vkeys = array( 'file', 'source', 'message', 'context' );
$akeys = array( 'file', 'annotation', 'context' );

if ( $write ) {
	$doc = array(
		'_comment'     => 'PHPCS baseline v2. Existing violations are preserved (the plugin is not reformatted for coding style). CI fails on violations, annotation-hidden security violations and gating suppression annotations not listed here. Regenerate only after maintainer review: scripts/ci/phpcs.sh --update-baseline.',
		'format'       => 2,
		'fingerprint'  => 'file + sniff source + message + context (sha1[0:12] of the whitespace-normalised source line); line numbers excluded',
		'totals'       => $totals,
		'entries'      => kapp_entries( $current, array( 'file', 'source', 'message', 'context', 'category', 'count' ) ),
		'security_raw' => kapp_entries( $raw_sec, array( 'file', 'source', 'message', 'context', 'count' ) ),
		'annotations'  => kapp_entries( $annots, array( 'file', 'annotation', 'context', 'gating_reason', 'count' ) ),
	);
	file_put_contents( $baseline_path, json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	echo 'baseline written: ' . count( $doc['entries'] ) . ' violation fingerprints, ' . count( $doc['security_raw'] ) . ' raw security, ' . count( $doc['annotations'] ) . " annotations\n";
}

$bdoc = json_decode( (string) @file_get_contents( $baseline_path ), true );
if ( ! is_array( $bdoc ) || 2 !== ( isset( $bdoc['format'] ) ? $bdoc['format'] : 0 ) ) {
	fwrite( STDERR, "invalid, missing or pre-v2 baseline: $baseline_path\n" );
	exit( 2 );
}
list( $new, $resolved )         = kapp_diff( $current, kapp_base_map( $bdoc['entries'], $vkeys ) );
list( $new_raw, $resolved_raw ) = kapp_diff( $raw_sec, kapp_base_map( $bdoc['security_raw'], $vkeys ) );
list( $new_ann, $resolved_ann ) = kapp_diff( $annots, kapp_base_map( $bdoc['annotations'], $akeys ) );
// ---- fixed-ruleset security run  ----
$new_fixed   = array();
$not_sniffed = array();
$fixed_sec   = array();
if ( null !== $sec_path ) {
	$sec_files = kapp_load_report( $sec_path );
	foreach ( kapp_collect( $sec_files, false, $null, $dummy1, $dummy2 ) as $fp => $v ) {
		foreach ( FIXED_PREFIXES as $p ) {
			if ( 0 === strpos( $v['source'], $p ) ) {
				$fixed_sec[ $fp ] = $v;
				break;
			}
		}
	}
	// Baseline for this run: the larger count of the normal-run entries and the
	// raw security entries (both are already reviewed baseline content).
	$fixed_base = kapp_base_map( $bdoc['entries'], $vkeys );
	foreach ( kapp_base_map( $bdoc['security_raw'], $vkeys ) as $fp => $c ) {
		$fixed_base[ $fp ] = max( $c, isset( $fixed_base[ $fp ] ) ? $fixed_base[ $fp ] : 0 );
	}
	list( $new_fixed, ) = kapp_diff( $fixed_sec, $fixed_base );
	$normal_files = array();
	foreach ( array_keys( $files ) as $f ) {
		$normal_files[ kapp_norm_file( $f ) ] = true;
	}
	foreach ( array_keys( $sec_files ) as $f ) {
		if ( ! isset( $normal_files[ kapp_norm_file( $f ) ] ) ) {
			$not_sniffed[] = kapp_norm_file( $f );
		}
	}
	sort( $not_sniffed, SORT_STRING );
}
$new_ann_gating = array();
$new_ann_review = array();
foreach ( $new_ann as $fp => $n ) {
	if ( null !== $annots[ $fp ]['gating_reason'] ) {
		$new_ann_gating[ $fp ] = $n;
	} else {
		$new_ann_review[ $fp ] = $n;
	}
}

$new_by_cat = array( 'security' => 0, 'compat' => 0, 'wpcs-other' => 0 );
foreach ( $new as $fp => $n ) {
	$new_by_cat[ $current[ $fp ]['category'] ] += $n;
}

// ---- human-readable report ----
$L   = array();
$L[] = 'PHPCS totals (WordPress + PHPCompatibilityWP, testVersion 8.2-, minimum_wp_version 7.1)';
$L[] = sprintf( '  ALL         errors=%d warnings=%d total=%d', $totals['all']['ERROR'], $totals['all']['WARNING'], $totals['all']['ERROR'] + $totals['all']['WARNING'] );
foreach ( array( 'security', 'compat', 'wpcs-other' ) as $c ) {
	$L[] = sprintf( '  %-11s errors=%d warnings=%d total=%d', $c, $totals[ $c ]['ERROR'], $totals[ $c ]['WARNING'], $totals[ $c ]['ERROR'] + $totals[ $c ]['WARNING'] );
}
$raw_total = 0;
foreach ( $raw_sec as $v ) {
	$raw_total += $v['count'];
}
$L[] = sprintf( '  security with annotations ignored (--ignore-annotations): %d', $raw_total );
$L[] = '';
$L[] = 'Security subset by sniff (escaping / nonce / sanitization / prepared SQL):';
foreach ( array( 'escaping' => 'WordPress.Security.EscapeOutput', 'nonce' => 'WordPress.Security.NonceVerification', 'sanitization' => 'WordPress.Security.ValidatedSanitizedInput', 'prepared-sql' => 'WordPress.DB.PreparedSQL' ) as $label => $prefix ) {
	$n = 0;
	foreach ( $by_source as $s => $c ) {
		if ( 0 === strpos( $s, $prefix ) ) {
			$n += $c;
		}
	}
	$L[] = sprintf( '  %-13s %d  (%s*)', $label, $n, $prefix );
}
$L[] = '';
$L[] = 'PHPCompatibility (PHP 8.2+) by sniff:';
$any = false;
foreach ( $by_source as $s => $c ) {
	if ( 'compat' === kapp_category( $s ) ) {
		$L[] = sprintf( '    %4d  %s', $c, $s );
		$any = true;
	}
}
if ( ! $any ) {
	$L[] = '    0';
}
$L[] = '';
$L[] = 'Suppression annotations in scanned files: ' . count( $annots );
foreach ( $annots as $a ) {
	$L[] = sprintf( '  %s:%s %s%s', $a['file'], implode( ',', $a['lines'] ), $a['annotation'], $a['gating_reason'] ? ' [' . $a['gating_reason'] . ']' : '' );
}
$L[] = '';
$L[] = 'By file:';
foreach ( $by_file as $f => $t ) {
	$L[] = sprintf( '  %-48s errors=%d warnings=%d', $f, $t['ERROR'], $t['WARNING'] );
}
$L[] = '';
$L[] = 'By sniff (all):';
foreach ( $by_source as $s => $c ) {
	$L[] = sprintf( '  %4d  %s', $c, $s );
}
$L[] = '';
$L[] = sprintf(
	'Baseline comparison (%s): new=%d (security=%d compat=%d other=%d) resolved=%d; hidden-security new=%d; gating annotations new=%d; review-only annotations new=%d',
	basename( $baseline_path ),
	array_sum( $new ),
	$new_by_cat['security'],
	$new_by_cat['compat'],
	$new_by_cat['wpcs-other'],
	array_sum( $resolved ),
	array_sum( $new_raw ),
	array_sum( $new_ann_gating ),
	array_sum( $new_ann_review )
);
foreach ( $new as $fp => $n ) {
	$m   = $current[ $fp ];
	$L[] = sprintf( '  NEW +%d [%s] %s %s lines=%s :: %s', $n, $m['category'], $m['file'], $m['source'], implode( ',', $m['lines'] ), $m['message'] );
}
foreach ( $new_raw as $fp => $n ) {
	$m   = $raw_sec[ $fp ];
	$L[] = sprintf( '  NEW-HIDDEN-SECURITY +%d %s %s lines=%s :: %s', $n, $m['file'], $m['source'], implode( ',', $m['lines'] ), $m['message'] );
}
if ( null !== $sec_path ) {
	$L[] = sprintf( '  fixed-ruleset security run (WordPress.Security.* + WordPress.DB.*, repo ruleset not used): %d violation(s), new=%d; files sniffed=%d, not sniffed by repo ruleset=%d', array_sum( array_column( $fixed_sec, 'count' ) ), array_sum( $new_fixed ), count( $sec_files ), count( $not_sniffed ) );
} else {
	$L[] = '  fixed-ruleset security run: NOT RUN (no --security-report)';
}
foreach ( $new_fixed as $fp => $n ) {
	$m   = $fixed_sec[ $fp ];
	$L[] = sprintf( '  NEW-FIXED-SECURITY +%d %s %s lines=%s :: %s', $n, $m['file'], $m['source'], implode( ',', $m['lines'] ), $m['message'] );
}
foreach ( $not_sniffed as $f ) {
	$L[] = sprintf( '  NOT-SNIFFED %s (sniffed by the fixed ruleset, skipped by the repo ruleset: ignore/file narrowing)', $f );
}
foreach ( $new_ann_gating as $fp => $n ) {
	$a   = $annots[ $fp ];
	$L[] = sprintf( '  NEW-ANNOTATION +%d %s:%s %s [%s]', $n, $a['file'], implode( ',', $a['lines'] ), $a['annotation'], $a['gating_reason'] );
}
foreach ( $new_ann_review as $fp => $n ) {
	$a   = $annots[ $fp ];
	$L[] = sprintf( '  REVIEW-ANNOTATION +%d %s:%s %s (explicit non-security code; not gating)', $n, $a['file'], implode( ',', $a['lines'] ), $a['annotation'] );
}
foreach ( array( $resolved, $resolved_raw, $resolved_ann ) as $set ) {
	foreach ( $set as $fp => $n ) {
		$p   = explode( "\x1f", $fp );
		$L[] = sprintf( '  RESOLVED -%d %s', $n, implode( ' ', array_slice( $p, 0, 3 ) ) );
	}
}
if ( $resolved || $resolved_raw || $resolved_ann ) {
	$L[] = '  (resolved entries do not fail CI; shrink the baseline after maintainer review)';
}

$text = implode( "\n", $L ) . "\n";
file_put_contents( $out_dir . '/phpcs-summary.txt', $text );
file_put_contents(
	$out_dir . '/phpcs-summary.json',
	json_encode(
		array(
			'totals'                => $totals,
			'security_raw_total'    => $raw_total,
			'annotations_total'     => count( $annots ),
			'by_source'             => $by_source,
			'by_file'               => $by_file,
			'new_total'             => array_sum( $new ),
			'new_by_category'       => $new_by_cat,
			'new_hidden_security'   => array_sum( $new_raw ),
			'new_gating_annotations' => array_sum( $new_ann_gating ),
			'new_review_annotations' => array_sum( $new_ann_review ),
			'resolved_total'        => array_sum( $resolved ),
			'fixed_security_run'    => null !== $sec_path,
			'new_fixed_security'    => array_sum( $new_fixed ),
			'not_sniffed'           => $not_sniffed,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . "\n"
);
echo $text;
exit( ( $new || $new_raw || $new_ann_gating || $new_fixed || $not_sniffed ) ? 1 : 0 );
