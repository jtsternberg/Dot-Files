<?php
namespace JT;

use RuntimeException;

/**
 * Runs the ollama-talk skill's phonon.py, which owns voice lookup, speed and
 * playback. This class only finds that script and hands it an argv, so the
 * TTS behavior stays in one place: the plugin.
 */
final class Speak {

	public const ENV_SCRIPT = 'SPEAK_PHONON_SCRIPT';
	private const PLUGIN    = 'text-to-speech';
	private const SCRIPT    = '/skills/ollama-talk/scripts/phonon.py';

	/** @var callable(string[], bool):int */
	private $runner;
	/** @var callable():bool */
	private $stdinIsTty;

	public function __construct(
		private ?string $script = null,
		private readonly string $python = 'python3',
		private readonly ?string $pluginsFile = null,
		?callable $runner = null,
		?callable $stdinIsTty = null,
	) {
		$this->runner     = $runner ?: [ self::class, 'exec' ];
		$this->stdinIsTty = $stdinIsTty ?: static fn(): bool => stream_isatty( STDIN );
	}

	public function stdinIsTty(): bool {
		return ( $this->stdinIsTty )();
	}

	/**
	 * The plugin's install path carries its version, so it is read from Claude
	 * Code's registry rather than assumed.
	 */
	public function script(): string {
		if ( null !== $this->script ) {
			return $this->script;
		}

		$env = getenv( self::ENV_SCRIPT );
		if ( $env && is_file( $env ) ) {
			return $this->script = $env;
		}

		$file      = $this->pluginsFile ?? ( getenv( 'HOME' ) . '/.claude/plugins/installed_plugins.json' );
		$installed = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		foreach ( (array) ( $installed['plugins'] ?? [] ) as $key => $installs ) {
			if ( ! str_starts_with( (string) $key, self::PLUGIN . '@' ) ) {
				continue;
			}
			foreach ( (array) $installs as $install ) {
				$path = rtrim( (string) ( $install['installPath'] ?? '' ), '/' ) . self::SCRIPT;
				if ( is_file( $path ) ) {
					return $this->script = $path;
				}
			}
		}

		throw new RuntimeException(
			'Cannot find phonon.py. Install the text-to-speech Claude Code plugin, or set '
			. self::ENV_SCRIPT . ' to the script path.'
		);
	}

	/**
	 * @param string[] $args phonon.py arguments.
	 * @param bool     $quiet Drop phonon's stdout (say's JSON receipt).
	 */
	public function run( array $args, bool $quiet ): int {
		return ( $this->runner )( array_merge( [ $this->python, $this->script() ], $args ), $quiet );
	}

	/** @param string[] $argv */
	public static function exec( array $argv, bool $quiet ): int {
		// stdin passes through so `echo hi | speak` reaches phonon's `-`.
		$process = proc_open( $argv, [ 0 => STDIN, 1 => [ 'pipe', 'w' ], 2 => STDERR ], $pipes );
		if ( ! is_resource( $process ) ) {
			return 1;
		}
		$out = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		if ( ! $quiet ) {
			echo $out;
		}

		return proc_close( $process );
	}
}
