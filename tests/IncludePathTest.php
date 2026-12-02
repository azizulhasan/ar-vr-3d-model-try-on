<?php
/**
 * AR-193: every include in the plugin is anchored to the plugin's own folder.
 *
 * A bare relative include ( require_once 'vendor/autoload.php' ) is resolved through PHP's
 * include_path first, which on the command line starts with "." (the folder the command was
 * started in). WP-CLI run from a project root with its own vendor/autoload.php then loaded
 * that file instead of ours: the wrong classes, or a fatal "Cannot declare class
 * ComposerAutoloaderInit…". This test fails on any such include.
 *
 * @package AR_TRY_ON
 */

use PHPUnit\Framework\TestCase;

final class IncludePathTest extends TestCase {

	/** Folders that are not our code (third-party libraries, build output, tests). */
	const SKIP = array( 'vendor', 'node_modules', 'production', 'tests', '.git', '.claude' );

	public function test_no_include_starts_with_a_bare_relative_path(): void {
		$root       = dirname( __DIR__ );
		$violations = array();
		foreach ( $this->php_files( $root ) as $file ) {
			foreach ( $this->bare_includes( (string) file_get_contents( $file ) ) as $line ) {
				$violations[] = str_replace( $root . DIRECTORY_SEPARATOR, '', $file ) . ':' . $line;
			}
		}
		$this->assertSame( array(), $violations, 'Use __DIR__ or plugin_dir_path( __FILE__ ) for these includes.' );
	}

	public function test_the_check_catches_a_bare_relative_include(): void {
		$this->assertSame( array( 2 ), $this->bare_includes( "<?php\nrequire_once 'vendor/autoload.php';\n" ) );
		$this->assertSame( array( 2 ), $this->bare_includes( "<?php\ninclude( \"lib/a.php\" );\n" ) );
		$this->assertSame( array(), $this->bare_includes( "<?php\nrequire_once __DIR__ . '/vendor/autoload.php';\n" ) );
		$this->assertSame( array(), $this->bare_includes( "<?php\nrequire plugin_dir_path( __FILE__ ) . 'includes/a.php';\n" ) );
	}

	/**
	 * Lines of includes whose path begins with a plain string (resolved through include_path).
	 *
	 * @param string $code PHP source.
	 * @return int[]
	 */
	private function bare_includes( $code ) {
		$tokens = token_get_all( $code );
		$lines  = array();
		$kinds  = array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE );
		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], $kinds, true ) ) {
				continue;
			}
			// The first meaningful token of the path expression, skipping spaces and "(".
			for ( $j = $i + 1; isset( $tokens[ $j ] ); $j++ ) {
				$next = $tokens[ $j ];
				if ( '(' === $next || ( is_array( $next ) && T_WHITESPACE === $next[0] ) ) {
					continue;
				}
				if ( is_array( $next ) && T_CONSTANT_ENCAPSED_STRING === $next[0] ) {
					$lines[] = $token[2];
				}
				break;
			}
		}
		return $lines;
	}

	/**
	 * Our own PHP files.
	 *
	 * @param string $root Plugin folder.
	 * @return string[]
	 */
	private function php_files( $root ) {
		$files = array();
		$it    = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
				function ( $item ) {
					return ! ( $item->isDir() && in_array( $item->getFilename(), self::SKIP, true ) );
				}
			)
		);
		foreach ( $it as $item ) {
			if ( 'php' === $item->getExtension() ) {
				$files[] = $item->getPathname();
			}
		}
		return $files;
	}
}
