<?php
namespace JT\Tests\Graveyard;

use JT\Graveyard;
use JT\Tests\TestCase;
/**
 * GATE 2's needle reader against large JSONLs (dotfiles-q0wt).
 *
 * recentTurnNeedles() used to decode the WHOLE transcript into one array and then
 * normalise it, so a large session needed several times its size in RAM and blew
 * the 128M limit mid-bury — after the export had already run, leaving the bury
 * stuck "validating". It now streams line by line and keeps only the tail it
 * returns. Both facts are pinned here: the filtering and tail selection are the
 * ones GATE 2 relies on, and peak memory tracks the needle tail rather than the
 * file size.
 */
final class GraveyardRecentTurnNeedlesTest extends TestCase
{
	private string|false $oldHome;

	protected function setUp(): void
	{
		parent::setUp();
		$this->oldHome = getenv('HOME');
		putenv('HOME=' . $this->graveyardRoot);
	}

	protected function tearDown(): void
	{
		putenv($this->oldHome === false ? 'HOME' : 'HOME=' . $this->oldHome);
		parent::tearDown();
	}

	/**
	 * A throwaway HOME holding one session JSONL under the project key for $cwd, so
	 * jsonlPathFor() resolves with no scan. Returns [$gy, $sessionId].
	 */
	private function session(array $entries, string $cwd = '/tmp/proj'): array
	{

		$sid = 'needles-' . bin2hex(random_bytes(4));
		$gy  = new Graveyard($this->cli, $this->transport);

		$jsonl = $this->cmux->jsonlPathFor($sid, $cwd);
		mkdir(dirname($jsonl), 0777, true);
		$lines = '';
		foreach ($entries as $e) { $lines .= json_encode($e) . "\n"; }
		file_put_contents($jsonl, $lines);

		return [$gy, $sid, $cwd];
	}

	private static function entry(string $type, $content, array $extra = []): array
	{
		return $extra + [
			'type'    => $type,
			'message' => ['role' => $type, 'content' => is_string($content) ? $content : $content],
		];
	}

	/** The tail is the LAST $count genuine turns, in order — not the first, not reversed. */
	public function testReturnsTheLastGenuineTurnsInOrder(): void
	{
		[$gy, $sid, $cwd] = $this->session([
			self::entry('user', 'one'),
			self::entry('assistant', 'two'),
			self::entry('user', 'three'),
			self::entry('assistant', 'four'),
		]);

		$this->assertSame(['two', 'three', 'four'], $gy->recentTurnNeedles($sid, $cwd, 3));
	}

	/**
	 * Filtering is genuineTurns()'s contract, not a re-implementation: only user and
	 * assistant turns carrying text survive. A synthetic resume turn, a slash-command
	 * turn, and a tool-only turn all must be skipped or the gate would anchor on noise.
	 */
	public function testSkipsSyntheticCommandAndToolOnlyTurns(): void
	{
		[$gy, $sid, $cwd] = $this->session([
			self::entry('user', 'real prompt'),
			self::entry('user', 'Continue from where you left off.', ['isMeta' => true]),
			self::entry('assistant', 'No response requested.', ['message' => ['role' => 'assistant', 'model' => '<synthetic>', 'content' => 'No response requested.']]),
			self::entry('user', '<command-name>/export</command-name>'),
			self::entry('assistant', [['type' => 'tool_use', 'name' => 'Bash']]),
			self::entry('system', 'not a turn'),
			self::entry('assistant', 'real answer'),
		]);

		$this->assertSame(['real prompt', 'real answer'], $gy->recentTurnNeedles($sid, $cwd));
	}

	/** Tags are stripped and whitespace collapsed, the same text genuineTurns yields. */
	public function testNeedlesAreTagStrippedAndWhitespaceCollapsed(): void
	{
		[$gy, $sid, $cwd] = $this->session([
			self::entry('user', "hello\n\n   <b>world</b>"),
		]);

		$this->assertSame(['hello world'], $gy->recentTurnNeedles($sid, $cwd));
	}

