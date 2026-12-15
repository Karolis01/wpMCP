<?php
/**
 * PHPCS ruleset guard. Parses the repo ruleset as XML
 * and fails on anything that could narrow which plugin files or which security
 * sniffs PHPCS runs. It is an allowlist: unknown elements, args and configs fail.
 *
 *   php scripts/ci/phpcs-ruleset-guard.php <ruleset.xml>
 *
 * FAIL (exit 1):
 *   - <exclude-pattern>, <include-pattern>, <ini>, <autoload> anywhere
 *   - <file> other than "kapp-mcp"
 *   - <arg> other than extensions=php, basepath=., parallel=<n>, or a value of
 *     only the report flags s/p (this bans name="ignore", value="-ignore=...",
 *     severity args, sniffs/exclude args, standard, ...)
 *   - <config> other than installed_paths (exact expected value), testVersion,
 *     minimum_wp_version
 *   - <rule ref> that is a path to another ruleset (.xml or contains "/")
 *   - <exclude name> naming WordPress, WordPress.Security*, WordPress.DB* (any
 *     sniff or message code in those families, or a prefix of one)
 *   - any child (<severity>, <type>, <properties>, <exclude>, ...) of a <rule>
 *     whose ref is in, or is a parent of, WordPress.Security / WordPress.DB
 *   - no top-level <rule ref="WordPress"/>
 * Exit 2: unreadable or malformed XML (fails closed).
 */

$path = isset( $argv[1] ) ? $argv[1] : '';
$xml  = is_file( $path ) ? file_get_contents( $path ) : false;
if ( false === $xml ) {
	fwrite( STDERR, "ruleset guard: cannot read $path\n" );
	exit( 2 );
}
$prev = libxml_use_internal_errors( true );
$dom  = new DOMDocument();
// No network, no entity expansion.
if ( ! $dom->loadXML( $xml, LIBXML_NONET ) || ! $dom->documentElement || 'ruleset' !== $dom->documentElement->nodeName ) {
	fwrite( STDERR, "ruleset guard: malformed ruleset XML: $path\n" );
	exit( 2 );
}
libxml_use_internal_errors( $prev );

const KAPP_INSTALLED_PATHS = '../../wp-coding-standards/wpcs,../../phpcsstandards/phpcsutils,../../phpcsstandards/phpcsextra,../../phpcompatibility/php-compatibility,../../phpcompatibility/phpcompatibility-paragonie,../../phpcompatibility/phpcompatibility-wp';

$fail = array();
$bad  = function ( DOMElement $e, $why ) use ( &$fail ) {
	$fail[] = sprintf( 'line %d <%s>: %s', $e->getLineNo(), $e->nodeName, $why );
};
/** True when $code is in a protected family, or is a prefix (parent) of one. */
function kapp_protected( $code ) {
	$code = trim( $code );
	foreach ( array( 'WordPress.Security', 'WordPress.DB' ) as $fam ) {
		if ( $code === $fam || 0 === strpos( $code, $fam . '.' ) ) {
			return true; // the family itself or a sniff/code inside it
		}
		if ( 0 === strpos( $fam, $code ) && ( '' === $code || '.' === substr( $fam, strlen( $code ), 1 ) ) ) {
			return true; // a parent, e.g. "WordPress"
		}
	}
	return false;
}

$has_wordpress = false;
foreach ( $dom->getElementsByTagName( '*' ) as $e ) {
	$name = $e->nodeName;
	switch ( $name ) {
		case 'ruleset':
		case 'description':
		case 'properties':
		case 'property':
		case 'element':
		case 'severity':
		case 'type':
		case 'message':
			break; // checked through their parent <rule>
		case 'exclude-pattern':
		case 'include-pattern':
			$bad( $e, 'path patterns are banned (they can hide plugin files from the sniffs)' );
			break;
		case 'ini':
		case 'autoload':
			$bad( $e, 'not allowed in the KAPP ruleset' );
			break;
		case 'file':
			if ( 'kapp-mcp' !== trim( $e->textContent ) ) {
				$bad( $e, 'only <file>kapp-mcp</file> is allowed' );
			}
			break;
		case 'arg':
			$an = $e->getAttribute( 'name' );
			$av = $e->getAttribute( 'value' );
			$ok = ( 'extensions' === $an && 'php' === $av )
				|| ( 'basepath' === $an && '.' === $av )
				|| ( 'parallel' === $an && ctype_digit( $av ) )
				|| ( ! $e->hasAttribute( 'name' ) && preg_match( '/^[sp]+$/', $av ) );
			if ( ! $ok ) {
				$bad( $e, sprintf( 'arg name="%s" value="%s" is not allowlisted (ignore/severity/sniff/exclude args can hide violations)', $an, $av ) );
			}
			break;
		case 'config':
			$cn = $e->getAttribute( 'name' );
			$cv = $e->getAttribute( 'value' );
			if ( 'installed_paths' === $cn ) {
				if ( KAPP_INSTALLED_PATHS !== $cv ) {
					$bad( $e, 'installed_paths differs from the reviewed value' );
				}
			} elseif ( ! in_array( $cn, array( 'testVersion', 'minimum_wp_version' ), true ) ) {
				$bad( $e, "config $cn is not allowlisted" );
			}
			break;
		case 'rule':
			$ref = $e->getAttribute( 'ref' );
			if ( preg_match( '#\.xml$|/|\\\\#i', $ref ) ) {
				$bad( $e, "rule ref $ref points at another ruleset file" );
			}
			if ( 'WordPress' === $ref && $e->parentNode === $dom->documentElement ) {
				$has_wordpress = true;
			}
			if ( kapp_protected( $ref ) ) {
				foreach ( $e->childNodes as $c ) {
					if ( $c instanceof DOMElement && 'exclude' !== $c->nodeName ) {
						$bad( $c, "modifies protected rule $ref (security/DB sniffs must run unmodified)" );
					}
				}
			}
			break;
		case 'exclude':
			if ( kapp_protected( $e->getAttribute( 'name' ) ) ) {
				$bad( $e, 'excludes protected security/DB code ' . $e->getAttribute( 'name' ) );
			}
			break;
		default:
			$bad( $e, 'element not allowlisted' );
	}
}
if ( ! $has_wordpress ) {
	$fail[] = 'no top-level <rule ref="WordPress"/>';
}
foreach ( $fail as $f ) {
	echo "  FAIL ruleset: $f\n";
}
echo $fail ? "RULESET XML GUARD: FAIL\n" : "RULESET XML GUARD: PASS\n";
exit( $fail ? 1 : 0 );
