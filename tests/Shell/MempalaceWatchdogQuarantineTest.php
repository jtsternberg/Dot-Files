<?php
namespace JT\Tests\Shell;

use PHPUnit\Framework\TestCase;

/**
 * mempalace quarantines an HNSW segment under two suffixes and two log wordings:
 * quarantine_stale_hnsw (".drift-", "Quarantined corrupt HNSW segment") and
 * quarantine_invalid_hnsw_metadata (".corrupt-", "Quarantined invalid HNSW
 * metadata"). The 2026-11-23 loss came through the second, which the watchdog
 * did not look for, so 641k vectors went unsearchable for 17 days.
 */
class MempalaceWatchdogQuarantineTest extends TestCase {
	private string $tmp;

	protected function setUp(): void {
		if ( PHP_OS_FAMILY !== 'Darwin' ) {
			$this->markTestSkipped( 'watchdog uses BSD stat; macOS only' );
		}
		$this->tmp = sys_get_temp_dir() . '/mpwd-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp . '/root/palace', 0777, true );
		mkdir( $this->tmp . '/root/hook_state', 0777, true );
		mkdir( $this->tmp . '/state', 0777, true );
	}

	protected function tearDown(): void {
		if ( isset( $this->tmp ) ) {
			exec( 'rm -rf ' . escapeshellarg( $this->tmp ) );
		}
	}

	private function runWatchdog(): string {
		$env = [
			'WATCHDOG_MEMPALACE_ROOT=' . $this->tmp . '/root',
			'WATCHDOG_STATE_DIR=' . $this->tmp . '/state',
			'WATCHDOG_SECONDARY=' . $this->tmp . '/no-such-volume',
			'WATCHDOG_NO_NOTIFY=1',
			'WATCHDOG_NO_RETIRE=1',
			'WATCHDOG_SKIP_DIVERGENCE=1',
			'WATCHDOG_SKIP_PATCH=1',
			'WATCHDOG_SKIP_BACKUP=1',
			'WATCHDOG_SKIP_NETWORK=1',
		];
		$script = dirname( __DIR__, 2 ) . '/bin/mempalace-watchdog.sh';
		exec( 'env ' . implode( ' ', array_map( 'escapeshellarg', $env ) ) . ' /bin/bash ' . escapeshellarg( $script ) . ' run 2>&1', $out, $code );
		$this->assertSame( 0, $code, implode( "\n", $out ) );
		return (string) file_get_contents( $this->tmp . '/state/watchdog.log' );
	}

	public function testCorruptSuffixedSegmentRaisesQuarantineEvent(): void {
		mkdir( $this->tmp . '/root/palace/67e6928e.corrupt-20261123-175355' );

		$log = $this->runWatchdog();

		$this->assertStringContainsString( 'QUARANTINE EVENT', $log );
		$this->assertStringContainsString( '67e6928e.corrupt-20261123-175355', $log );
	}

	public function testSegmentInsideRepairArchiveIsNotReAlerted(): void {
		// `repair --archive-existing` moves the whole palace, quarantined segment
		// included, to palace.pre-rebuild-<ts>; it is preserved by construction.
		mkdir( $this->tmp . '/root/palace.pre-rebuild-20261210-163355/67e6928e.corrupt-20261123-175355', 0777, true );
		mkdir( $this->tmp . '/root/palace.pre-rebuild-20261210-163355/aa.drift-20260708', 0777, true );

		$log = $this->runWatchdog();

		$this->assertStringNotContainsString( 'QUARANTINE EVENT', $log );
	}

	public function testInvalidMetadataLogLineRaisesQuarantineEvent(): void {
		$hookLog = $this->tmp . '/root/hook_state/hook.log';
		file_put_contents( $hookLog, "[09:00:00] baseline\n" );
		file_put_contents( $this->tmp . '/state/hook.offset', filesize( $hookLog ) . "\n" );
		file_put_contents( $hookLog, "[17:53:55] Quarantined invalid HNSW metadata in /x/palace/67e6928e: invalid index_metadata.pickle\n", FILE_APPEND );

		$log = $this->runWatchdog();

		$this->assertMatchesRegularExpression( '/NOTIFY: QUARANTINE EVENT: 1 new/', $log );
	}
}
