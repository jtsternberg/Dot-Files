<?php
namespace JT;

use JT\CLI\Attributes\Argument;
use JT\CLI\Attributes\Command;
use JT\CLI\Attributes\Option;
use JT\CLI\Attributes\Program;
use JT\CLI\Helpers;
use RuntimeException;

#[Program(
	name: 'speak',
	description: 'Speak text aloud with the local Ollama Phonon TTS model, like macOS `say`.',
)]
final class SpeakCommand {

	private ?Speak $speak;

	public function __construct(
		private readonly Helpers $cli,
		?Speak $speak = null,
	) {
		$this->speak = $speak;
	}

	#[Command(
		description: 'Speak the words (or piped stdin, or --file). To speak text starting with a subcommand name (voices, doctor), pipe it: echo voices | speak.',
		default: true,
	)]
	public function say(
		#[Option( description: 'Exact Phonon voice name (see `speak voices`); quote names with spaces.', valueName: 'voice' )]
		?string $voice = null,
		#[Option( description: 'Playback rate, e.g. 1.25 (pitch preserved).', valueName: 'rate' )]
		?string $speed = null,
		#[Option( description: 'Ollama tag: phonon, de, es, fr, pt, multilingual, 40m-en.', valueName: 'tag' )]
		?string $tag = null,
		#[Option( description: 'Write audio to a .wav, .mp3 or .m4a file instead of playing.', valueName: 'path' )]
		?string $out = null,
		#[Option( description: 'Also play when --out is given.' )]
		bool $play = false,
		#[Option( description: 'Read the text from a file.', valueName: 'path' )]
		?string $file = null,
		#[Option( description: 'Print phonon\'s JSON receipt (path, voice, duration).' )]
		bool $json = false,
		#[Argument( description: 'Text to speak; words are joined with spaces.' )]
		string ...$words
	): int {
		$args = [ 'say' ];
		foreach ( [ 'voice' => $voice, 'speed' => $speed, 'tag' => $tag, 'out' => $out, 'file' => $file ] as $flag => $value ) {
			if ( null !== $value && '' !== $value ) {
				array_push( $args, '--' . $flag, $value );
			}
		}
		if ( $play ) {
			$args[] = '--play';
		}

		if ( $words ) {
			$args[] = implode( ' ', $words );
		} elseif ( null === $file ) {
			if ( $this->speak()->stdinIsTty() ) {
				$this->cli->err( 'Nothing to say. Usage: speak <text>, echo <text> | speak, or speak --file=<path>' );

				return 1;
			}
			$args[] = '-';
		}

		return $this->phonon( $args, ! $json );
	}

	#[Command( description: 'List the voices the installed Phonon tag has.' )]
	public function voices(
		#[Option( description: 'Ollama tag whose voices to list.', valueName: 'tag' )]
		?string $tag = null,
		#[Option( description: 'female or male.', valueName: 'gender' )]
		?string $gender = null,
		#[Option( description: 'en-gb, en-us, british, american, characters, ...', valueName: 'locale' )]
		?string $locale = null,
		#[Option( description: 'Show every catalog voice, flagging ones this tag lacks.' )]
		bool $all = false,
		#[Option( description: 'Print JSON.' )]
		bool $json = false
	): int {
		$args = [ 'voices' ];
		foreach ( [ 'tag' => $tag, 'gender' => $gender, 'locale' => $locale ] as $flag => $value ) {
			if ( null !== $value && '' !== $value ) {
				array_push( $args, '--' . $flag, $value );
			}
		}
		if ( $all ) {
			$args[] = '--all';
		}
		if ( $json ) {
			$args[] = '--json';
		}

		return $this->phonon( $args, false );
	}

	#[Command( description: 'Check Ollama, the Phonon model, ffmpeg and afplay.' )]
	public function doctor(): int {
		return $this->phonon( [ 'doctor' ], false );
	}

	/** @param string[] $args */
	private function phonon( array $args, bool $quiet ): int {
		try {
			return $this->speak()->run( $args, $quiet );
		} catch ( RuntimeException $e ) {
			$this->cli->err( $e->getMessage() );

			// Matches phonon.py's "Ollama or model unavailable" code.
			return 2;
		}
	}

	private function speak(): Speak {
		return $this->speak ??= new Speak();
	}
}
