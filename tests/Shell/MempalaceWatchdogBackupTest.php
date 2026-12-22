<?php
namespace JT\Tests\Shell;

use PHPUnit\Framework\TestCase;

/**
 * quick_check does random reads over the whole database. Against the copy on
 * the spinning USB volume that took 2-15 hours, and 26 on 2026-12-21, with no
 * alert. The database is checked on the internal disk and only then copied out.
 */
class MempalaceWatchdogBackupTest extends TestCase {
	private string $tmp;
	private string $today;

	protected function setUp(): void {
		if ( PHP_OS_FAMILY !== 'Darwin' ) {
			$this->markTestSkipped( 'watchdog uses BSD stat; macOS only' );
		}
		$this->tmp   = sys_get_temp_dir() . '/mpwd-' . bin2hex( random_bytes( 4 ) );
		$this->today = date( 'Ymd' );
		foreach ( [ 'root/palace/segment', 'root/hook_state', 'state', 'secondary', 'bin' ] as $dir ) {
			mkdir( "$this->tmp/$dir", 0777, true );
		}
		file_put_contents( "$this->tmp/root/config.json", '{}' );
		file_put_contents( "$this->tmp/root/palace/segment/data.bin", 'vectors' );
		exec( '/usr/bin/sqlite3 ' . escapeshellarg( "$this->tmp/root/palace/chroma.sqlite3" ) . ' "CREATE TABLE t(v); INSERT INTO t VALUES(42);"' );

		$this->stub( 'pgrep', 'exit 1' );
		$this->stub( 'mempalace', 'echo "mempalace 0.0.0"' );
		$this->stub( 'sqlite3', $this->sqliteStub( 'exec /usr/bin/sqlite3 "$@"' ) );
	}

	protected function tearDown(): void {
		if ( isset( $this->tmp ) ) {
			exec( 'rm -rf ' . escapeshellarg( $this->tmp ) );
		}
	}

	private function stub( string $name, string $body ): void {
		file_put_contents( "$this->tmp/bin/$name", "#!/bin/bash\n$body\n" );
		chmod( "$this->tmp/bin/$name", 0755 );
	}

	/** Records each call, and runs $onCheck in place of a quick_check. */
	private function sqliteStub( string $onCheck ): string {
		return 'echo "$*" >>' . escapeshellarg( "$this->tmp/sqlite.calls" ) . "\n"
			. "case \"\$*\" in *quick_check*) $onCheck ;; *) exec /usr/bin/sqlite3 \"\$@\" ;; esac";
	}

	private function runWatchdog( array $extra = [] ): string {
		$env = array_merge( [
			'WATCHDOG_MEMPALACE_ROOT=' . $this->tmp . '/root',
			'WATCHDOG_STATE_DIR=' . $this->tmp . '/state',
			'WATCHDOG_SECONDARY=' . $this->tmp . '/secondary',
			'WATCHDOG_BIN_PREFIX=' . $this->tmp . '/bin',
			'WATCHDOG_ASSUME_MOUNTED=1',
			'WATCHDOG_NO_NOTIFY=1',
			'WATCHDOG_NO_RETIRE=1',
			'WATCHDOG_SKIP_DIVERGENCE=1',
			'WATCHDOG_SKIP_PATCH=1',
			'WATCHDOG_SKIP_NETWORK=1',
		], $extra );
		$script = dirname( __DIR__, 2 ) . '/bin/mempalace-watchdog.sh';
		exec( 'env ' . implode( ' ', array_map( 'escapeshellarg', $env ) ) . ' /bin/bash ' . escapeshellarg( $script ) . ' run 2>&1', $out, $code );
		$this->assertSame( 0, $code, implode( "\n", $out ) );
		$log = (string) file_get_contents( $this->tmp . '/state/watchdog.log' );
		$this->assertStringContainsString( '=== run end ===', $log );
		$this->assertDirectoryDoesNotExist( $this->tmp . '/state/staging', 'staging must never outlive a run' );
		$this->assertSame( [], json_decode( file_get_contents( "$this->tmp/root/config.json" ), true ), 'hook auto-save must be resumed' );
		return $log;
	}

	private function dated(): string {
		return "$this->tmp/secondary/mempalace-palace-backup/$this->today";
	}

	public function testChecksTheDatabaseLocallyThenPublishesTheBackup(): void {
		$log = $this->runWatchdog();

		$this->assertStringNotContainsString( 'NOTIFY', $log );
		$this->assertSame( 'vectors', file_get_contents( $this->dated() . '/segment/data.bin' ) );
		$this->assertSame( '42', exec( '/usr/bin/sqlite3 ' . escapeshellarg( $this->dated() . '/chroma.sqlite3' ) . ' "SELECT v FROM t"' ) );

		$calls = (string) file_get_contents( "$this->tmp/sqlite.calls" );
		$this->assertStringContainsString( 'quick_check', $calls );
		$this->assertStringNotContainsString( "$this->tmp/secondary", $calls, 'SQLite must not touch the external volume' );
	}

	public function testStalledCheckHitsTheTimeLimitAndAlerts(): void {
		// The limit is whole seconds, so this test costs one real second.
		$this->stub( 'sqlite3', $this->sqliteStub( 'exec sleep 30' ) );

		$start = microtime( true );
		$log   = $this->runWatchdog( [ 'WATCHDOG_STEP_LIMIT=1' ] );

		$this->assertLessThan( 15, microtime( true ) - $start );
		$this->assertMatchesRegularExpression( '/NOTIFY: BACKUP FAILED: quick_check .*time limit/', $log );
		$this->assertDirectoryDoesNotExist( $this->dated() );
	}

	public function testFailedCheckNeverReachesTheExternalVolume(): void {
		$this->stub( 'sqlite3', $this->sqliteStub( 'echo "database disk image is malformed"' ) );

		$log = $this->runWatchdog();

		$this->assertMatchesRegularExpression( '/NOTIFY: BACKUP FAILED: .*quick_check .*malformed/', $log );
		$this->assertDirectoryDoesNotExist( $this->dated() );
		$this->assertFileDoesNotExist( $this->dated() . '.partial/chroma.sqlite3' );
	}

	public function testChecksumMismatchIsNotPublished(): void {
		$copy = $this->dated() . '.partial/chroma.sqlite3';
		$this->stub( 'python3', "/usr/bin/python3 \"\$@\"; code=\$?\n"
			. '[[ "${3:-}" == copy ]] && printf X | dd of=' . escapeshellarg( $copy ) . " bs=1 seek=100 conv=notrunc 2>/dev/null\nexit \$code" );

		$log = $this->runWatchdog( [ "WATCHDOG_PY=$this->tmp/bin/python3" ] );

		$this->assertMatchesRegularExpression( '/NOTIFY: BACKUP FAILED: .*checksum/', $log );
		$this->assertDirectoryDoesNotExist( $this->dated() );
	}

	public function testLowInternalSpaceSkipsAndAlerts(): void {
		$this->stub( 'df', 'printf "Filesystem 1024-blocks Used Available Capacity Mounted\n/dev/x 100 99 1 99%% /\n"' );

		$log = $this->runWatchdog();

		$this->assertMatchesRegularExpression( '/NOTIFY: BACKUP FAILED: .*free/', $log );
		$this->assertDirectoryDoesNotExist( $this->dated() );
		$this->assertFileDoesNotExist( "$this->tmp/sqlite.calls" );
	}
}
