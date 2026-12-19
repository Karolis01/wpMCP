<?php
/**
 * Deterministic ZIP writer/reader. Needs only ext-zlib (present in the
 * pinned php:8.2-cli-alpine image); does not use ext-zip, so the byte output
 * depends only on the input files, this script and the pinned zlib.
 *
 *   php zip-tool.php build <staging-dir> <top-dir-name> <out.zip> <unix-epoch>
 *   php zip-tool.php list <zip>
 *   php zip-tool.php compare <candidate.zip> <reference.zip>
 *   php zip-tool.php verify <zip> <staging-dir> <top-dir-name> <version>
 *     (the main plugin file is <top-dir-name>/<top-dir-name>.php)
 *
 * Normalisation in build: entries sorted bytewise (parents before children),
 * every timestamp = the given epoch (UTC, DOS 2-second resolution), files 0644 and
 * directories 0755, "made by" Unix 3.0, deflate level 9, no extra fields, no
 * comments, no data descriptors. Symlinks and special files are refused.
 * Exit codes: 0 ok / equal, 1 different or invalid, 2 usage error.
 *
 * Digest output format: every SHA-256 is printed FIRST, sha256sum
 * style, and the archive or entry name is printed LAST, after two spaces, with no
 * `name=value` label between a name and a digest. A digest therefore never
 * follows a path, so a path that contains a word such as the authentication
 * class name cannot turn a public digest into a scanner "assignment".
 *   list:    <sha256>  bytes=<n> entries=<n>  <zip>
 *            <sha256|- (dir)>  method=.. mode=.. made_by=.. dos=.. extra=.. csize=.. usize=..  <name>[ UNSAFE]
 *   compare: candidate: <sha256>  bytes=<n> entries=<n>  <zip>   (same for reference:)
 *            CONTENT-DIFFERS <candidate-sha256> <reference-sha256>  <name>
 *            same-content <sha256>  <name>        same-content (dir)  <name>
 */

function kapp_fail( $msg, $code = 1 ) {
	fwrite( STDERR, $msg . "\n" );
	exit( $code );
}

function kapp_dos_time( $epoch ) {
	$t = gmdate( 'Y n j G i s', max( (int) $epoch, 315532800 ) ); // >= 1980-01-01.
	list( $y, $mo, $d, $h, $mi, $s ) = array_map( 'intval', explode( ' ', $t ) );
	return array(
		( $h << 11 ) | ( $mi << 5 ) | intdiv( $s, 2 ),
		( ( $y - 1980 ) << 9 ) | ( $mo << 5 ) | $d,
	);
}

function kapp_build( $staging, $top, $out, $epoch ) {
	$staging = rtrim( $staging, '/' );
	if ( ! is_dir( "$staging/$top" ) ) {
		kapp_fail( "missing $staging/$top" );
	}
	$entries = array( $top . '/' => null );
	$it      = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( "$staging/$top", FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ( $it as $path => $info ) {
		$rel = substr( $path, strlen( $staging ) + 1 );
		if ( $info->isLink() ) {
			kapp_fail( "refusing symlink: $rel" );
		}
		if ( $info->isDir() ) {
			$entries[ $rel . '/' ] = null;
		} elseif ( $info->isFile() ) {
			$entries[ $rel ] = $path;
		} else {
			kapp_fail( "refusing special file: $rel" );
		}
	}
	ksort( $entries, SORT_STRING );

	list( $dtime, $ddate ) = kapp_dos_time( $epoch );
	$local  = '';
	$cdir   = '';
	$offset = 0;
	foreach ( $entries as $name => $src ) {
		if ( false !== strpos( $name, '..' ) || '/' === $name[0] || false !== strpos( $name, '\\' ) ) {
			kapp_fail( "unsafe entry name: $name" );
		}
		$is_dir = null === $src;
		$data   = $is_dir ? '' : file_get_contents( $src );
		if ( false === $data ) {
			kapp_fail( "cannot read $src" );
		}
		$crc    = $is_dir ? 0 : crc32( $data );
		$method = $is_dir ? 0 : 8;
		$comp   = $is_dir ? '' : gzdeflate( $data, 9 );
		$need   = $is_dir ? 10 : 20;
		$flags  = preg_match( '/[\x80-\xff]/', $name ) ? 0x0800 : 0;
		$mode   = $is_dir ? ( 040755 << 16 ) | 0x10 : ( 0100644 << 16 );
		$lh     = pack( 'VvvvvvVVVvv', 0x04034b50, $need, $flags, $method, $dtime, $ddate, $crc, strlen( $comp ), strlen( $data ), strlen( $name ), 0 ) . $name;
		$cdir  .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x031E, $need, $flags, $method, $dtime, $ddate, $crc, strlen( $comp ), strlen( $data ), strlen( $name ), 0, 0, 0, 0, $mode, $offset ) . $name;
		$local .= $lh . $comp;
		$offset = strlen( $local );
	}
	$eocd = pack( 'VvvvvVVv', 0x06054b50, 0, 0, count( $entries ), count( $entries ), strlen( $cdir ), strlen( $local ), 0 );
	if ( false === file_put_contents( $out, $local . $cdir . $eocd ) ) {
		kapp_fail( "cannot write $out" );
	}
	echo 'built ' . $out . ' entries=' . count( $entries ) . ' bytes=' . filesize( $out ) . ' epoch=' . $epoch . ' (' . gmdate( 'c', (int) $epoch ) . ")\n";
}

