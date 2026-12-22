<?php
namespace JT\Tests\Shell;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs `zshaddhistory` from .zshrc in a clean zsh, without sourcing the rest of it.
 */
class AgentHistoryFilterTest extends TestCase {
	private const UUID = '14e4d8a9-7fb9-42f8-b53a-470fa567ce09';

	private function isSaved( string $line ): bool {
		$zshrc = file_get_contents( dirname( __DIR__, 2 ) . '/.zshrc' );
		$this->assertSame( 1, preg_match( '/^zshaddhistory\(\) \{.*?^\}/ms', $zshrc, $match ) );

		$proc = proc_open( [ 'zsh', '-fc', $match[0] . "\nzshaddhistory \"\$1\"", 'zsh', $line . "\n" ], [ 2 => [ 'pipe', 'w' ] ], $pipes );
		$err  = stream_get_contents( $pipes[2] );
		$code = proc_close( $proc );
		$this->assertSame( '', $err );
		return 0 === $code;
	}

	#[DataProvider( 'agentLines' )]
	public function testAgentTypedLinesStayOutOfHistory( string $line ): void {
		$this->assertFalse( $this->isSaved( $line ) );
	}

	public static function agentLines(): array {
		return [
			'claude, named'       => [ 'claude --session-id ' . self::UUID . " -n 'hotline: x (work)' --model opus" ],
			'claude, unnamed'     => [ 'claude --session-id ' . self::UUID . " --model opus '--allowedTools=Bash Read'" ],
			'codex with env'      => [ "codex -c check_for_update_on_startup=false -c 'shell_environment_policy.set.API_PORT=\"1\"' --dangerously-bypass-approvals-and-sandbox" ],
			'codex with model'    => [ 'codex -c check_for_update_on_startup=false -m gpt-x --disable hooks' ],
			'codex, bare'         => [ 'codex -c check_for_update_on_startup=false' ],
			'cmux launch script'  => [ 'bash /tmp/hotline-launch-SYZyJ' ],
			'cmux ready probe'    => [ 'echo __HOTLINE_PTYREADY_1797967115191825644__' ],
			'cmux-cli ready probe' => [ 'echo __CMUX_PTYREADY_1797963395207801319__' ],
			'probe after stray input' => [ 'the echo __CMUX_PTYREADY_1783622209834543084__' ],
			'claude, id not first' => [ 'claude --dangerously-skip-permissions --model x --session-id ' . self::UUID ],
			'pi worker'           => [ 'pi --model lunaroute/x --session-id ' . self::UUID ],
		];
	}

	#[DataProvider( 'typedLines' )]
	public function testTypedCommandsAreSaved( string $line ): void {
		$this->assertTrue( $this->isSaved( $line ) );
	}

	public static function typedLines(): array {
		return [
			[ 'codex' ],
			[ 'codex resume ' . self::UUID . ' -c check_for_update_on_startup=false --yolo' ],
			[ 'codex -m gpt-x' ],
			[ 'claude --resume ' . self::UUID ],
			[ 'claude --dangerously-skip-permissions' ],
			[ 'ls /tmp/hotline-launch-SYZyJ' ],
			[ "grep -r 'hotline:' ." ],
			[ 'grep -r __CMUX_PTYREADY_ plugins' ],
			[ 'pi --session ' . self::UUID ],
			[ 'claude --help | grep -- --session-id' ],
		];
	}
}
