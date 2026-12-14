<?php
namespace JT;

use JT\Helpers\Cmux;
use JT\LocalModels\Sleeper;

class CmuxBak {

	const BAK_DEFAULT = '~/.config/cmux/bak.json';

	protected $cli;
	protected $cmux;
	protected $bakFile;
	protected $dryRun;
	protected $verbose;

	/**
	 * Memoized live agent rows — the ONE source every liveness view reads.
	 *
	 * Building them shells out to `ps` and cmux several times, and one restore asks
	 * about liveness per surface, so the rows are built once per run.
	 *
	 * @var array|null
	 */
	protected $liveRows = null;

	/** Backed-up sessions this run did not resume, for the end-of-run summary. */
	protected $skipped = [];

	public function __construct(
		$cli,
		string $bakFile = self::BAK_DEFAULT,
		bool $dryRun = false,
		bool $verbose = false,
		?Cmux $cmux = null
	) {
		$this->cli     = $cli;
		$this->dryRun  = $dryRun;
		$this->verbose = $verbose;
		$this->cmux    = $cmux;
		$this->bakFile = $this->cli->convertPathToAbsolute($bakFile);
	}

	protected function prepare(): bool {
		if (!$this->cmux()->ping()) {
			$this->cli->err('cmux is not reachable. Is cmux running?');

			return false;
		}

		return true;
	}

	protected function cmux(): Cmux {
		if (!$this->cmux instanceof Cmux) {
			$this->cmux = new Cmux($this->cli, $this->dryRun);
		}

		return $this->cmux;
	}

	// ── Backup ────────────────────────────────────────────────────────────────

	public function backup(): int {
		if (!$this->prepare()) {
			return 1;
		}

		$this->cli->msg('Scanning cmux state...', 'yellow');

		$tree  = $this->cmux->tree();
		$debug = $this->cmux->parseDebugTerminals($this->cmux->debugTerminals());
		$rows  = $this->agentRows($tree, $debug);

		// cwd for plain terminals (no live agent), keyed by surface_ref.
		$cwdBySurf = [];
		foreach ($debug as $ref => $d) {
			if (!empty($d['cwd'])) {
				$cwdBySurf[$ref] = $d['cwd'];
			}
		}

		if ($this->verbose) {
			$this->reportBoundRows($rows);
		}

		$layoutByWsRef  = $this->captureLayoutTrees($tree['windows'] ?? []);
		$workspacesData = $this->buildWorkspacesData($tree['windows'] ?? [], $rows, $cwdBySurf, $layoutByWsRef);

		$backup = [
			'version'    => 3,
			'timestamp'  => gmdate('Y-m-d\TH:i:s\Z'),
			'workspaces' => $workspacesData,
		];

		if (!$this->dryRun) {
			$dir = dirname($this->bakFile);
			if (!is_dir($dir)) {
				mkdir($dir, 0755, true);
			}
			file_put_contents($this->bakFile, json_encode($backup, JSON_PRETTY_PRINT));
		}

		$wsCount   = count($workspacesData);
		$surfCount = array_sum(array_map(function($ws) {
			return array_sum(array_map(fn($p) => count($p['surfaces']), $ws['panes']));
		}, $workspacesData));

		$byAgent = $this->countSessionsByAgent($workspacesData);
		$sessCount = array_sum($byAgent);
		$breakdown = $byAgent
			? ' (' . implode(', ', array_map(fn($a, $n) => "{$n} {$a}", array_keys($byAgent), $byAgent)) . ')'
			: '';
		$geoCount = count($layoutByWsRef);

		$this->cli->successMsg(
			($this->dryRun ? 'Would save' : 'Saved') . " {$wsCount} workspaces ({$geoCount} with split geometry), {$surfCount} surfaces, "
			. "{$sessCount} agent sessions{$breakdown} → {$this->bakFile}"
		);

		return 0;
	}

	/**
	 * Each live workspace's real split geometry, keyed by workspace ref, ready to store.
	 *
	 * `cmux tree` — the rest of this backup — reports panes as a flat list with no
	 * orientation, divider ratio or nesting, so a workspace split top/bottom and one
	 * split left/right are byte-identical in it and restore could only guess. `layout
	 * get` is the only faithful source, reached through a throwaway named layout per
	 * workspace (save → get → delete).
	 *
	 * What is stored is GEOMETRY ONLY — `command` and `cwd` are dropped. cmux records
	 * the command each surface was launched with, and replaying that would re-run it, so
	 * a restored workspace would launch an agent itself on top of the resume restore
	 * sends. cwds go with it because restore applies every recorded cwd through its own
	 * is_dir guard; a directory deleted since the backup must never reach cmux.
	 *
	 * A workspace cmux can't capture is simply absent from the map: restore then rebuilds
	 * it from panes[] as before.
	 */
	protected function captureLayoutTrees(array $windows): array {
		$byWsRef = [];
		foreach ($windows as $window) {
			foreach ($window['workspaces'] ?? [] as $ws) {
				$ref = $ws['ref'] ?? '';
				if ($ref === '') {
					continue;
				}

				$tree = $this->cmux->captureLayoutTree($ref, 'cmux-bak-capture');
				if (is_array($tree) && $tree) {
					$byWsRef[$ref] = $this->cmux->sanitizeLayoutTree($tree, ['command', 'cwd']);
				} elseif ($this->verbose) {
					$this->cli->msg("    ? {$ref} (" . ($ws['title'] ?? '') . ') — cmux reported no layout; its splits will be approximated on restore', 'yellow');
				}
			}
		}

		return $byWsRef;
	}

	/**
	 * Every live agent session bound to the surface it occupies, both agents in one
	 * list sharing one row shape.
	 *
	 * Both agents bind on the surface UUID cmux puts in every surface process's
	 * environment (CMUX_SURFACE_ID) matched against the tree's per-surface `id`;
	 * Claude additionally bridges through a resume script when it was resurrected
	 * behind one. Keying by tty instead — as this used to — mis-pairs sessions,
	 * because cmux recycles tty numbers across surfaces, so one session id gets
	 * stamped onto every surface sharing that tty (dotfiles-e5g).
	 *
	 * Both joins MUST be fed the surface-UUID map: without it the Claude join has
	 * only the resume-script bridge, and cmux writes no resume script for the
	 * sessions it launches itself — which is how a backup came to record 6 codex
	 * sessions and 0 Claude ones (dotfiles-dr9).
	 */
	protected function agentRows(array $tree, array $debug): array {
		$surfaceUuids = $this->cmux->mapSurfaceUuids($tree);
		$claude = $this->cmux->joinSessionsToSurfaces(
			$this->cmux->loadClaudeSessionsByPid(),
			$this->cmux->parseProcTable($this->cmux->psProcTable()),
			$debug,
			$surfaceUuids
		);
		$codex = $this->cmux->joinCodexToSurfaces(
			$this->cmux->loadCodexSessionsByPid(),
			$surfaceUuids
		);

		return array_merge($claude, $codex);
	}