/**
 * Parse a ZIP via its central directory. Returns list of entries in archive order.
 */
function kapp_read( $path ) {
	$bin = @file_get_contents( $path );
	if ( false === $bin ) {
		kapp_fail( "cannot read $path" );
	}
	$pos = strrpos( $bin, pack( 'V', 0x06054b50 ) );
	if ( false === $pos ) {
		kapp_fail( "no end-of-central-directory in $path" );
	}
	$e   = unpack( 'Vsig/vdisk/vcd_disk/vn_disk/vn/Vcd_size/Vcd_off/vclen', substr( $bin, $pos, 22 ) );
	$out = array();
	$p   = $e['cd_off'];
	for ( $i = 0; $i < $e['n']; $i++ ) {
		$c = unpack( 'Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/viattr/Veattr/Voff', substr( $bin, $p, 46 ) );
		if ( 0x02014b50 !== $c['sig'] ) {
			kapp_fail( "bad central directory entry $i in $path" );
		}
		$name = substr( $bin, $p + 46, $c['nlen'] );
		$p   += 46 + $c['nlen'] + $c['elen'] + $c['clen'];
		$l    = unpack( 'Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen', substr( $bin, $c['off'], 30 ) );
		if ( 0x04034b50 !== $l['sig'] ) {
			kapp_fail( "bad local header for $name in $path" );
		}
		$raw = substr( $bin, $c['off'] + 30 + $l['nlen'] + $l['elen'], $c['csize'] );
		if ( 0 === $c['method'] ) {
			$data = $raw;
		} elseif ( 8 === $c['method'] ) {
			$data = @gzinflate( $raw );
		} else {
			$data = false;
		}
		if ( false === $data || strlen( $data ) !== $c['usize'] || crc32( $data ) !== $c['crc'] ) {
			kapp_fail( "payload/CRC mismatch for $name in $path" );
		}
		$mode  = ( $c['eattr'] >> 16 ) & 0xFFFF;
		$out[] = array(
			'name'     => $name,
			'dir'      => '/' === substr( $name, -1 ),
			'method'   => $c['method'],
			'mode'     => sprintf( '%06o', $mode ),
			'made_by'  => sprintf( '0x%04X', $c['made'] ),
			'dos'      => sprintf( '%04d-%02d-%02d %02d:%02d:%02d', ( $c['date'] >> 9 ) + 1980, ( $c['date'] >> 5 ) & 15, $c['date'] & 31, $c['time'] >> 11, ( $c['time'] >> 5 ) & 63, ( $c['time'] & 31 ) * 2 ),
			'extra'    => $c['elen'],
			'csize'    => $c['csize'],
			'usize'    => $c['usize'],
			'crc32'    => sprintf( '%08x', $c['crc'] ),
			'sha256'   => hash( 'sha256', $data ),
			'unsafe'   => ( '/' === $name[0] || false !== strpos( $name, '..' ) || false !== strpos( $name, '\\' ) || 0120000 === ( $mode & 0170000 ) ),
		);
	}
	return array( 'sha256' => hash( 'sha256', $bin ), 'bytes' => strlen( $bin ), 'entries' => $out );
}

