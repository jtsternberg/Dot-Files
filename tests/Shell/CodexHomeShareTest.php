<?php
namespace JT\Tests\Shell;

use PHPUnit\Framework\TestCase;

/**
 * Drives `_codex_home_share` from .misc-functions in a clean zsh against temp
 * dirs, so the real ~/.codex and ~/.codex-work are never touched.
 */
class CodexHomeShareTest extends TestCase {
	private string $root;
	private string $src;
	private string $dst;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/codex-home-share-' . uniqid();
		$this->src  = $this->root . '/src';
		$this->dst  = $this->root . '/dst';
		mkdir( $this->src . '/plugins', 0777, true );
		file_put_contents( $this->src . '/config.toml', "model = 'x'\n" );
		file_put_contents( $this->src . '/AGENTS.md', "agents\n" );
		file_put_contents( $this->src . '/auth.json', "{}\n" );
	}

	protected function tearDown(): void {
		exec( 'rm -rf ' . escapeshellarg( $this->root ) );
	}

	/** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
	private function share(): array {
		return $this->shell( '_codex_home_share', $this->src, $this->dst );
	}

	/** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
	private function shell( string ...$args ): array {
		$file = dirname( __DIR__, 2 ) . '/.misc-functions';
		$cmd  = [ 'zsh', '-fc', 'export HOME="$1" PATH="$1:$PATH"; source "$2"; shift 2; "$@"', 'zsh', $this->root, $file, ...$args ];
		$proc = proc_open( $cmd, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out  = stream_get_contents( $pipes[1] );
		$err  = stream_get_contents( $pipes[2] );
		return [ proc_close( $proc ), $out, $err ];
	}

	public function testAlternateAccountsShareConfigAndForwardCodexArguments(): void {
		symlink( $this->src, $this->root . '/.codex' );
		file_put_contents( $this->root . '/codex', "#!/bin/sh\nprintf '%s\\n' \"\$CODEX_HOME\" \"\$@\"\nexit 7\n" );
		chmod( $this->root . '/codex', 0700 );

		foreach ( [ '1', '2', '3', '4', '5' ] as $account ) {
			$home = $this->root . '/.codex-alt-' . $account;
			[ $code, $out, $err ] = $this->shell( 'codex-alt', $account, 'login', '--device-auth' );

			$this->assertSame( 7, $code, $err );
			$this->assertSame( '', $err );
			$this->assertSame( [ $home, '-c', 'cli_auth_credentials_store="file"', 'login', '--device-auth' ], explode( "\n", rtrim( $out ) ) );
			$this->assertSame( $this->root . '/.codex/config.toml', readlink( $home . '/config.toml' ) );
			$this->assertFileDoesNotExist( $home . '/auth.json' );
		}
	}

	public function testAlternateAccountRequiresOneValidSelector(): void {
		foreach ( [ [], [ '0' ], [ '6' ], [ '01' ], [ 'work' ] ] as $args ) {
			[ $code, $out, $err ] = $this->shell( 'codex-alt', ...$args );

			$this->assertSame( 2, $code, $err );
			$this->assertSame( '', $out );
			$this->assertStringContainsString( 'Usage: codex-alt <1|2|3|4|5>', $err );
		}
		$this->assertSame( [], glob( $this->root . '/.codex-alt-*' ) );
	}

	private function listing(): array {
		$names = array_values( array_diff( scandir( $this->dst ), [ '.', '..' ] ) );
		$out   = [];
		foreach ( $names as $n ) {
			$p         = "$this->dst/$n";
			$out[ $n ] = is_link( $p ) ? 'link:' . readlink( $p ) : 'real';
		}
		return $out;
	}

	public function testFreshSetupCreatesPrivateHomeAndLinksOnlyExistingSharedNames(): void {
		[ $code, $out, $err ] = $this->share();

		$this->assertSame( 0, $code );
		$this->assertSame( '', $out . $err );
		$this->assertSame( '0700', substr( sprintf( '%o', fileperms( $this->dst ) ), -4 ) );
		$this->assertSame( [
			'AGENTS.md'   => "link:$this->src/AGENTS.md",
			'config.toml' => "link:$this->src/config.toml",
			'plugins'     => "link:$this->src/plugins",
		], $this->listing() );
	}

	public function testRerunIsSilentAndChangesNothing(): void {
		$this->share();
		$before = $this->listing();

		[ $code, $out, $err ] = $this->share();

		$this->assertSame( 0, $code );
		$this->assertSame( '', $out . $err );
		$this->assertSame( $before, $this->listing() );
	}

	public function testRealConfigWarnsAndIsLeftAlone(): void {
		mkdir( $this->dst, 0700 );
		file_put_contents( $this->dst . '/config.toml', "model = 'work'\n" );

		[ $code, , $err ] = $this->share();

		$this->assertSame( 0, $code );
		$this->assertStringContainsString( 'config.toml is a real file', $err );
		$this->assertSame( 1, substr_count( trim( $err ), "\n" ) + 1 );
		$this->assertSame( "model = 'work'\n", file_get_contents( $this->dst . '/config.toml' ) );
		$this->assertSame( 'real', $this->listing()['config.toml'] );
		$this->assertSame( "link:$this->src/plugins", $this->listing()['plugins'] );
	}
}