	/** --verbose: what bound where, and why anything live didn't. */
	protected function reportBoundRows(array $rows) {
		$bound   = array_filter($rows, fn($r) => $r['surface_ref'] !== '' && !empty($r['session_id']));
		$unbound = array_filter($rows, fn($r) => $r['surface_ref'] === '' && !empty($r['session_id']));

		$this->cli->msg('  Found ' . count($bound) . ' active agent sessions', 'cyan');
		foreach ($bound as $r) {
			$short  = substr((string) $r['session_id'], 0, 8);
			$agent  = $r['agent'] ?? 'claude';
			$flags  = !empty($r['skip_perms']) ? ' --dangerously-skip-permissions' : '';
			$flags .= !empty($r['model']) ? " --model={$r['model']}" : '';
			$this->cli->msg("    → {$r['surface_ref']} [{$agent}] {$short}… cwd={$r['cwd']}{$flags}", 'green');
		}
		foreach ($unbound as $r) {
			$short = substr((string) $r['session_id'], 0, 8);
			$agent = $r['agent'] ?? 'claude';
			$this->cli->msg("    ? [{$agent}] {$short}… unbound — {$r['reason']}", 'yellow');
		}
	}

	// ── Restore ───────────────────────────────────────────────────────────────

	public function restore(): int {
		if (!$this->prepare()) {
			return 1;
		}

		if (!file_exists($this->bakFile)) {
			$this->cli->err("Backup file not found: {$this->bakFile}\nRun cmux-bak first.");

			return 1;
		}

		$this->liveRows = null;
		$this->skipped  = [];

		$backup = json_decode(file_get_contents($this->bakFile), true);
		$this->cli->msg('Backup from: ' . ($backup['timestamp'] ?? 'unknown'), 'yellow');
		if ($this->dryRun) {
			$this->cli->msg('(dry run — no changes will be made)', 'cyan');
		}
		$this->cli->lineBreak();

		$tree       = $this->cmux->tree();
		$liveBySurf = $this->agentRowsBySurfaceRef($tree);
		$liveById   = $this->agentRowsBySessionId($tree);

		foreach ($backup['workspaces'] ?? [] as $bakWs) {
			$wsTitle = $bakWs['title'] ?? '';
			$this->cli->msg("Workspace: '{$wsTitle}'");

			$currentWs = $this->resolveCurrentWorkspace($tree, $wsTitle, $this->bakWsSessionIds($bakWs), $liveById);
			if ($currentWs) {
				$currentWsRef = $currentWs['ref'] ?? '';
				$liveTitle    = $currentWs['title'] ?? '';
				$renamed      = $liveTitle !== $wsTitle ? " (renamed '{$liveTitle}')" : '';
				$this->cli->msg("  ✓ Exists as {$currentWsRef}{$renamed}", 'green');

				// Map surface title → surface data within this workspace.
				// Index by both raw title and normalized title (spinner prefix stripped)
				// so matches survive Claude Code changing ✳ ↔ ⠂⠒⠐… between backup and restore.
				$currentSurfByTitle = [];
				foreach ($currentWs['panes'] ?? [] as $pane) {
					foreach ($pane['surfaces'] ?? [] as $surf) {
						$data = [
							'ref'      => $surf['ref'] ?? '',
							'pane_ref' => $pane['ref'] ?? '',
							'tty'      => $surf['tty'] ?? '',
							'type'     => $surf['type'] ?? 'terminal',
						];
						$raw        = $surf['title'] ?? '';
						$normalized = $this->normalizeTitle($raw);
						$currentSurfByTitle[$raw]        = $data;
						$currentSurfByTitle[$normalized] = $data;
					}
				}

				foreach ($bakWs['panes'] ?? [] as $bakPane) {
					foreach ($bakPane['surfaces'] ?? [] as $bakSurf) {
						$surfTitle  = $bakSurf['title'] ?? '';
						$bakCwd     = $bakSurf['cwd'] ?? '';
						$surfType   = $bakSurf['type'] ?? 'terminal';
						$norm       = $this->normalizeBakSurface($bakSurf);
						$agent      = $norm['agent'];
						$sessionId  = $norm['session_id'];

						if ($surfType !== 'terminal' || !$sessionId) {
							continue;
						}

						$label = substr($surfTitle, 0, 45);
						$this->cli->msg("  Surface '{$label}'");

						$currentSurf = $currentSurfByTitle[$surfTitle]
							?? $currentSurfByTitle[$this->normalizeTitle($surfTitle)]
							?? null;

						// Liveness first, title second: Claude Code retitles its own tabs, so a
						// live session's surface often no longer carries the backed-up title.
						if (isset($liveById[$sessionId])) {
							$liveSurf = $liveById[$sessionId]['surface_ref'] ?? '';
							if ($currentSurf && $liveSurf === $currentSurf['ref']) {
								$this->cli->msg("    ✓ Same {$agent} session already running", 'green');
							} else {
								$where = $this->liveLocation($liveById[$sessionId]);
								$this->cli->msg("    ✓ {$agent} session already running in {$where}", 'green');
							}
							continue;
						}

						if (!$currentSurf) {
							$this->cli->msg('    ✗ Not found in current workspace', 'yellow');

							if ($this->dryRun) {
								$this->cli->msg('    (dry run — would prompt to open new surface or skip)', 'cyan');
								continue;
							}

							$decision = $this->decideSurfaceNotFound($surfTitle, $bakCwd, $sessionId, $agent);
							if ($decision['choice'] === 'skip') {
								$this->cli->msg('    Skipped.', 'cyan');
								$this->recordSkip($wsTitle, $surfTitle, $norm, $bakCwd, $decision['reason']);
								continue;
							}

							// Open a new surface in the workspace and target it
							$surfRef = $this->openNewSurfaceInWorkspace($currentWsRef, $currentWs);
							if (!$surfRef) {
								$this->cli->err('    Failed to create new surface, skipping.');
								$this->recordSkip($wsTitle, $surfTitle, $norm, $bakCwd, 'cmux would not open a new surface for it');
								continue;
							}
							$this->cli->msg("    → Opened new surface {$surfRef}", 'green');
							$currentSurf = ['ref' => $surfRef, 'tty' => ''];
						}

						$surfRef = $currentSurf['ref'];

						$status = $this->surfaceAgentStatus($liveBySurf, $surfRef, $sessionId);
						if ($status === 'same') {
							$this->cli->msg("    ✓ Same {$agent} session already running", 'green');
						} elseif ($status === 'other') {
							$live      = $liveBySurf[$surfRef];
							$short     = substr((string) $live['session_id'], 0, 8);
							$liveAgent = $live['agent'] ?? 'claude';
							$this->cli->msg("    ✓ Different {$liveAgent} session running ({$short}…), leaving it", 'cyan');
						} else {
							$short = substr($sessionId, 0, 8);
							$this->cli->msg("    ✗ {$agent} not running — resuming {$short}…", 'yellow');
							$this->cdToRecordedCwd($surfRef, $currentWsRef, $bakCwd);
							$resumeCmd = $this->agentResumeCommand($norm);
							$this->cli->msg("    → {$resumeCmd}");
							$this->cmux->sendToSurface($surfRef, $currentWsRef, "{$resumeCmd}\n");
							$this->warnIfCodexTrustPrompt($agent, $surfRef, $currentWsRef);
						}
					}
				}

			} else {
				$bakPanes    = array_values($bakWs['panes'] ?? []);
				$firstCwd    = $this->firstCwdFromBakWs($bakWs);
				$layoutTree  = is_array($bakWs['layout_tree'] ?? null) ? $bakWs['layout_tree'] : null;
				$useGeometry = $this->layoutTreeFitsBakPanes($layoutTree, $bakPanes);

				// A workspace whose every surface carries agent=null is a husk: nothing to
				// resume, so recreating it produces an empty shell. One backup held four
				// husks with the same title and restore silently made four useless
				// workspaces. Ask; the default answer is to leave it out.
				if (!$this->bakWsHasAgentSession($bakWs) && !$this->askCreateHuskWorkspace($bakPanes)) {
					$this->cli->lineBreak();
					continue;
				}

				$this->cli->msg('  ✗ Not found — creating workspace', 'yellow');

				if ($this->dryRun) {
					$surfs   = $this->allSurfacesFromBakWs($bakWs);
					$byAgent = $this->countSessionsByAgent([$bakWs]);
					$sc      = count($surfs);
					$ss      = array_sum($byAgent);
					$pc      = max(1, count($bakPanes));
					$detail  = $byAgent
						? ': ' . implode(', ', array_map(fn($a, $n) => "{$n} {$a}", array_keys($byAgent), $byAgent))
						: '';
					$geo     = $useGeometry ? ', from its recorded split geometry' : '';
					$this->cli->msg("    Would create with {$pc} pane(s), {$sc} surface(s), {$ss} agent session(s){$detail}{$geo}");
					continue;
				}

				// Preferred path: replay cmux's own captured geometry, so the splits come
				// back with the orientation, divider ratios and nesting they had. Anything
				// short of that — no recorded layout, one that no longer describes the
				// recorded panes, or a replay cmux refuses — falls back to rebuilding the
				// pane COUNT as right-splits, which is all `cmux tree` data can support.
				$built = $useGeometry
					? $this->createWorkspaceFromGeometry($wsTitle, $layoutTree, $bakPanes)
					: null;

				if (!$useGeometry && $layoutTree !== null) {
					$this->cli->msg('    ⚠ The recorded split geometry no longer describes the recorded panes — rebuilding as right-splits.', 'yellow');
				}

				$built = $built ?: $this->createWorkspaceWithPaneSplits($wsTitle, $firstCwd, $bakPanes);
				if (!$built) {
					continue;
				}

				$newWsRef   = $built['ws_ref'];
				$paneRefs   = $built['pane_refs'];
				$surfRefs   = $built['surf_refs'];
				$createdCwd = $built['cwd'];

				foreach ($bakPanes as $paneIdx => $bakPane) {
					$paneRef = $paneRefs[$paneIdx] ?? $paneRefs[0] ?? null;

					foreach (array_values($bakPane['surfaces'] ?? []) as $surfIdx => $bakSurf) {
						$bakCwd    = $bakSurf['cwd'] ?? '';
						$surfType  = $bakSurf['type'] ?? 'terminal';
						$surfUrl   = $bakSurf['url'] ?? null;
						// Read per-surface — these used to be read only in the
						// existing-workspace branch above, so a RECREATED workspace
						// resumed every session with whatever $skipPerms/$model had
						// leaked in from that other loop (undefined on the first one),
						// silently dropping --dangerously-skip-permissions/--model.
						$norm      = $this->normalizeBakSurface($bakSurf);
						$agent     = $norm['agent'];
						$sessionId = $norm['session_id'];

						// Surfaces the created workspace already owns are reused in place: a
						// geometry replay rebuilds the whole tab stack at once, and a
						// split-rebuilt workspace at least owns one surface per pane.
						// Anything still missing is created INSIDE its own pane, never
						// dumped into pane 0.
						$targetRef   = $surfRefs[$paneIdx][$surfIdx]
							?? $this->cmux->createSurface($newWsRef, $paneRef, $surfType, $surfUrl);
						$targetWsRef = $newWsRef;

						if (!$targetRef) {
							continue;
						}

						// Only cd if it wasn't handled via --cwd on workspace creation
						if (!($paneIdx === 0 && $surfIdx === 0 && $createdCwd === $bakCwd)) {
							$this->cdToRecordedCwd($targetRef, $targetWsRef, $bakCwd);
						}

						if ($sessionId && isset($liveById[$sessionId])) {
							$where = $this->liveLocation($liveById[$sessionId]);
							$this->cli->msg("    ✓ {$agent} {$sessionId} already running in {$where} — not resuming", 'green');
						} elseif ($sessionId) {
							$resumeCmd = $this->agentResumeCommand($norm);
							$this->cli->msg("    → {$resumeCmd}");
							$this->cmux->sendToSurface($targetRef, $targetWsRef, "{$resumeCmd}\n");
							$this->warnIfCodexTrustPrompt($agent, $targetRef, $targetWsRef);
						}
					}
				}
			}

			$this->cli->lineBreak();
		}

		$this->reportSkipped();
		$this->cli->successMsg('Restore complete.');

		return 0;
	}