/**
 * Contents check of a release ZIP against the staging tree it was built from.
 * Exit 0 when every check passes, 1 otherwise. Prints one PASS/FAIL line per check.
 */
function kapp_verify( $zip, $staging, $top, $version ) {
	$staging = rtrim( $staging, '/' );
	$z       = kapp_read( $zip );
	$fail    = 0;
	$check   = function ( $label, $ok ) use ( &$fail ) {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		if ( ! $ok ) {
			$fail++;
		}
	};
	$files = array();
	$bad   = array();
	foreach ( $z['entries'] as $e ) {
		if ( $e['unsafe'] || 0 !== strpos( $e['name'], $top . '/' ) ) {
			$bad[] = 'layout';
		}
		if ( preg_match( '#(^|/)(\.[^/]|tests/|vendor/|node_modules/|build/|dist/)#', substr( $e['name'], strlen( $top ) + 1 ) ) ) {
			$bad[] = 'forbidden path';
		}
		if ( ! $e['dir'] ) {
			$files[ $e['name'] ] = $e;
		}
	}
	$check( 'every entry is inside ' . $top . '/ and safe, with no hidden, test, vendor or build paths', array() === $bad );
	$expected = array();
	$it       = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$staging/$top", FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $path => $info ) {
		if ( $info->isFile() ) {
			$expected[ substr( $path, strlen( $staging ) + 1 ) ] = $path;
		}
	}
	ksort( $expected, SORT_STRING );
	$names = array_keys( $files );
	sort( $names, SORT_STRING );
	$check( 'ZIP file set equals the source tree (' . count( $expected ) . ' files)', array_keys( $expected ) === $names );
	$same = true;
	foreach ( $expected as $name => $path ) {
		if ( ! isset( $files[ $name ] ) || hash_file( 'sha256', $path ) !== $files[ $name ]['sha256'] ) {
			$same = false;
		}
	}
	$check( 'every file in the ZIP is byte-identical to its source file', $same );
	foreach ( array( "$top.php", 'readme.txt', 'uninstall.php' ) as $req ) {
		$check( "required file $top/$req present", isset( $files[ "$top/$req" ] ) );
	}
	$spdx = true;
	$php  = 0;
	foreach ( $expected as $name => $path ) {
		if ( '.php' === substr( $name, -4 ) ) {
			$php++;
			if ( false === strpos( (string) file_get_contents( $path ), 'SPDX-License-Identifier: GPL-3.0-or-later' ) ) {
				$spdx = false;
			}
		}
	}
	$check( "all $php PHP files carry SPDX-License-Identifier: GPL-3.0-or-later", $spdx && $php > 0 );
	$main   = isset( $expected[ "$top/$top.php" ] ) ? (string) file_get_contents( $expected[ "$top/$top.php" ] ) : ''; // Main file is named after the folder (kapp-mcp/kapp-mcp.php, guarded-mcp/guarded-mcp.php).
	$readme = isset( $expected[ "$top/readme.txt" ] ) ? (string) file_get_contents( $expected[ "$top/readme.txt" ] ) : '';
	$check( 'plugin header Version is ' . $version, 1 === preg_match( '/^ \* Version:\s+' . preg_quote( $version, '/' ) . '$/m', $main ) );
	$check( 'KAPP_MCP_VERSION is ' . $version, false !== strpos( $main, "define( 'KAPP_MCP_VERSION', '$version' );" ) );
	$check( 'readme.txt Stable tag is ' . $version, 1 === preg_match( '/^Stable tag:\s+' . preg_quote( $version, '/' ) . '$/m', $readme ) );
	$check( 'plugin header requires WordPress 7.1 and PHP 8.2', 1 === preg_match( '/^ \* Requires at least:\s+7\.1$/m', $main ) && 1 === preg_match( '/^ \* Requires PHP:\s+8\.2$/m', $main ) );
	$check( 'plugin header licence is GPL-3.0-or-later', 1 === preg_match( '/^ \* License:\s+GPL-3\.0-or-later$/m', $main ) );
	printf( "zip sha256 %s  bytes=%d entries=%d\n", $z['sha256'], $z['bytes'], count( $z['entries'] ) );
	exit( $fail ? 1 : 0 );
}