	/** A larger count than the file holds returns everything genuine, still in order. */
	public function testCountBeyondAvailableTurnsReturnsAll(): void
	{
		[$gy, $sid, $cwd] = $this->session([
			self::entry('user', 'a'),
			self::entry('assistant', 'b'),
		]);

		$this->assertSame(['a', 'b'], $gy->recentTurnNeedles($sid, $cwd, 50));
	}

	/** A last line with no trailing newline must still be read. */
	public function testReadsAFinalLineWithoutTrailingNewline(): void
	{

		$sid = 'needles-nonl';
		$cwd = '/tmp/proj';
		$gy  = new Graveyard($this->cli, $this->transport);
		$jsonl = $this->cmux->jsonlPathFor($sid, $cwd);
		mkdir(dirname($jsonl), 0777, true);
		file_put_contents($jsonl,
			json_encode(self::entry('user', 'first')) . "\n"
			. json_encode(self::entry('assistant', 'last-no-newline'))
		);

		$this->assertSame(['first', 'last-no-newline'], $gy->recentTurnNeedles($sid, $cwd));
	}

	/** A missing transcript is "no needles", never a read or a throw. */
	public function testMissingTranscriptReturnsEmpty(): void
	{

		$gy = new Graveyard($this->cli, $this->transport);

		$this->assertSame([], $gy->recentTurnNeedles('absent-session', '/tmp/proj'));
	}

	/**
	 * THE REGRESSION: peak memory must track a single LINE, not the whole file.
	 * 44 turns of ~200KiB give an 8.8MiB transcript, read in a subprocess under a
	 * memory_limit of 2.5x the file size. Streaming peaks at ~6MiB there whatever the
	 * file holds; the old whole-file decode (file() into an entries array, then every
	 * normalised turn kept at once) is measured at ~22MiB on this exact fixture and
	 * fatals. The ceiling is the assertion, so it survives allocation differences
	 * between PHP builds; the explicit peak check says WHY it passed.
	 */
	public function testPeakMemoryTracksTheLargestLineNotTheWholeFile(): void
	{
		$entries = [];
		for ($i = 0; $i < 44; $i++) {
			$entries[] = self::entry($i % 2 ? 'assistant' : 'user', "TURN-{$i} " . str_repeat('x', 200 * 1024));
		}
		[, $sid, $cwd] = $this->session($entries);

		$jsonl = $this->cmux->jsonlPathFor($sid, $cwd);
		$size  = (int) filesize($jsonl);
		$this->assertGreaterThan(8 * 1024 * 1024, $size, 'fixture must be big enough to distinguish streaming from buffering');

		$script = <<<'PHP'
require $argv[1];
$cli = JT\CLI\Helpers::getInstance()->setArgs([]);
$gy  = new JT\Graveyard($cli, new JT\Transport\NullTransport($cli));
$n   = $gy->recentTurnNeedles($argv[2], $argv[3]);
fwrite(STDERR, count($n) . '|' . memory_get_peak_usage(true));
PHP;
		$tmp = $this->graveyardRoot . '/probe.php';
		file_put_contents($tmp, '<?php ' . $script);

		$limit = (int) ceil($size * 2.5 / 1048576) . 'M';
		$cmd = 'HOME=' . escapeshellarg(getenv('HOME'))
			. ' ' . escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . $limit
			. ' -d error_reporting=0 ' . escapeshellarg($tmp)
			. ' ' . escapeshellarg(dirname(__DIR__, 2) . '/vendor/autoload.php')
			. ' ' . escapeshellarg($sid) . ' ' . escapeshellarg($cwd) . ' 2>&1';
		$out  = [];
		$code = 0;
		exec($cmd, $out, $code);
		$raw = implode("\n", $out);

		$this->assertSame(0, $code, "subprocess must finish under a ceiling 2.5x the file size (limit {$limit}). Output:\n{$raw}");
		$this->assertStringNotContainsString('Allowed memory size', $raw);
		[$count, $peak] = explode('|', trim($raw)) + [1 => '0'];
		$this->assertSame('6', $count);
		$this->assertLessThan($size, (int) $peak, 'peak must stay under the file size: a file-sized peak means the whole transcript was buffered');
	}
}