	/**
	 * Remember a backed-up session this run left unresumed, with everything needed to
	 * resume it by hand later.
	 */
	protected function recordSkip(string $wsTitle, string $surfTitle, array $norm, ?string $cwd, string $reason): void {
		$this->skipped[] = [
			'ws_title'   => $wsTitle,
			'surf_title' => $surfTitle,
			'agent'      => $norm['agent'] ?? 'claude',
			'session_id' => (string) $norm['session_id'],
			'cwd'        => $cwd,
			'reason'     => $reason,
			'command'    => $this->pasteableResumeCommand($norm, $cwd),
		];
	}

	/**
	 * The command a human can paste to resume a session restore didn't: the very
	 * `cmux-bak restore` sends into a surface, preceded by the `cd` it would have sent
	 * first. Both come from the same builder as the real resume, so a change to how
	 * restore resumes a session cannot drift from what the summary tells the user to
	 * run — and a recorded directory that no longer exists is left off rather than
	 * handed over as a command that dies on its first half.
	 */
	protected function pasteableResumeCommand(array $norm, ?string $cwd): string {
		$resume = $this->agentResumeCommand($norm);

		return !empty($cwd) && is_dir($cwd)
			? "cd {$cwd} && {$resume}"
			: $resume;
	}

	/**
	 * The one resume command builder every restore/audit path sends. CODEX_HOME is
	 * prefixed here rather than carried in opts: opts are `codex resume` flags, and
	 * graveyard tombstones copy opts verbatim and prefix the home themselves.
	 */
	protected function agentResumeCommand(array $norm): string {
		return $this->cmux()->codexHomePrefix($norm['codex_home'] ?? null)
			. $this->cmux()->buildAgentResumeCommand(
				$norm['agent'] ?? 'claude',
				(string) $norm['session_id'],
				(bool) ($norm['skip_perms'] ?? false),
				$norm['model'] ?? null,
				$norm['opts'] ?? []
			);
	}

