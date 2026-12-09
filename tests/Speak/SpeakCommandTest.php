<?php
namespace JT\Tests\Speak;

use JT\CLI\Command\Dispatcher;
use JT\Speak;
use JT\SpeakCommand;
use JT\Tests\TestCase;

final class SpeakCommandTest extends TestCase {

	private string $dir;
	/** @var array<int, array{argv: string[], quiet: bool}> */
	private array $calls = [];
	private int $exit = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/speak-' . getmypid() . '-' . uniqid();
		mkdir( $this->dir );
		putenv( 'SPEAK_PHONON_SCRIPT' );
	}

	protected function tearDown(): void {
		putenv( 'SPEAK_PHONON_SCRIPT' );
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
		parent::tearDown();
	}

	private function speak( bool $stdinIsTty = true ): Speak {
		$runner = function ( array $argv, bool $quiet ): int {
			$this->calls[] = [ 'argv' => $argv, 'quiet' => $quiet ];

			return $this->exit;
		};

		return new Speak( '/p/phonon.py', 'python3', null, $runner, static fn() => $stdinIsTty );
	}

	/** @return array{0:int, 1:string} */
	private function dispatch( array $args, ?Speak $speak = null ): array {
		$this->cli->setArgs( array_merge( [ 'speak' ], $args ) );

		ob_start();
		$code   = ( new Dispatcher( $this->cli, new SpeakCommand( $this->cli, $speak ?? $this->speak() ) ) )->run();
		$output = (string) ob_get_clean();

		return [ $code, $output ];
	}

	public function testBareWordsAreSpokenAsOneSentenceQuietly(): void {
		[ $code, $output ] = $this->dispatch( [ 'hello', 'there', 'world', '--voice=Maeve', '--speed=1.25' ] );

		$this->assertSame( 0, $code );
		$this->assertSame( '', $output );
		$this->assertSame(
			[ 'python3', '/p/phonon.py', 'say', '--voice', 'Maeve', '--speed', '1.25', 'hello there world' ],
			$this->calls[0]['argv']
		);
		$this->assertTrue( $this->calls[0]['quiet'] );
	}

	public function testJsonFlagLetsPhononReportThroughAndOutputFlagsPassOn(): void {
		$this->dispatch( [ 'hi', '--out=/tmp/x.mp3', '--play', '--tag=de', '--json' ] );

		$this->assertSame(
			[ 'python3', '/p/phonon.py', 'say', '--tag', 'de', '--out', '/tmp/x.mp3', '--play', 'hi' ],
			$this->calls[0]['argv']
		);
		$this->assertFalse( $this->calls[0]['quiet'] );
	}

	public function testFileFlagReadsTheFileInsteadOfWords(): void {
		$this->dispatch( [ '--file=notes.md' ] );

		$this->assertSame( [ 'python3', '/p/phonon.py', 'say', '--file', 'notes.md' ], $this->calls[0]['argv'] );
	}

	public function testNoWordsReadsPipedStdin(): void {
		$this->dispatch( [], $this->speak( false ) );

		$this->assertSame( [ 'python3', '/p/phonon.py', 'say', '-' ], $this->calls[0]['argv'] );
	}

	public function testNoWordsAtATerminalIsAUsageError(): void {
		$this->cli->forceSilent = true;
		[ $code ] = $this->dispatch( [] );

		$this->assertSame( 1, $code );
		$this->assertSame( [], $this->calls );
	}

	public function testAFirstWordNamingASubcommandRunsThatSubcommand(): void {
		$this->dispatch( [ 'voices' ] );

		$this->assertSame( [ 'python3', '/p/phonon.py', 'voices' ], $this->calls[0]['argv'] );
	}

	public function testPhononExitCodePropagates(): void {
		$this->exit = 3;
		[ $code ] = $this->dispatch( [ 'hi', '--voice=Nope' ] );

		$this->assertSame( 3, $code );
	}

	public function testVoicesPassesFiltersAndShowsOutput(): void {
		$this->dispatch( [ 'voices', '--gender=female', '--locale=british', '--all', '--json' ] );

		$this->assertSame(
			[ 'python3', '/p/phonon.py', 'voices', '--gender', 'female', '--locale', 'british', '--all', '--json' ],
			$this->calls[0]['argv']
		);
		$this->assertFalse( $this->calls[0]['quiet'] );
	}

	public function testDoctorRunsPhononDoctor(): void {
		$this->dispatch( [ 'doctor' ] );

		$this->assertSame( [ 'python3', '/p/phonon.py', 'doctor' ], $this->calls[0]['argv'] );
	}

	public function testScriptPrefersTheEnvironmentOverride(): void {
		$script = $this->dir . '/phonon.py';
		touch( $script );
		putenv( 'SPEAK_PHONON_SCRIPT=' . $script );

		$this->assertSame( $script, ( new Speak( null, 'python3', $this->dir . '/none.json' ) )->script() );
	}

	public function testScriptFallsBackToTheInstalledTextToSpeechPlugin(): void {
		$install = $this->dir . '/cache/text-to-speech/0.2.0';
		mkdir( $install . '/skills/ollama-talk/scripts', 0777, true );
		touch( $install . '/skills/ollama-talk/scripts/phonon.py' );
		file_put_contents( $this->dir . '/installed.json', json_encode( [ 'plugins' => [
			'other@x'                => [ [ 'installPath' => $this->dir . '/elsewhere' ] ],
			'text-to-speech@someone' => [ [ 'installPath' => $install ] ],
		] ] ) );

		$this->assertSame(
			$install . '/skills/ollama-talk/scripts/phonon.py',
			( new Speak( null, 'python3', $this->dir . '/installed.json' ) )->script()
		);
	}

	public function testMissingScriptExitsWithAHintAndRunsNothing(): void {
		$this->cli->forceSilent = true;
		$speak = new Speak( null, 'python3', $this->dir . '/none.json', function () {
			$this->calls[] = [];

			return 0;
		}, static fn() => true );

		[ $code ] = $this->dispatch( [ 'hi' ], $speak );

		$this->assertSame( 2, $code );
		$this->assertSame( [], $this->calls );
	}

	public function testRealRunnerSwallowsStdoutOnlyWhenQuiet(): void {
		$stub = $this->dir . '/stub.sh';
		file_put_contents( $stub, "echo '{\"path\": \"x\"}'\nexit 4\n" );
		$speak = new Speak( $stub, 'sh' );

		ob_start();
		$quiet       = $speak->run( [ 'say', 'hi' ], true );
		$quietOutput = (string) ob_get_clean();
		ob_start();
		$loud       = $speak->run( [ 'say', 'hi' ], false );
		$loudOutput = (string) ob_get_clean();

		$this->assertSame( [ 4, '' ], [ $quiet, $quietOutput ] );
		$this->assertSame( [ 4, "{\"path\": \"x\"}\n" ], [ $loud, $loudOutput ] );
	}

	public function testCompletionOffersSubcommandsAndFlags(): void {
		[ $code, $output ] = $this->dispatch( [ 'completion', 'zsh' ] );

		$this->assertSame( 0, $code );
		$this->assertStringContainsString( 'compdef _speak speak', $output );
		$this->assertStringContainsString( 'voices', $output );
		$this->assertStringContainsString( '--voice', $output );
	}

	public function testCompletionPluginLazyLoadsGeneratedOutput(): void {
		$plugin   = dirname( __DIR__, 2 )
			. '/zsh-custom/plugins/dotfiles-completions/dotfiles-completions.plugin.zsh';
		$contents = (string) file_get_contents( $plugin );
		$calls    = $this->dir . '/calls';
		$stub     = $this->dir . '/speak';

		$this->assertStringContainsString( 'command speak completion zsh', $contents );
		$this->assertStringNotContainsString( 'Exact Phonon voice name', $contents );

		file_put_contents(
			$stub,
			"#!/bin/sh\n"
			. 'printf "%s\n" "$*" >> ' . escapeshellarg( $calls ) . "\n"
			. "cat <<'ZSH'\n_speak() { return 0; }\ncompdef _speak speak\nZSH\n"
		);
		chmod( $stub, 0755 );

		$script = <<<'ZSH'
autoload -Uz compinit
compinit -C
source "$1"
[[ ${_comps[speak]} == _speak_lazy ]] || exit 10
[[ ! -e "$2" ]] || exit 11
_speak_lazy || exit 12
[[ ${_comps[speak]} == _speak ]] || exit 13
ZSH;
		exec(
			'PATH=' . escapeshellarg( $this->dir . ':' . getenv( 'PATH' ) )
			. ' zsh -fc ' . escapeshellarg( $script )
			. ' -- ' . escapeshellarg( $plugin ) . ' ' . escapeshellarg( $calls ),
			$out,
			$code
		);

		$this->assertSame( 0, $code );
		$this->assertSame( "completion zsh\n", (string) @file_get_contents( $calls ) );
	}
}