$cmd = isset( $argv[1] ) ? $argv[1] : '';
if ( 'build' === $cmd && 6 === $argc ) {
	kapp_build( $argv[2], $argv[3], $argv[4], $argv[5] );
	exit( 0 );
}
if ( 'verify' === $cmd && 6 === $argc ) {
	kapp_verify( $argv[2], $argv[3], $argv[4], $argv[5] );
}
if ( 'list' === $cmd && 3 === $argc ) {
	$z = kapp_read( $argv[2] );
	printf( "%s  bytes=%d entries=%d  %s\n", $z['sha256'], $z['bytes'], count( $z['entries'] ), $argv[2] );
	foreach ( $z['entries'] as $e ) {
		printf( "  %-64s  method=%d mode=%s made_by=%s dos=%s extra=%d csize=%d usize=%d  %s%s\n", $e['dir'] ? '- (dir)' : $e['sha256'], $e['method'], $e['mode'], $e['made_by'], $e['dos'], $e['extra'], $e['csize'], $e['usize'], $e['name'], $e['unsafe'] ? ' UNSAFE' : '' );
	}
	exit( 0 );
}
if ( 'compare' === $cmd && 4 === $argc ) {
	$a  = kapp_read( $argv[2] );
	$b  = kapp_read( $argv[3] );
	$ma = array();
	$mb = array();
	foreach ( $a['entries'] as $e ) {
		$ma[ $e['name'] ] = $e;
	}
	foreach ( $b['entries'] as $e ) {
		$mb[ $e['name'] ] = $e;
	}
	$names = array_unique( array_merge( array_keys( $ma ), array_keys( $mb ) ) );
	sort( $names, SORT_STRING );
	$payload_equal = true;
	$meta_diffs    = 0;
	printf( "candidate: %s  bytes=%d entries=%d  %s\n", $a['sha256'], $a['bytes'], count( $a['entries'] ), basename( $argv[2] ) );
	printf( "reference: %s  bytes=%d entries=%d  %s\n", $b['sha256'], $b['bytes'], count( $b['entries'] ), basename( $argv[3] ) );
	printf( "byte-identical: %s\n", $a['sha256'] === $b['sha256'] ? 'yes' : 'no' );
	foreach ( $names as $n ) {
		if ( ! isset( $mb[ $n ] ) ) {
			echo "  ONLY-IN-CANDIDATE $n\n";
			$payload_equal = false;
			continue;
		}
		if ( ! isset( $ma[ $n ] ) ) {
			echo "  ONLY-IN-REFERENCE $n\n";
			$payload_equal = false;
			continue;
		}
		$x = $ma[ $n ];
		$y = $mb[ $n ];
		if ( $x['sha256'] !== $y['sha256'] ) {
			echo "  CONTENT-DIFFERS {$x['sha256']} {$y['sha256']}  $n\n";
			$payload_equal = false;
		} else {
			echo '  same-content ' . ( $x['dir'] ? '(dir)' : $x['sha256'] ) . "  $n\n";
		}
		foreach ( array( 'method', 'mode', 'made_by', 'dos', 'extra', 'csize' ) as $k ) {
			if ( $x[ $k ] !== $y[ $k ] ) {
				echo "      metadata $k: candidate={$x[$k]} reference={$y[$k]}\n";
				$meta_diffs++;
			}
		}
		if ( $x['unsafe'] || $y['unsafe'] ) {
			echo "      UNSAFE entry\n";
			$payload_equal = false;
		}
	}
	$order_a = array_column( $a['entries'], 'name' );
	$order_b = array_column( $b['entries'], 'name' );
	printf( "entry order identical: %s\n", $order_a === $order_b ? 'yes' : 'no' );
	if ( $order_a !== $order_b ) {
		echo '  candidate order: ' . implode( ' ', $order_a ) . "\n";
		echo '  reference order: ' . implode( ' ', $order_b ) . "\n";
	}
	printf( "metadata differences: %d\n", $meta_diffs );
	printf( "payload-equal: %s\n", $payload_equal ? 'yes' : 'no' );
	exit( $payload_equal ? 0 : 1 );
}
kapp_fail( "usage: php zip-tool.php build <staging> <top> <out.zip> <epoch> | list <zip> | compare <a.zip> <b.zip> | verify <zip> <staging> <top> <version>", 2 );