	/**
	 * List every session this run left behind, each with its paste-ready resume
	 * command. A skip is a decision to not restore something that was backed up, and
	 * an auto-confirmed or non-interactive run makes those decisions with nobody
	 * watching — printing them is what keeps a skip recoverable instead of lossy.
	 */
	protected function reportSkipped(): void {
		if (!$this->skipped) {
			return;
		}

		$this->cli->msg('Skipped ' . count($this->skipped) . ' agent session(s) — resume by hand with:', 'yellow');
		foreach ($this->skipped as $s) {
			$label = substr((string) $s['surf_title'], 0, 45);
			$short = substr($s['session_id'], 0, 8);
			$this->cli->msg("  [{$s['agent']}] '{$label}' in '{$s['ws_title']}' ({$short}… — {$s['reason']})", 'cyan');
			$this->cli->msg("    {$s['command']}");
		}
		$this->cli->lineBreak();
	}

	// ── Audit ───────────────────────────────────────────────────────────────

	/**
	 * Read-only diff: which backed-up agent sessions are still running?
	 *
	 * Liveness is matched by session id (not tty/title, both of which drift):
	 * the deterministic session↔surface joins report every live Claude and codex
	 * and where each currently lives. A backed-up session absent from that set did
	 * not re-open. For the missing ones we offer to resume into their existing
	 * surface (dead-session-in-live-surface — the common post-restart case);
	 * a vanished workspace/surface is deferred to `restore` to recreate.
	 */
	public function audit(): int {
		if (!$this->prepare()) {
			return 1;
		}

		if (!file_exists($this->bakFile)) {
			$this->cli->err("Backup file not found: {$this->bakFile}\nRun cmux-bak first.");

			return 1;
		}

		$this->liveRows = null;

		$backup = json_decode(file_get_contents($this->bakFile), true);
		$this->cli->msg('Auditing against backup from: ' . ($backup['timestamp'] ?? 'unknown'), 'yellow');
		if ($this->dryRun) {
			$this->cli->msg('(dry run — no changes will be made)', 'cyan');
		}
		$this->cli->lineBreak();

		// Live session_id → current location, via the deterministic joins.
		$liveById = $this->agentRowsBySessionId();

		$missing = [];
		$running = 0;
		$total   = 0;

		foreach ($backup['workspaces'] ?? [] as $bakWs) {
			$wsTitle = $bakWs['title'] ?? '';
			foreach ($bakWs['panes'] ?? [] as $bakPane) {
				foreach ($bakPane['surfaces'] ?? [] as $bakSurf) {
					$norm  = $this->normalizeBakSurface($bakSurf);
					$sid   = $norm['session_id'];
					$agent = $norm['agent'];
					if (($bakSurf['type'] ?? 'terminal') !== 'terminal' || !$sid) {
						continue;
					}

					$total++;
					$label = substr($bakSurf['title'] ?? '', 0, 45);

					if (isset($liveById[$sid])) {
						$running++;
						$loc   = $liveById[$sid];
						$where = $loc['surface_ref']
							? "{$loc['workspace_ref']} / {$loc['surface_ref']}"
							: '(live, surface unbound)';
						$this->cli->msg("  ✓ [{$agent}] {$label} — running [{$where}]", 'green');
					} else {
						$short   = substr($sid, 0, 8);
						$bakCwd  = $bakSurf['cwd'] ?? '';
						$txPath  = $norm['codex_home'] !== null
							? $this->cmux->codexRolloutPathInHome($sid, $norm['codex_home'])
							: $this->cmux->transcriptPathFor($agent, $sid, $bakCwd);
						$hasTx   = $txPath !== null && file_exists($txPath);
						$note    = $hasTx ? 'resumable' : 'transcript NOT found';
						$this->cli->msg("  ✗ [{$agent}] {$label} — NOT running ({$short}…, {$note})", 'yellow');
						$missing[] = [
							'ws_title'   => $wsTitle,
							'ws_sids'    => $this->bakWsSessionIds($bakWs),
							'surf'       => $bakSurf,
							'session_id' => $sid,
							'agent'      => $agent,
							'resumable'  => $hasTx,
						];
					}
				}
			}
		}

		$this->cli->lineBreak();
		$this->cli->msg(
			"Backed-up agent sessions: {$total} — running: {$running}, missing: " . count($missing),
			'cyan'
		);

		if (!$missing) {
			$this->cli->successMsg('All backed-up agent sessions are live. Nothing to restore.');
			return 0;
		}

		if ($this->dryRun) {
			$this->cli->msg('(dry run — re-run without --dry-run to resume the missing session(s))', 'cyan');
			return 0;
		}

		$this->cli->lineBreak();
		if (!$this->cli->confirm('Resume the ' . count($missing) . ' missing session(s)?')) {
			$this->cli->msg('Left as-is.', 'cyan');
			return 0;
		}

		$tree = $this->cmux->tree();
		foreach ($missing as $m) {
			$this->resumeMissing($tree, $liveById, $m);
		}

		$this->cli->successMsg('Audit resume complete.');

		return 0;
	}

	/**
	 * Resume one missing session into its existing surface, matched by workspace
	 * (title, else the workspace hosting its live siblings) + (normalized) surface title. Skips — pointing at `restore` — when
	 * the workspace or surface is gone, and refuses to clobber a surface that
	 * already hosts a live agent session.
	 */
	protected function resumeMissing(array $tree, array $liveById, array $m) {
		$surf  = $m['surf'];
		$sid   = $m['session_id'];
		$agent = $m['agent'] ?? 'claude';
		$label = substr($surf['title'] ?? '', 0, 45);
		$this->cli->msg("Resuming [{$agent}] '{$label}'");

		if (!$m['resumable']) {
			$this->cli->err('    Transcript not found — cannot resume. Skipping.');
			return;
		}

		$currentWs = $this->resolveCurrentWorkspace($tree, $m['ws_title'], $m['ws_sids'] ?? [], $liveById);
		if (!$currentWs) {
			$this->cli->msg("    ✗ Workspace '{$m['ws_title']}' is gone — run `cmux-bak restore` to recreate it.", 'yellow');
			return;
		}
		$wsRef = $currentWs['ref'] ?? '';

		$target   = null;
		$wantRaw  = $surf['title'] ?? '';
		$wantNorm = $this->normalizeTitle($wantRaw);
		foreach ($currentWs['panes'] ?? [] as $pane) {
			foreach ($pane['surfaces'] ?? [] as $s) {
				$raw = $s['title'] ?? '';
				if ($raw === $wantRaw || $this->normalizeTitle($raw) === $wantNorm) {
					$target = $s;
					break 2;
				}
			}
		}
		if (!$target) {
			$this->cli->msg("    ✗ Surface not found in '{$m['ws_title']}' — run `cmux-bak restore` to recreate it.", 'yellow');
			return;
		}
		$surfRef = $target['ref'] ?? '';

		// Don't clobber a live agent session already running on this surface.
		foreach ($liveById as $liveSid => $row) {
			if (($row['surface_ref'] ?? '') === $surfRef) {
				$short     = substr((string) $liveSid, 0, 8);
				$liveAgent = $row['agent'] ?? 'claude';
				$this->cli->msg("    ✓ A {$liveAgent} session ({$short}…) is already running here — leaving it.", 'cyan');
				return;
			}
		}

		$norm      = $this->normalizeBakSurface($surf);
		$bakCwd    = $surf['cwd'] ?? '';

		$this->cdToRecordedCwd($surfRef, $wsRef, $bakCwd);
		$resumeCmd = $this->agentResumeCommand($norm);
		$this->cli->msg("    → {$resumeCmd}");
		$this->cmux->sendToSurface($surfRef, $wsRef, "{$resumeCmd}\n");
		$this->warnIfCodexTrustPrompt($agent, $surfRef, $wsRef);
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/** Codex pauses at this prompt in an untrusted cwd; never answer it on the user's behalf. */
	protected function warnIfCodexTrustPrompt(string $agent, string $surfRef, string $wsRef): void {
		if ($agent !== 'codex' || $this->dryRun) { return; }
		$this->waitForCodexPrompt();
		$screen = $this->cmux->readScreen($surfRef, $wsRef);
		if (stripos($screen, 'Do you trust the contents of this directory?') === false) { return; }
		$this->cli->err('    Codex is awaiting trust confirmation in this surface; resume is not complete.');
	}

	/**
	 * Codex's startup prompt is drawn asynchronously after the resume is typed; half a
	 * second is the empirically long-enough settle. Sleeper for the same reason as
	 * waitForShellSetup(): the wait is real in production and incidental in tests.
	 */
	protected function waitForCodexPrompt(): void {
		Sleeper::usleep(500000);
	}

	/**
	 * Every live agent session, memoized — the single source both liveness views
	 * (by surface, by session id) are indexed from, so a fact one of them can see is
	 * never invisible to the other.
	 */
	protected function liveAgentRows(?array $tree = null): array {
		if ($this->liveRows === null) {
			$this->liveRows = $this->agentRows(
				$tree ?? $this->cmux->tree(),
				$this->cmux->parseDebugTerminals($this->cmux->debugTerminals())
			);
		}

		return $this->liveRows;
	}

	/**
	 * Live agent sessions (both agents) indexed by the surface they currently
	 * occupy: [ surface_ref => join row ]. Built from the deterministic, tty-free
	 * joins so a surface's liveness is judged by the surface a session actually
	 * launched in — not by a tty it happens to share with another surface
	 * (dotfiles-e5g).
	 */
	protected function agentRowsBySurfaceRef(?array $tree = null): array {
		$bySurf = [];
		foreach ($this->liveAgentRows($tree) as $r) {
			$ref = $r['surface_ref'] ?? '';
			if ($ref !== '') {
				$bySurf[$ref] = $r;
			}
		}
		return $bySurf;
	}

	/**
	 * The same live agent sessions indexed by session id: [ session_id => join row ].
	 *
	 * This is the GLOBAL view — a session found here is running SOMEWHERE in cmux,
	 * which is a different question from `agentRowsBySurfaceRef()`'s "is anything
	 * running on this surface". Restore needs both: a backed-up surface that no longer
	 * exists under its recorded title may well have been retitled or moved, and its
	 * session is then live in a surface restore is not looking at. Resuming it again
	 * would run one session twice.
	 */
	protected function agentRowsBySessionId(?array $tree = null): array {
		$byId = [];
		foreach ($this->liveAgentRows($tree) as $r) {
			if (!empty($r['session_id'])) {
				$byId[$r['session_id']] = $r;
			}
		}
		return $byId;
	}

	/**
	 * PURE. Decide what to do with a surface we want to resume $wantSid into,
	 * given the live-by-surface_ref map:
	 *   'same'   — our session is already live on this surface (nothing to do)
	 *   'other'  — some other agent session is live here (leave it alone)
	 *   'resume' — nothing live on this surface (safe to resume)
	 *
	 * Session ids are compared without regard to agent: they're uuids from
	 * different generators, so a cross-agent id collision isn't a thing, and a
	 * codex sitting where a Claude was backed up from is still 'other'.
	 */
	protected function surfaceAgentStatus(array $liveBySurf, string $surfRef, ?string $wantSid): string {
		$live = $liveBySurf[$surfRef] ?? null;
		if (!$live) {
			return 'resume';
		}
		return ($live['session_id'] ?? null) === $wantSid ? 'same' : 'other';
	}

	/**
	 * PURE. Read one backed-up surface's agent fields, tolerating v1 files.
	 * Returns [agent, session_id, model, skip_perms, opts, codex_home].
	 *
	 * v2 stores a single generic agent per surface; v1 stored claude_* keys with no
	 * agent at all. bak.json is a cache every run rewrites wholesale, so this shim
	 * only has to cover a file already on disk at upgrade time — it goes away next
	 * release. A surface carrying a session id but no agent is read as claude, so a
	 * partial/hand-edited file can never turn into a stray `codex resume`.
	 */
	protected function normalizeBakSurface(array $bakSurf): array {
		$sessionId = $bakSurf['agent_session_id'] ?? $bakSurf['claude_session_id'] ?? null;

		return [
			'agent'      => $sessionId ? ($bakSurf['agent'] ?? 'claude') : null,
			'session_id' => $sessionId,
			'model'      => $bakSurf['agent_model'] ?? $bakSurf['claude_model'] ?? null,
			'skip_perms' => (bool) ($bakSurf['agent_skip_permissions'] ?? $bakSurf['claude_skip_permissions'] ?? false),
			'opts'       => is_array($bakSurf['agent_opts'] ?? null) ? $bakSurf['agent_opts'] : [],
			// Absent from default-home and pre-codex-home backups, which resume as before.
			'codex_home' => $sessionId && ($bakSurf['agent'] ?? null) === 'codex'
				&& is_string($bakSurf['agent_codex_home'] ?? null) && $bakSurf['agent_codex_home'] !== ''
				? $bakSurf['agent_codex_home'] : null,
		];
	}

	/** PURE. [ agent => session count ] across a backup's workspaces, agents with none omitted. */
	protected function countSessionsByAgent(array $workspaces): array {
		$counts = [];
		foreach ($workspaces as $ws) {
			foreach ($ws['panes'] ?? [] as $pane) {
				foreach ($pane['surfaces'] ?? [] as $surf) {
					$norm = $this->normalizeBakSurface($surf);
					if ($norm['session_id']) {
						$agent = $norm['agent'];
						$counts[$agent] = ($counts[$agent] ?? 0) + 1;
					}
				}
			}
		}
		ksort($counts);
		return $counts;
	}

	/**
	 * PURE. Build the backup `workspaces` structure from a cmux tree and the
	 * deterministic session↔surface join. Sessions bind to surfaces by
	 * surface_ref, never by tty: cmux recycles tty numbers across surfaces, so a
	 * tty key stamps one session id onto every surface sharing that tty (the
	 * duplicate-session-id bug, dotfiles-e5g). surface_ref pairs each session with
	 * exactly the surface it launched. A terminal with no join row (a plain shell,
	 * no live Claude) falls back to the debug-terminals cwd map, also by ref.
	 *
	 * Each workspace also carries `layout_tree` — its real split geometry, which the flat
	 * panes[] cannot express — whenever captureLayoutTrees() got one for it.
	 *
	 * @param array $windows        tree['windows']
	 * @param array $joinRows       Cmux::joinSessionsToSurfaces() output
	 * @param array $cwdBySurf      surface_ref => cwd, for terminals with no live Claude
	 * @param array $layoutByWsRef  workspace_ref => sanitized cmux layout tree
	 * @return array workspaces[]
	 */
	protected function buildWorkspacesData(array $windows, array $joinRows, array $cwdBySurf, array $layoutByWsRef = []): array {
		$bySurf = [];
		foreach ($joinRows as $r) {
			$ref = $r['surface_ref'] ?? '';
			if ($ref !== '') {
				$bySurf[$ref] = $r;
			}
		}

		$workspacesData = [];
		foreach ($windows as $window) {
			foreach ($window['workspaces'] ?? [] as $ws) {
				$wsData = [
					'title'       => $ws['title'] ?? '',
					'ref'         => $ws['ref'] ?? '',
					'description' => $ws['description'] ?? null,
					'panes'       => [],
				];

				$layoutTree = $layoutByWsRef[$ws['ref'] ?? ''] ?? null;
				if (is_array($layoutTree)) {
					$wsData['layout_tree'] = $layoutTree;
				}

				foreach ($ws['panes'] ?? [] as $pane) {
					$paneData = [
						'ref'      => $pane['ref'] ?? '',
						'index'    => $pane['index'] ?? 0,
						'surfaces' => [],
					];

					foreach ($pane['surfaces'] ?? [] as $surf) {
						$surfRef   = $surf['ref'] ?? '';
						$type      = $surf['type'] ?? 'terminal';
						$agent     = null;
						$sessionId = null;
						$cwd       = null;
						$skipPerms = false;
						$model     = null;
						$opts      = [];
						$codexHome = null;

						if ($type === 'terminal') {
							$row = $bySurf[$surfRef] ?? null;
							if ($row) {
								$agent     = $row['agent'] ?? 'claude';
								$sessionId = $row['session_id'];
								$cwd       = $row['cwd'];
								$skipPerms = (bool) ($row['skip_perms'] ?? false);
								$model     = $row['model'] ?? null;
								$opts      = $row['opts'] ?? [];
								$codexHome = $row['codex_home'] ?? null;
							} else {
								$cwd = $cwdBySurf[$surfRef] ?? null;
							}
						}

						$paneData['surfaces'][] = [
							'ref'                    => $surfRef,
							'title'                  => $surf['title'] ?? '',
							'type'                   => $type,
							'tty'                    => $surf['tty'] ?? '',
							'url'                    => $surf['url'] ?? null,
							'cwd'                    => $cwd,
							'agent'                  => $agent,
							'agent_session_id'       => $sessionId,
							'agent_skip_permissions' => $skipPerms,
							'agent_model'            => $model,
							// Agent-specific knobs with no cross-agent meaning — for
							// codex, the sandbox/approval/effort that `codex resume`
							// will NOT rehydrate on its own.
							'agent_opts'             => $opts,
							'index_in_pane'          => $surf['index_in_pane'] ?? 0,
						];
						// Only a non-default home is written, so default backups keep their shape.
						if ($codexHome !== null && $codexHome !== '') {
							$paneData['surfaces'][count($paneData['surfaces']) - 1]['agent_codex_home'] = $codexHome;
						}
					}

					$wsData['panes'][] = $paneData;
				}

				$workspacesData[] = $wsData;
			}
		}

		return $workspacesData;
	}

	/**
	 * Strip the leading status indicator that Claude Code prepends to terminal titles.
	 * Claude uses spinner chars (⠂⠒⠐…) while active and ✳ when idle — these change
	 * between backup time and restore time, so we normalize them away for matching.
	 */
	/**
	 * The live workspace a backed-up one now is: same title, or — when it has been
	 * renamed — the workspace hosting any of its sessions that are still live.
	 * Matching on title alone recreated a renamed workspace and resumed its live
	 * sessions a second time.
	 */
	protected function resolveCurrentWorkspace(array $tree, string $title, array $sessionIds, array $liveById): ?array {
		$ws = $this->cmux->findWorkspaceByTitle($tree, $title);
		if ($ws) {
			return $ws;
		}
		foreach ($sessionIds as $sid) {
			$wsRef = $liveById[$sid]['workspace_ref'] ?? '';
			if ($wsRef !== '' && ($ws = $this->cmux->findWorkspaceByRef($tree, $wsRef))) {
				return $ws;
			}
		}
		return null;
	}

	/** PURE. Agent session ids recorded anywhere in one backed-up workspace. */
	protected function bakWsSessionIds(array $bakWs): array {
		$ids = [];
		foreach ($bakWs['panes'] ?? [] as $pane) {
			foreach ($pane['surfaces'] ?? [] as $surf) {
				$sid = $this->normalizeBakSurface($surf)['session_id'];
				if ($sid) {
					$ids[] = $sid;
				}
			}
		}
		return $ids;
	}

	/** PURE. Where a live join row sits, for messages. */
	protected function liveLocation(array $row): string {
		$parts = array_filter([$row['workspace_ref'] ?? '', $row['surface_ref'] ?? '']);
		return $parts ? implode(' / ', $parts) : 'somewhere in cmux (surface unbound)';
	}

	protected function normalizeTitle(string $title): string {
		// Strip any leading non-ASCII characters (the icon) plus following whitespace
		return preg_replace('/^[^\x00-\x7F]+\s*/u', '', $title);
	}

	/**
	 * Send `cd <cwd>` into a surface — unless the recorded directory is gone.
	 *
	 * A backup is a snapshot of directories that can be renamed, moved or deleted
	 * before it is ever restored, and cd'ing into one of those blind just leaves a
	 * shell error on screen (a restore did exactly that with a since-deleted
	 * ~/Downloads path). An agent resume follows either way: the shell's spawn
	 * directory is a worse cwd than the recorded one, but far better than no resume.
	 *
	 * Returns whether the cd was sent.
	 */
	protected function cdToRecordedCwd(string $surfRef, string $wsRef, ?string $cwd): bool {
		if (empty($cwd)) {
			return false;
		}

		if (!is_dir($cwd)) {
			$this->cli->msg("    ⚠ Recorded cwd no longer exists: {$cwd} — skipping the cd.", 'yellow');

			return false;
		}

		$this->cli->msg("    → cd {$cwd}");
		$this->cmux->sendToSurface($surfRef, $wsRef, "cd {$cwd}\n");
		$this->waitForShellSetup();

		return true;
	}

	/**
	 * The pause after typing a cd into a fresh shell, before the agent resume that
	 * depends on it. Sleeper, not usleep(), for the same reason the model store uses
	 * it: a real wait here would charge every restore test 0.3s per surface, and the
	 * wait is incidental to what those tests assert.
	 */
	protected function waitForShellSetup(): void {
		if (!$this->dryRun) {
			Sleeper::usleep(300000);
		}
	}

	/**
	 * PURE. Whether a recorded layout tree can be trusted to carry this workspace's
	 * recorded surfaces.
	 *
	 * The layout tree and the flat panes[] are two views of one workspace, joined
	 * positionally: cmux's depth-first leaf order matches the pane order `cmux tree`
	 * reports, so pane N of one is pane N of the other. That join only holds while both
	 * views describe the same shape, and they can disagree — cmux drops surface types it
	 * cannot express in a layout (agent-session, markdown, …), and a hand-edited or
	 * part-written bak.json can say anything. So the pane count, every pane's tab count
	 * and every tab's type have to line up before a session is sent anywhere; on any
	 * disagreement the caller rebuilds from panes[] instead of resuming a session into
	 * the wrong tab.
	 */
	protected function layoutTreeFitsBakPanes(?array $layoutTree, array $bakPanes): bool {
		if (!$layoutTree || !$bakPanes) {
			return false;
		}

		$layoutPanes = $this->cmux->layoutTreePanes($layoutTree);
		if (count($layoutPanes) !== count($bakPanes)) {
			return false;
		}

		foreach (array_values($bakPanes) as $i => $bakPane) {
			$bakSurfaces = array_values($bakPane['surfaces'] ?? []);
			if (count($layoutPanes[$i]) !== count($bakSurfaces)) {
				return false;
			}

			foreach ($bakSurfaces as $j => $bakSurf) {
				$want = $bakSurf['type'] ?? 'terminal';
				$have = $layoutPanes[$i][$j]['type'] ?? 'terminal';
				if ($want !== $have) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Create a workspace by replaying its recorded split geometry, returning the handles
	 * the surface-placement loop needs — or null to fall back to a pane-split rebuild.
	 *
	 * No `--cwd`: the stored tree is geometry only, and every recorded cwd is applied
	 * per-surface afterwards through the is_dir guard, so one base directory for the
	 * whole workspace would only fight that.
	 *
	 * A replay can come back with fewer surfaces than it was asked for. The tabs that DID
	 * come back keep their positional owner, the rest are created in their own pane by
	 * the placement loop — better than abandoning a workspace cmux has already opened
	 * (falling back here would leave that one behind and build a second).
	 */
	protected function createWorkspaceFromGeometry(string $wsTitle, array $layoutTree, array $bakPanes): ?array {
		if ($this->verbose) {
			$this->cli->msg('    Creating from recorded split geometry (' . count($bakPanes) . ' pane(s))');
		}

		$node = $this->cmux->newWorkspaceWithLayout($wsTitle, null, $layoutTree);
		if (!$node || empty($node['ref'])) {
			$this->cli->msg('    ⚠ cmux could not replay the recorded split geometry — rebuilding as right-splits.', 'yellow');

			return null;
		}

		$paneRefs = [];
		$surfRefs = [];
		foreach (array_values($node['panes'] ?? []) as $paneIdx => $pane) {
			$paneRefs[$paneIdx] = $pane['ref'] ?? null;
			foreach (array_values($pane['surfaces'] ?? []) as $surfIdx => $surf) {
				if (!empty($surf['ref'])) {
					$surfRefs[$paneIdx][$surfIdx] = $surf['ref'];
				}
			}
		}

		$this->cli->msg("    Created as {$node['ref']} with its recorded splits", 'green');

		$wanted = array_sum(array_map(fn($p) => count($p['surfaces'] ?? []), $bakPanes));
		$got    = array_sum(array_map('count', $surfRefs));
		if ($got < $wanted) {
			$this->cli->msg("    ⚠ The replayed workspace came back with fewer surfaces than recorded ({$got} of {$wanted}) — the rest are opened in their own pane.", 'yellow');
		}

		return [
			'ws_ref'    => $node['ref'],
			'pane_refs' => $paneRefs,
			'surf_refs' => $surfRefs,
			'cwd'       => null,
		];
	}

	/**
	 * Create a workspace and rebuild its recorded pane COUNT as right-splits, returning
	 * the same handles createWorkspaceFromGeometry() does (or null if cmux won't create
	 * it). The fallback for a backup with no usable geometry: cmux gives a new workspace
	 * exactly one pane, so panes 1..n are split off, and since `cmux tree` reports panes
	 * flat — no orientation, no divider ratio — every one of them is a right-split at
	 * cmux's default ratio.
	 */
	protected function createWorkspaceWithPaneSplits(string $wsTitle, ?string $firstCwd, array $bakPanes): ?array {
		if ($this->verbose) {
			$this->cli->msg('    ' . ($firstCwd
				? "Creating with cwd {$firstCwd}"
				: 'Creating with no cwd (nothing recorded, or none of it still exists)'));
		}

		$newWs = $this->cmux->newWorkspaceOrNull($wsTitle, $firstCwd ?: null);
		if (!$newWs) {
			$this->cli->err("    Failed to create workspace '{$wsTitle}'");

			return null;
		}

		$newWsRef = $newWs['ref'];
		$this->cli->msg("    Created as {$newWsRef}", 'green');

		$paneRefs = [0 => $newWs['firstPaneRef'] ?? null];
		$surfRefs = [];
		if (!empty($newWs['firstSurfRef'])) {
			$surfRefs[0][0] = $newWs['firstSurfRef'];
		}

		for ($i = 1, $n = count($bakPanes); $i < $n; $i++) {
			$made = $this->cmux->newPane($newWsRef, 'right');
			if (!$made || empty($made['pane_ref'])) {
				// Pane 1 takes the orphaned surfaces as TABS. Aiming them at pane 1's own
				// surface instead would resume two sessions into one terminal.
				$this->cli->msg('    ⚠ Could not create pane ' . ($i + 1) . ' — its surfaces become tabs in pane 1.', 'yellow');
				$paneRefs[$i] = $paneRefs[0];
				continue;
			}

			$this->cli->msg('    → Pane ' . ($i + 1) . " split right as {$made['pane_ref']}", 'green');
			$paneRefs[$i] = $made['pane_ref'];
			if (!empty($made['surface_ref'])) {
				$surfRefs[$i][0] = $made['surface_ref'];
			}
		}

		return [
			'ws_ref'    => $newWsRef,
			'pane_refs' => $paneRefs,
			'surf_refs' => $surfRefs,
			'cwd'       => $firstCwd,
		];
	}

	/** PURE. Whether any surface in a backed-up workspace carries an agent session. */
	protected function bakWsHasAgentSession(array $bakWs): bool {
		foreach ($bakWs['panes'] ?? [] as $pane) {
			foreach ($pane['surfaces'] ?? [] as $surf) {
				if ($this->normalizeBakSurface($surf)['session_id']) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Ask whether to recreate a missing workspace that holds no agent session at all.
	 * Returns true to create it.
	 *
	 * Enter (or anything unrecognized) means skip: an agent-less workspace carries no
	 * state, so the answer that leaves no litter behind is the default. Silent runs
	 * can neither show the prompt nor read an answer, so they take that default;
	 * --yes means the caller has pre-answered every prompt affirmatively.
	 */
	protected function askCreateHuskWorkspace(array $bakPanes): bool {
		$surfaces = 0;
		foreach ($bakPanes as $pane) {
			$surfaces += count($pane['surfaces'] ?? []);
		}

		$this->cli->msg("  ✗ Not found — and it has no agent sessions to restore ({$surfaces} plain surface(s))", 'yellow');

		if ($this->dryRun) {
			$this->cli->msg('    (dry run — would prompt to recreate the empty workspace or skip)', 'cyan');

			return false;
		}

		if ($this->cli->isAutoconfirm()) {
			$this->cli->msg('    Recreating it anyway (--yes).', 'cyan');

			return true;
		}

		if ($this->cli->isSilent()) {
			return false;
		}

		$this->cli->msg('    Recreating it gives you an empty workspace. What would you like to do?', 'cyan');
		$this->cli->msg('      [c] Create the empty workspace anyway');
		$this->cli->msg('      [s] Skip (default)');

		while (true) {
			$answer = strtolower(trim((string) $this->cli->ask('    Choice [c/s]: ')));
			if ($answer === 'c' || $answer === 'create') {
				return true;
			}
			if ($answer === 's' || $answer === 'skip' || $answer === '') {
				$this->cli->msg('    Skipped.', 'cyan');

				return false;
			}
			$this->cli->msg('    Please enter c or s.', 'yellow');
		}
	}

	/**
	 * The first recorded cwd in a workspace that STILL EXISTS, for `workspace create
	 * --cwd`. A since-deleted directory there would make cmux either fail the create
	 * or open the workspace somewhere unexpected, so stale entries are passed over.
	 */
	protected function firstCwdFromBakWs(array $bakWs) {
		foreach ($bakWs['panes'] ?? [] as $pane) {
			foreach ($pane['surfaces'] ?? [] as $surf) {
				if (!empty($surf['cwd']) && is_dir($surf['cwd'])) {
					return $surf['cwd'];
				}
			}
		}
		return null;
	}

	protected function allSurfacesFromBakWs(array $bakWs) {
		$surfs = [];
		foreach ($bakWs['panes'] ?? [] as $pane) {
			foreach ($pane['surfaces'] ?? [] as $surf) {
				$surfs[] = $surf;
			}
		}
		return $surfs;
	}

	/**
	 * Decide what to do with a backed-up surface that can't be matched by title:
	 * open a new surface and resume into it, or leave the session alone.
	 *
	 * Returns [ choice => 'new'|'skip', reason => string ]; the reason is what the
	 * end-of-run summary tells the user about a skip.
	 *
	 * The three non-interactive answers, in the order they're consulted:
	 *
	 * --yes means "do the thing", as it does at the husk prompt — but only after
	 * asking whether this session is running ANYWHERE in cmux, not merely on the
	 * surface we were aiming at. An unmatched title is most often a surface that was
	 * retitled or moved, and its session is then live somewhere restore isn't looking;
	 * resuming it again runs one session twice, in two terminals, over one transcript.
	 * A duplicate empty surface is cheap and reversible, that is not.
	 *
	 * Silent mode can neither show the prompt nor read an answer, so it takes the
	 * conservative default and skips.
	 *
	 * A prompt with no tty behind stdin blocks until the process is killed — the whole
	 * of a restore stalled on one unmatched title — so it skips too, and says so on
	 * stderr, which survives being piped or captured.
	 */
	protected function decideSurfaceNotFound(string $surfTitle, string $cwd, string $sessionId, string $agent = 'claude'): array {
		$short = substr($sessionId, 0, 8);
		$label = substr($surfTitle, 0, 50);
		$this->cli->msg("    '{$label}' | {$agent} {$short}… | cwd: {$cwd}", 'cyan');

		if ($this->cli->isAutoconfirm()) {
			$this->cli->msg('    Opening a new surface for it (--yes).', 'cyan');

			return ['choice' => 'new', 'reason' => ''];
		}

		if ($this->cli->isSilent()) {
			return ['choice' => 'skip', 'reason' => 'silent run took the default'];
		}

		if (!$this->cli->isInteractive()) {
			$this->cli->errStderr(
				"    ⚠ stdin is not a tty — auto-skipped the new-surface prompt for [{$agent}] {$sessionId}."
				. ' Re-run interactively, or with --yes to open a new surface for it.'
			);

			return ['choice' => 'skip', 'reason' => 'prompt auto-skipped (stdin is not a tty)'];
		}

		$this->cli->msg('    What would you like to do?', 'cyan');
		$this->cli->msg("      [n] Open a new surface in this workspace and resume the {$agent} session");
		$this->cli->msg('      [s] Skip');

		while (true) {
			$answer = strtolower(trim($this->cli->ask('    Choice [n/s]: ')));
			if ($answer === 'n' || $answer === 'new') {
				return ['choice' => 'new', 'reason' => ''];
			}
			if ($answer === 's' || $answer === 'skip' || $answer === '') {
				return ['choice' => 'skip', 'reason' => 'skipped at the prompt'];
			}
			$this->cli->msg('    Please enter n or s.', 'yellow');
		}
	}

	/**
	 * Create a new terminal surface in an existing workspace and return its ref, as a
	 * tab of its first pane so a multi-pane workspace keeps its shape.
	 *
	 * Goes through the Cmux helper rather than shelling out here: that one identifies
	 * the surface it just made by DIFFING the workspace's surfaces, where this used to
	 * take the last ref in the tree — and surface order is not creation order once a
	 * workspace has more than one pane, so the ref handed back could belong to an
	 * existing surface and the resume would land on top of whatever was in it.
	 */
	protected function openNewSurfaceInWorkspace(string $wsRef, array $currentWs) {
		return $this->cmux()->createSurface(
			$wsRef,
			$currentWs['panes'][0]['ref'] ?? null,
			'terminal',
			null
		);
	}
}
