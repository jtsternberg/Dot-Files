<?php
namespace JT;

class Graveyard {

	// stripGlyph(): shared with Helpers\Cmux via the trait, NOT borrowed off
	// $this->transport — the served page renders with a transport that has no cmux
	// behind it at all (graveyard_router.php). Same reasoning for the statusline
	// probe, which CmuxTransport also needs for liveSessions()'s second-pass bind.
	use \JT\Helpers\TitleGlyphTrait;
	use \JT\Helpers\StatuslineProbeTrait;

	// Active-turn markers Claude Code prints while a turn is running. Absence-based
	// detection (NOT prompt matching, which is fragile with custom/powerline prompts).
	const ACTIVE_TURN_RE = '/(esc to interrupt|\(\s*[\d.]+k?\s+tokens\s*\)|Cogitating|Thinking…|Pondering|Deciphering)/i';

	const IDLE_FLOOR_DEFAULT = 15; // seconds; JSONL must be quiet at least this long

	// Raw Ctrl-C byte. Clears whatever is half-typed in Claude Code's prompt box
	// before we issue /export. `cmux send-key ctrl+c` does NOT reach the REPL as a
	// working interrupt (verified against Claude Code v2.1.216); sending this raw
	// byte through the text `send` path does, and clears the input reliably.
	const CLEAR_PROMPT = "\x03";

	// Flags the members of a buried workspace that a search term actually hit; the
	// unmatched siblings get a blank column of the same width so titles stay aligned.
	const MATCH_MARK = '✱';

	/** ls/search marker for a session that carries a human NOTES.md. */
	const NOTE_MARK = '✎';

	// The bury-outcome a bury with no single note target reports. Every bury verb that
	// can produce one returns this shape so bin/graveyard can ask noteOffer() one
	// question regardless of which path ran; the two that structurally never produce one
	// (buryIdle's bulk sweep, buryIntoGroup's finish) stay void instead.
	const NO_NOTE_TARGET = ['note_target' => null];

	protected $cli;

	/**
	 * The multiplexer a CREATE lands in — resurrect's target, and the default drive
	 * target for anything not carrying a row of its own. Chosen at the entry seam
	 * (--transport, else the only reachable one, else cmux).
	 */
	protected Transport\SessionTransport $transport;

	/**
	 * Every transport graveyard can see, or null when there is only $transport.
	 *
	 * Discovery reads the UNION through this (liveSessions()), and a live row routes
	 * back to its own transport through it (transportForRow()). Null is the page
	 * server's shape and every test that constructs a Graveyard with one transport:
	 * behavior is then exactly single-transport, which is what keeps a cmux-only
	 * install's output byte-identical.
	 */
	protected ?Transport\TransportRegistry $registry;

	/** Claude/Codex on-disk artifacts + argv semantics. Transport-free by design. */
	protected Helpers\AgentArtifacts $artifacts;

	/**
	 * OS process/tty primitives, for the pid gates and teardown. Reached THROUGH
	 * $artifacts rather than newed here, so a test that hands artifacts a stubbed
	 * Proc gets that stub for the pid gates too.
	 */
	protected Helpers\Proc $proc;

	/** Memoised [session_id => agent] for liveness annotation; null until first resolved. */
	protected ?array $liveIdCache = null;

	/**
	 * Memoised caller identification from process ancestry. Null is a real answer here
	 * (an unidentifiable caller), so the flag carries "asked" separately — otherwise the
	 * `ps` walk would re-run on every self-guard of a verb that cannot be identified.
	 */
	protected ?string $callerAncestrySid = null;
	protected bool $callerAncestrySidResolved = false;

	/**
	 * Memoised codex rollout reader. Held rather than newed per call because its
	 * per-file parse cache lives on the instance, and one `search --full-text` or page
	 * render can ask about the same 60 MB rollout more than once.
	 */
	protected ?Helpers\CodexRollout $codexRollout = null;

	/** Local-model summarizer behind the page's summarize button; built on first use. */
	protected ?LocalLlmSummarizer $summarizer = null;

	public function setSummarizer(LocalLlmSummarizer $summarizer): void { $this->summarizer = $summarizer; }

	protected function summarizer(): LocalLlmSummarizer { return $this->summarizer ??= new LocalLlmSummarizer(); }

	/** Local-model reader of a candidate's last message (done/waiting/working); built on first use. */
	protected ?SessionStateClassifier $stateClassifier = null;

	public function setStateClassifier(SessionStateClassifier $classifier): void { $this->stateClassifier = $classifier; }

	protected function stateClassifier(): SessionStateClassifier { return $this->stateClassifier ??= new SessionStateClassifier(); }

	/** null = show classification progress only when stderr is a tty. */
	protected ?bool $verdictProgress = null;

	public function setVerdictProgress(?bool $enabled): void { $this->verdictProgress = $enabled; }

	public function __construct(
		$cli,
		Transport\SessionTransport $transport,
		?Helpers\AgentArtifacts $artifacts = null,
		?Transport\TransportRegistry $registry = null
	) {
		$this->cli       = $cli;
		$this->transport = $transport;
		$this->artifacts = $artifacts ?: new Helpers\AgentArtifacts($cli);
		$this->proc      = $this->artifacts->proc();
		$this->registry  = $registry;
	}

	public function storeRoot(): string {
		$env = getenv('GRAVEYARD_ROOT');
		return $env ?: $this->cli->convertPathToAbsolute('~/.claude-graveyard');
	}

	public function sessionDir(string $id): string { return $this->storeRoot() . "/sessions/{$id}"; }
	/**
	 * The archived transcript for a session, whichever renderer wrote it (dotfiles-36a).
	 *
	 * The extension follows the RENDERER, not the version: export-session.mjs emits
	 * markdown SOURCE (transcript.md — so `graveyard show` gets a markdown preview and the
	 * page can render it), while Claude Code's own /export emits already-rendered TUI text
	 * (transcript.txt — glyphs and hard wrapping that read correctly raw). The store is
	 * permanently mixed: every archive buried before the seam landed is TUI .txt and stays
	 * that way, so this is the resolver EVERY reader goes through — prefer .md, fall back
	 * to .txt. Writers use transcriptMdPath()/transcriptTxtPath() explicitly instead.
	 *
	 * With nothing archived it returns the legacy .txt name, so a missing-transcript error
	 * still reads the way it always did.
	 */
	public function transcriptPath(string $id): string {
		$md = $this->transcriptMdPath($id);
		return is_file($md) ? $md : $this->transcriptTxtPath($id);
	}

	/** Where exportTranscriptViaBin() writes: markdown source from export-session.mjs. */
	public function transcriptMdPath(string $id): string { return $this->sessionDir($id) . '/transcript.md'; }

	/**
	 * The archived transcript for a tombstone, RENDERING a codex rollout into one first if
	 * that is all there is. Returns the path either way; the caller's existing
	 * missing-transcript behaviour is preserved when there is nothing to render.
	 *
	 * This is what makes codex archives readable without teaching five readers a second
	 * format. `show`, `search --full-text`, the page modal, the copy-path button and
	 * resurrect-from-transcript all resolve ONE markdown archive; codex bury preserves a raw
	 * rollout, which none of them understand. Rendering it into the same markdown the Claude
	 * path writes means every one of them keeps its single input.
	 *
	 * Rendering LAZILY on read, not only at bury, is deliberate: it also heals sessions
	 * buried before this existed, so the store's already-buried codex tombstone gains a
	 * transcript on its next view with no `repair` pass.
	 *
	 * Never writes an empty archive, and never writes next to a surviving .txt — the
	 * resolver prefers .md, so adding one beside a legacy .txt would silently move every
	 * reader onto the new file (the same hazard dropSupersededArchive() exists for).
	 */
	public function ensureTranscript(array $t): string {
		$id = (string) ($t['session_id'] ?? '');
		if ($id === '' || $this->tombstoneAgent($t) !== 'codex') { return $this->transcriptPath($id); }

		$existing = $this->transcriptPath($id);
		if (is_file($existing)) { return $existing; }

		$rollout = $this->codexRolloutArchivePath($id);
		if (!is_file($rollout)) { return $existing; }

		// A rollout with no readable turns must not become a header-only archive. That is
		// the same rule exportTranscriptViaBin() enforces for Claude — an empty transcript
		// is a failure, not an archive — and it matters more here, because resurrect points
		// a fresh agent at this file and tells it to re-orient from it.
		if (!$this->codexRollout()->genuineTurns($rollout)) { return $existing; }

		$md = $this->codexRollout()->toMarkdownArchive($rollout, ['title' => $this->titleizeSummary($t)]);
		if (trim($md) === '') { return $existing; }

		$dest = $this->transcriptMdPath($id);
		$dir  = dirname($dest);
		if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { return $existing; }

		// Temp-then-rename, so a reader can never catch a half-written transcript and treat
		// it as the whole conversation.
		$tmp = $dir . '/.transcript.md.tmp';
		if (@file_put_contents($tmp, $md) === false) { @unlink($tmp); return $existing; }
		if (!@rename($tmp, $dest)) { @unlink($tmp); return $existing; }

		return $dest;
	}

	/**
	 * Where a buried codex session's rollout is archived.
	 *
	 * Codex is archived by COPYING its rollout, not by rendering it: there is no
	 * `/export` equivalent to type into the REPL, and the rollout is the complete
	 * record. Kept as raw .jsonl so nothing is lost now — rendering it as TUI-style
	 * text for ls/search/page needs its own reader (session_meta / turn_context /
	 * response_item envelopes, nothing like Claude's), tracked as dotfiles-6me.
	 */
	public function codexRolloutArchivePath(string $id): string { return $this->sessionDir($id) . '/rollout.jsonl'; }

	/** Where exportTranscriptViaRepl() writes: TUI-rendered text from Claude Code's /export. */
	public function transcriptTxtPath(string $id): string { return $this->sessionDir($id) . '/transcript.txt'; }
	public function metaPath(string $id): string { return $this->sessionDir($id) . '/meta.json'; }

	/**
	 * One buried session's stored tombstone, read from its own meta.json.
	 *
	 * For readers that need a single record WITHOUT the liveness annotation tombstones()
	 * adds — specifically the page server, which bin/graveyard runs as a store-only verb
	 * with no cmux ping, so anything that shells out to cmux to answer a page request turns
	 * "show me this transcript" into "is cmux up?". meta.json is a byte-identical copy of
	 * the index entry, written at bury.
	 */
	public function sessionMeta(string $id): ?array {
		if ($id === '') { return null; }

		// The index first — it is the record every other reader resolves against — then the
		// per-session copy, which survives an index that has not been written yet.
		foreach ($this->readIndex()['tombstones'] ?? [] as $t) {
			if (($t['session_id'] ?? '') === $id) { return $t; }
		}

		$path = $this->metaPath($id);
		if (!is_file($path)) { return null; }
		$meta = json_decode((string) @file_get_contents($path), true);
		return is_array($meta) ? $meta : null;
	}
	public function workspaceGroupDir(string $group): string { return $this->storeRoot() . "/workspaces/{$group}"; }
	public function manifestPath(string $group): string { return $this->workspaceGroupDir($group) . '/manifest.json'; }
	public function indexPath(): string { return $this->storeRoot() . '/index.json'; }
	public function pageFilePath(): string { return $this->storeRoot() . '/index.html'; }
	public function pageDataDir(): string { return $this->storeRoot() . '/page-data'; }
	public function transcriptJsPath(string $id): string { return $this->pageDataDir() . "/{$id}.js"; }

	// Human NOTES.md (graveyard note): free-form markdown context the human attaches to a
	// buried session/plot, rendered in the modal. It lives INSIDE the target's own dir, so
	// delete/purge (which rmrf that dir) carry it out with no extra cleanup — pinned by test.
	public function noteSessionPath(string $id): string { return $this->sessionDir($id) . '/NOTES.md'; }
	public function noteGroupPath(string $gid): string { return $this->workspaceGroupDir($gid) . '/NOTES.md'; }

	public function parseDuration(string $s): int {
		if (!preg_match('/^(\d+)([smhd]?)$/', trim($s), $m)) {
			throw new \InvalidArgumentException("Invalid duration: {$s}");
		}
		$n = (int) $m[1];
		switch ($m[2]) {
			case 'd': return $n * 86400;
			case 'h': return $n * 3600;
			case 'm': return $n * 60;
			default:  return $n; // 's' or bare
		}
	}

	public function readIndex(): array {
		$path = $this->indexPath();
		if (!file_exists($path)) {
			return ['version' => 1, 'tombstones' => []];
		}
		$data = json_decode((string) file_get_contents($path), true);
		return $data ?: ['version' => 1, 'tombstones' => []];
	}

	public function upsertIndex(array $entry): void {
		$this->mutateIndex(function (array &$idx) use ($entry): void {
			$idx['tombstones'] = array_values(array_filter(
				$idx['tombstones'],
				fn($t) => ($t['session_id'] ?? null) !== ($entry['session_id'] ?? null)
			));
			$idx['tombstones'][] = $entry;
		});
	}

	/** I/O. Serialize an index read-modify-write operation across graveyard processes. */
	public function mutateIndex(callable $mutation): mixed {
		$dir = dirname($this->indexPath());
		if (!is_dir($dir)) { mkdir($dir, 0755, true); }
		$lock = fopen($this->indexPath() . '.lock', 'c');
		if ($lock === false || !flock($lock, LOCK_EX)) { throw new \RuntimeException('Could not lock graveyard index.'); }
		try {
			$idx = $this->readIndex();
			$result = $mutation($idx);
			$this->writeIndex($idx);
			return $result;
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	/** I/O. Write the whole index atomically-ish (LOCK_EX). See dotfiles-8tp for full RMW locking. */
	public function writeIndex(array $idx): void {
		$dir = dirname($this->indexPath());
		if (!is_dir($dir)) { mkdir($dir, 0755, true); }
		file_put_contents($this->indexPath(), json_encode($idx, JSON_PRETTY_PRINT), LOCK_EX);
	}

	/**
	 * I/O. Stamp a custom display name on a buried session (exact session id).
	 * titleizeSummary and the fuzzy resolver both prefer it, so the page shows
	 * it and `resurrect <name>` finds it. Returns false if no such session.
	 */
	public function setSessionName(string $sessionId, string $name): bool {
		$name = trim($name);
		$idx  = $this->readIndex();
		$found = false;
		foreach ($idx['tombstones'] as &$t) {
			if (($t['session_id'] ?? null) === $sessionId) { $t['name'] = $name; $found = true; }
		}
		unset($t);
		if ($found) { $this->writeIndex($idx); }
		return $found;
	}

	/**
	 * I/O. Stamp a local-model description on a buried session (exact session id),
	 * with the model that wrote it. Returns false if no such session.
	 */
	public function setSessionDescription(string $sessionId, string $description, string $model): bool {
		$idx   = $this->readIndex();
		$found = false;
		foreach ($idx['tombstones'] as &$t) {
			if (($t['session_id'] ?? null) === $sessionId) {
				$t['description']       = trim($description);
				$t['description_model'] = $model;
				$t['described_at']      = gmdate('Y-m-d\TH:i:s\Z');
				$found = true;
			}
		}
		unset($t);
		if ($found) { $this->writeIndex($idx); }
		return $found;
	}

	/**
	 * I/O. Retitle a whole workspace group: every member tombstone's group_title
	 * plus the manifest's group_title (so ls/page/resurrect all agree). Returns
	 * the number of member tombstones retitled.
	 */
	public function setGroupName(string $groupId, string $name): int {
		$name = trim($name);
		$idx  = $this->readIndex();
		$n = 0;
		foreach ($idx['tombstones'] as &$t) {
			if (($t['group_id'] ?? null) === $groupId) { $t['group_title'] = $name; $n++; }
		}
		unset($t);
		if ($n > 0) { $this->writeIndex($idx); }
		$mp = $this->manifestPath($groupId);
		if (is_file($mp)) {
			$m = json_decode((string) @file_get_contents($mp), true);
			if (is_array($m)) { $m['group_title'] = $name; file_put_contents($mp, json_encode($m, JSON_PRETTY_PRINT), LOCK_EX); }
		}
		return $n;
	}

	/** Verb. Resolve a session (fuzzy) and give it a custom display name. */
	public function renameSession(string $ref, string $name): void {
		$name = trim($name);
		if ($name === '') { $this->cli->exitErr('Refusing to set an empty name.'); }
		$res = $this->resolveTombstoneFuzzy($ref);
		$t   = $res['match'];
		if (!$t) {
			if ($res['ambiguous']) { $this->cli->exitErr("'{$ref}' is ambiguous — narrow it or pass a full session-id."); }
			$this->cli->exitErr("No buried session matches '{$ref}'.");
		}
		$this->setSessionName((string) $t['session_id'], $name);
		$this->cli->successMsg('Renamed ' . substr((string) $t['session_id'], 0, 8) . " → \"{$name}\".");
	}

	/** Verb. Resolve a workspace group (by id prefix) and retitle the whole plot. */
	public function renameGroup(string $prefix, string $name): void {
		$name = trim($name);
		if ($name === '') { $this->cli->exitErr('Refusing to set an empty name.'); }
		$m = $this->resolveGroup($prefix);
		if (!$m) { $this->cli->exitErr("No single workspace group matches '{$prefix}'."); return; }
		$n = $this->setGroupName((string) $m['group_id'], $name);
		$this->cli->successMsg('Renamed workspace ' . substr((string) $m['group_id'], 0, 8)
			. " ({$n} session" . ($n === 1 ? '' : 's') . ") → \"{$name}\".");
	}

	/**
	 * Verb logic (testable half). Resolve a buried SESSION fuzzily, create its
	 * sessions/<id>/NOTES.md if absent — seeded with a single `# <title>` heading so a
	 * brand-new note isn't blank in the modal — and return the absolute path. Pure of
	 * editor/HTTP I/O: bin/graveyard owns the editor launch (the untestable seam),
	 * mirroring showTombstone. Ambiguous/no-match errors copy rename's block verbatim.
	 */
	public function ensureSessionNote(string $ref): string {
		$res = $this->resolveTombstoneFuzzy($ref);
		$t   = $res['match'];
		if (!$t) {
			if ($res['ambiguous']) { $this->cli->exitErr("'{$ref}' is ambiguous — narrow it or pass a full session-id."); }
			$this->cli->exitErr("No buried session matches '{$ref}'.");
		}
		return $this->ensureNoteFile($this->noteSessionPath((string) $t['session_id']), $this->titleizeSummary($t));
	}

	/**
	 * Verb logic (testable half). Same as ensureSessionNote for a whole PLOT: resolve the
	 * workspace group by id prefix, create workspaces/<gid>/NOTES.md if absent, return the
	 * path. Mirrors renameGroup's resolution + not-found error.
	 */
	public function ensureGroupNote(string $prefix): string {
		$m = $this->resolveGroup($prefix);
		if (!$m) { $this->cli->exitErr("No single workspace group matches '{$prefix}'."); }
		$gid   = (string) $m['group_id'];
		$title = trim((string) ($m['group_title'] ?? '')) ?: substr($gid, 0, 8);
		return $this->ensureNoteFile($this->noteGroupPath($gid), $title);
	}

	/**
	 * PURE. Decide whether a just-finished bury should offer to author its target's note,
	 * and with which noun — the post-bury half of the `note` verb (JT, 2026-09-09).
	 * Takes a bury verb's outcome (see NO_NOTE_TARGET) and returns
	 * ['kind' => 'session'|'group', 'ref' => <id>, 'noun' => 'session'|'plot'], or null
	 * for "don't ask". The caller then prompts and hands 'ref' to ensureSessionNote /
	 * ensureGroupNote, so a bury-time note is byte-for-byte the same note `graveyard
	 * note` writes.
	 *
	 * Three runs never get asked, and the skip lives HERE rather than at the prompt:
	 * $cli->confirm() answers YES under -y, so prompting first would launch an editor in
	 * the middle of automation; --silent/--porcelain output is meant to be parsed; and a
	 * prompt with no tty behind it blocks until the process is killed. None of those can
	 * hand-author a note anyway, and a bury must never end up blocked on an editor.
	 */
	public function noteOffer(?array $outcome): ?array {
		if ($this->cli->isAutoconfirm() || $this->cli->isSilent() || !$this->cli->isInteractive()) { return null; }

		$target = $outcome['note_target'] ?? null;
		if (!is_array($target)) { return null; }

		$kind = (string) ($target['kind'] ?? '');
		$ref  = (string) ($target['id'] ?? '');
		if ($ref === '' || !in_array($kind, ['session', 'group'], true)) { return null; }

		return ['kind' => $kind, 'ref' => $ref, 'noun' => $kind === 'group' ? 'plot' : 'session'];
	}

	/** I/O. Create the note's parent dir + a seeded NOTES.md if absent; return the path. */
	protected function ensureNoteFile(string $path, string $title): string {
		$dir = dirname($path);
		if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
		if (!is_file($path)) { @file_put_contents($path, '# ' . $title . "\n\n"); }
		return $path;
	}

	# =========================================================================
	# note rendering (design 2026-09-08): NOTES.md → HTML in the modal, via its
	# own page-data channel (window.GYN), parallel to the transcript's GYT.
	# =========================================================================

	/**
	 * PURE. Render a NOTES.md string to sanitized HTML with league/commonmark. The single
	 * place markdown becomes HTML for a note. Configured safe: raw HTML in the note is
	 * STRIPPED (html_input=>strip) — nothing the author typed as a tag survives — unsafe
	 * link schemes are dropped (allow_unsafe_links=>false), and the Autolink extension turns
	 * a bare Slack/issue URL into a real link. That server-side strip is precisely what lets
	 * the modal assign the result via innerHTML (the one place it does; see the sink comment
	 * in graveyard-page.html and TuiTranscript.php's note on why transcripts stay textContent).
	 */
	public function renderNoteHtml(string $md): string {
		$env = new \League\CommonMark\Environment\Environment([
			'html_input'         => 'strip',
			'allow_unsafe_links' => false,
		]);
		$env->addExtension(new \League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension());
		$env->addExtension(new \League\CommonMark\Extension\Autolink\AutolinkExtension());
		return (new \League\CommonMark\MarkdownConverter($env))->convert($md)->getContent();
	}

	/**
	 * I/O read-only. The note payload for one page-data key, or null when there is none
	 * (router → 404). The route key is a session_id for a stone and a group_id for a plot;
	 * both are UUIDs, indistinguishable by shape, so check the session path first, then the
	 * group path (a session dir and a workspace dir live under different roots and can never
	 * collide on the same UUID, so first-match is safe).
	 */
	public function renderNoteJs(string $key): ?string {
		if ($key === '') { return null; }
		$sp = $this->noteSessionPath($key);
		$gp = $this->noteGroupPath($key);
		$path = is_file($sp) ? $sp : (is_file($gp) ? $gp : null);
		if ($path === null) { return null; }
		return $this->pageNoteJs($key, $this->renderNoteHtml((string) file_get_contents($path)));
	}

	/**
	 * PURE. A rendered note as an injectable page-data JS file: assigns window.GYN[key].
	 * Same escaping the transcript payload uses — JSON_HEX_TAG so a note containing
	 * "</script>" can't break out of the block, INVALID_UTF8_SUBSTITUTE so mangled bytes
	 * don't fail the encode.
	 */
	public function pageNoteJs(string $key, string $html): string {
		return 'window.GYN=window.GYN||{};GYN['
			. json_encode($key)
			. ']='
			. json_encode($html, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
			. ';';
	}

	/** I/O. Recursively remove a directory (or a file). No-op if absent. */
	protected function rmrf(string $path): void {
		if (is_file($path) || is_link($path)) { @unlink($path); return; }
		if (!is_dir($path)) { return; }
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
		@rmdir($path);
	}

	/**
	 * I/O. PERMANENTLY remove one buried session: its index entry, its export
	 * dir (sessions/<id>/), and its page-data transcript (page-data/<id>.js).
	 * Returns which pieces were actually removed. Unknown id → harmless no-op.
	 */
	public function purgeSession(string $sessionId): array {
		$removed = ['session_id' => $sessionId, 'index' => false, 'dir' => false, 'js' => false];
		$idx    = $this->readIndex();
		$before = count($idx['tombstones'] ?? []);
		$idx['tombstones'] = array_values(array_filter(
			$idx['tombstones'] ?? [],
			fn($t) => ($t['session_id'] ?? null) !== $sessionId
		));
		if (count($idx['tombstones']) !== $before) { $this->writeIndex($idx); $removed['index'] = true; }

		$dir = $this->sessionDir($sessionId);
		if (is_dir($dir)) { $this->rmrf($dir); $removed['dir'] = true; }
		$js = $this->transcriptJsPath($sessionId);
		if (is_file($js)) { @unlink($js); $removed['js'] = true; }
		return $removed;
	}

	/**
	 * I/O. PERMANENTLY remove a whole workspace group: every member session
	 * (index + artifacts) and the group dir (workspaces/<gid>/, incl. manifest).
	 * Returns the count + session ids removed.
	 */
	public function purgeGroup(string $groupId): array {
		$members = array_values(array_filter(
			$this->readIndex()['tombstones'] ?? [],
			fn($t) => ($t['group_id'] ?? null) === $groupId
		));
		$sids = array_map(fn($t) => (string) $t['session_id'], $members);
		foreach ($sids as $sid) { $this->purgeSession($sid); }
		$wd = $this->workspaceGroupDir($groupId);
		if (is_dir($wd)) { $this->rmrf($wd); }
		return ['group_id' => $groupId, 'removed' => count($sids), 'sessions' => $sids];
	}

	/** Verb. Resolve a session (fuzzy), confirm unless -y, then permanently purge it. */
	public function deleteSession(string $ref, bool $autoconfirm = false): void {
		$res = $this->resolveTombstoneFuzzy($ref);
		$t   = $res['match'];
		if (!$t) {
			if ($res['ambiguous']) { $this->cli->exitErr("'{$ref}' is ambiguous — narrow it or pass a full session-id."); }
			$this->cli->exitErr("No buried session matches '{$ref}'.");
		}
		$sid   = (string) $t['session_id'];
		$title = $this->titleizeSummary($t);
		if (!$autoconfirm && !$this->cli->confirm("Permanently delete " . substr($sid, 0, 8) . " \"{$title}\"? This cannot be undone.")) {
			$this->cli->msg('Left undisturbed.', 'yellow');
			return;
		}
		$this->purgeSession($sid);
		$this->cli->successMsg('Deleted ' . substr($sid, 0, 8) . " \"{$title}\".");
	}

	/** Verb. Resolve a workspace group (by id prefix), confirm unless -y, then purge the whole plot. */
	public function deleteGroup(string $prefix, bool $autoconfirm = false): void {
		$m = $this->resolveGroup($prefix);
		if (!$m) { $this->cli->exitErr("No single workspace group matches '{$prefix}'."); return; }
		$gid   = (string) $m['group_id'];
		$title = trim((string) ($m['group_title'] ?? '')) ?: substr($gid, 0, 8);
		$count = 0;
		foreach ($this->readIndex()['tombstones'] ?? [] as $t) {
			if (($t['group_id'] ?? null) === $gid) { $count++; }
		}
		if (!$autoconfirm && !$this->cli->confirm("Permanently delete the whole \"{$title}\" plot ({$count} session" . ($count === 1 ? '' : 's') . ")? This cannot be undone.")) {
			$this->cli->msg('Left undisturbed.', 'yellow');
			return;
		}
		$res = $this->purgeGroup($gid);
		$this->cli->successMsg("Deleted the \"{$title}\" plot ({$res['removed']} session" . ($res['removed'] === 1 ? '' : 's') . ").");
	}

	public function buildTombstone(array $session, array $surface, string $summary, string $buriedAt, ?array $group = null): array {
		$sessionId = $session['session_id'];
		$cwd       = $session['cwd'] ?? '';
		$agent      = $session['agent'] ?? 'claude';
		$lastActive = null;
		$src = $agent === 'codex'
			? $this->artifacts->codexRolloutPathFor($sessionId)
			: $this->artifacts->jsonlPathFor($sessionId, $cwd);
		if ($src !== null && is_file($src)) {
			$lastActive = gmdate('Y-m-d\TH:i:s\Z', filemtime($src));
		}
		$tomb = [
			'session_id'      => $sessionId,
			'workspace_title' => $surface['workspace_title'] ?? '',
			'tab_title'       => $surface['tab_title'] ?? '',
			'cwd'             => $cwd,
			'model'           => $session['model'] ?? null,
			'skip_perms'      => (bool) ($session['skip_perms'] ?? false),
			'summary'         => $summary,
			'buried_at'       => $buriedAt,
			'last_active'     => $lastActive,
		];
		// Where this tab was buried FROM, so resurrect can put it back rather than
		// building a fresh workspace next to the one you are still sitting in. Only
		// written when known, so a tombstone never carries a home resurrect would aim
		// at and miss.
		if (!empty($session['home_workspace_id'])) {
			$tomb['home_workspace_id']  = $session['home_workspace_id'];
			$tomb['home_pane_id']       = $session['home_pane_id'] ?? null;
			$tomb['home_index_in_pane'] = $session['home_index_in_pane'] ?? null;
		}
		if (!empty($session['window_ref'])) { $tomb['window_ref'] = $session['window_ref']; }
		// Only a name the user pinned (dotfiles-76xl). tab_title above is whatever the tab
		// showed, usually the agent's own title, which comes back by itself on resume.
		if (!empty($session['pinned_title'])) { $tomb['pinned_title'] = (string) $session['pinned_title']; }

		// ADDITIVE schema (dotfiles-51b): only non-claude tombstones gain keys, so every
		// archive written before codex support — and every claude archive written after —
		// keeps exactly the shape it had. Readers dispatch via tombstoneAgent(), which
		// treats a missing kind as claude. agent_opts carries the sandbox/approval/effort
		// that `codex resume` will NOT rehydrate on its own (see Cmux::buildCodexResumeCommand).
		if ($agent !== 'claude') {
			$tomb['kind']       = $agent;
			$tomb['agent_opts'] = is_array($session['opts'] ?? null) ? $session['opts'] : [];
			if ($agent === 'codex' && $src !== null) {
				$home = $this->artifacts->codexHomeForRollout($src);
				if ($home !== null) { $tomb['codex_home'] = $home; }
			}

			// AN HONEST ARCHIVE (dotfiles-f1n). sandbox/approval only exist in the
			// rollout's turn_context records, and ~45% of real rollouts have none — every
			// Codex Desktop (source=vscode) session, permanently. Such a session used to
			// get null agent_opts and come back on whatever ~/.codex/config.toml defaults
			// to, with nothing recorded and nothing said. Stamp it instead, so the
			// tombstone says "unknown" rather than implying "nothing was set".
			//
			// Read from the rollout rather than trusting $session['opts'] to be empty:
			// what could not be preserved is a fact about the SOURCE, and the opts carry
			// has been dropped by plumbing before (see the round-trip regression test).
			// A missing/unreadable rollout counts as absent too — nothing was preserved
			// from it either way.
			if ($agent === 'codex' && !$this->artifacts->codexRolloutContext((string) $src)['has_turn_context']) {
				$tomb['agent_opts_unknown'] = true;
			}
		}

		// A second account's session (CLAUDE_CONFIG_DIR) must come back under that
		// account. Top-level and only when set, mirroring codex_home, so a default-home
		// claude tombstone keeps its shape.
		if ($agent === 'claude' && !empty($session['opts']['config_dir'])) {
			$tomb['claude_config_dir'] = (string) $session['opts']['config_dir'];
		}

		// Grouped (workspace) bury: stamp the shared group id + layout position so
		// ls/resurrect can operate on the workspace as a unit, while the member
		// tombstone stays self-sufficient for single-member resurrect.
		if ($group !== null) {
			$tomb['group_id']    = $group['group_id'] ?? null;
			$tomb['group_title'] = $group['group_title'] ?? null;
			$tomb['group_pos']   = $group['group_pos'] ?? null;
		}
		return $tomb;
	}

	/**
	 * PURE. Re-derive a tombstone's config (skip_perms, model) from a freshly-read
	 * JSONL meta (permission_mode + model). Returns [updatedTomb, changes] where
	 * changes maps field => [old, new]. Only NON-NULL jsonl values overwrite, so a
	 * jsonl that lacks a permission-mode/model entry never downgrades stored data —
	 * we correct false-negatives (skip_perms recorded false / model null because the
	 * jsonl was missing at burial), never clobber good values with defaults.
	 */
	public function reconcileTombstoneConfig(array $tomb, array $jsonlMeta): array {
		$changes = [];
		if (($jsonlMeta['permission_mode'] ?? null) !== null) {
			$new = $jsonlMeta['permission_mode'] === 'bypassPermissions';
			if ($new !== (bool) ($tomb['skip_perms'] ?? false)) {
				$changes['skip_perms'] = [(bool) ($tomb['skip_perms'] ?? false), $new];
				$tomb['skip_perms'] = $new;
			}
		}
		if (($jsonlMeta['model'] ?? null) !== null && $jsonlMeta['model'] !== ($tomb['model'] ?? null)) {
			$changes['model'] = [$tomb['model'] ?? null, $jsonlMeta['model']];
			$tomb['model'] = $jsonlMeta['model'];
		}
		return [$tomb, $changes];
	}

	/**
	 * Backfill stored config for already-buried sessions from their live JSONL, when
	 * it still exists. Sessions buried while the jsonl was missing/unreadable recorded
	 * defaults (skip_perms=false, model=null); this re-derives the truth wherever the
	 * jsonl survived. Syncs BOTH the index and the per-session meta.json. With
	 * $apply=false it only reports. Returns per-session rows:
	 * [ session_id, status(changed|ok|no-jsonl), changes ].
	 */
	public function repairBuriedConfigs(bool $apply): array {
		$idx    = $this->readIndex();
		$rows   = $idx['tombstones'] ?? [];
		$report = [];
		foreach ($rows as $i => $t) {
			$sid = $t['session_id'] ?? null;
			if (!$sid) { continue; }
			$jsonl = $this->artifacts->jsonlPathFor($sid, $t['cwd'] ?? '');
			if (!is_file($jsonl)) {
				$report[] = ['session_id' => $sid, 'status' => 'no-jsonl', 'changes' => []];
				continue;
			}
			$meta = $this->artifacts->readSessionJsonl($sid, $t['cwd'] ?? '');
			[$updated, $changes] = $this->reconcileTombstoneConfig($t, $meta);
			if ($changes) {
				$rows[$i] = $updated;
				if ($apply) {
					$mp = $this->metaPath($sid);
					if (is_file($mp)) {
						$m = json_decode((string) file_get_contents($mp), true) ?: [];
						foreach ($changes as $k => $pair) { $m[$k] = $pair[1]; }
						file_put_contents($mp, json_encode($m, JSON_PRETTY_PRINT));
					}
				}
			}
			$report[] = ['session_id' => $sid, 'status' => $changes ? 'changed' : 'ok', 'changes' => $changes];
		}
		if ($apply) {
			$idx['tombstones'] = $rows;
			$this->writeIndex($idx);
		}
		return $report;
	}

	/** I/O + output. Drive repairBuriedConfigs and print a human summary. */
	public function printRepair(bool $apply): void {
		$report  = $this->repairBuriedConfigs($apply);
		$changed = array_values(array_filter($report, fn($r) => $r['status'] === 'changed'));
		$noJsonl = array_values(array_filter($report, fn($r) => $r['status'] === 'no-jsonl'));

		if (!$changed) {
			$this->cli->msg('No config drift found in ' . count($report) . ' buried session(s).', 'green');
		} else {
			$this->cli->msg(($apply ? 'Corrected ' : 'Would correct ') . count($changed) . ' session(s):', 'yellow');
			foreach ($changed as $r) {
				$parts = [];
				foreach ($r['changes'] as $field => $pair) {
					$fmt = fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : ($v === null ? 'null' : (string) $v);
					$parts[] = sprintf('%s %s→%s', $field, $fmt($pair[0]), $fmt($pair[1]));
				}
				$this->cli->msg('  ' . substr($r['session_id'], 0, 8) . '  ' . implode(', ', $parts), 'cyan');
			}
		}
		if ($noJsonl) {
			$this->cli->msg(count($noJsonl) . ' session(s) skipped (no surviving JSONL — cannot re-derive).', 'yellow');
		}
		$orphans = $this->orphanedManifestGroups();
		if ($orphans) {
			$this->cli->msg(($apply ? 'Pruned ' : 'Would prune ') . count($orphans) . ' orphaned workspace manifest(s) (no tombstone references them):', 'yellow');
			foreach ($orphans as $gid) { $this->cli->msg('  ' . substr($gid, 0, 8), 'cyan'); }
			if ($apply) { $this->pruneOrphanedManifests(); }
		}

		if (!$apply && ($changed || $orphans)) {
			$this->cli->msg('Dry run — re-run with --apply to write these corrections.', 'blue');
		}
	}

	/**
	 * The surface/pane the caller occupies, asked of the REGISTRY rather than the
	 * primary transport.
	 *
	 * The primary is cmux-first, so asking it alone is dotfiles-8wh: an agent in a herdr
	 * pane got null and lost every self-guard at once. Registryless construction (the
	 * page server, and every test) asks its one transport, so single-transport behavior
	 * is exactly what it always was.
	 */
	public function selfSurfaceId(): ?string {
		return $this->registry ? $this->registry->selfSurfaceRef() : $this->transport->selfSurfaceRef();
	}

	/**
	 * The caller's own session, by two INDEPENDENT paths.
	 *
	 * They used to be one — a null surface handle short-circuited to a null session id
	 * — so a caller no multiplexer claimed had no protection at all rather than half of
	 * it (dotfiles-8wh). Now the surface match is tried first (one live read the caller
	 * has usually already paid for, and the answer cmux has always given), and the
	 * process ancestry answers on its own when it misses.
	 *
	 * Null when neither path lands. That is the deliberate floor: guessing here would
	 * filter SOMEBODY ELSE'S session out of bury's view, which hides a real session from
	 * the operator instead of merely failing to protect one.
	 */
	public function selfSessionId(): ?string {
		$surfaceId = $this->selfSurfaceId();
		if ($surfaceId) {
			foreach ($this->liveSessions() as $s) {
				if (($s['surface_id'] ?? null) === $surfaceId || ($s['surface_ref'] ?? null) === $surfaceId) {
					return $s['session_id'];
				}
			}
		}
		return $this->callerSessionIdFromAncestry();
	}

	/**
	 * The caller's session from its own process ancestry: nearest claude ancestor of
	 * getmypid(), then that pid's ~/.claude/sessions/<pid>.json.
	 *
	 * Claude Code writes that file under ANY multiplexer, which is what makes this path
	 * independent of every surface env var. Memoised because it is a process-lifetime
	 * fact behind a `ps -Ao` shell-out, and bury asks for the caller repeatedly.
	 *
	 * Codex callers get null: codex publishes no per-pid file, so identifying one means
	 * an lsof-per-pid sweep, and this guard must stay cheap enough to run on every verb.
	 * They keep the surface-handle guard, which is what they had before.
	 */
	protected function callerSessionIdFromAncestry(): ?string {
		if ($this->callerAncestrySidResolved) { return $this->callerAncestrySid; }
		$this->callerAncestrySidResolved = true;

		$proc = $this->proc->parseProcTable($this->proc->psProcTable());
		$pid  = $this->artifacts->ancestorClaudePid($proc, getmypid());
		$this->callerAncestrySid = $pid !== null ? $this->artifacts->claudeSessionIdForPid($pid) : null;

		return $this->callerAncestrySid;
	}

	public function resolveLiveBySessionId(string $sessionId): ?array {
		foreach ($this->liveSessions() as $s) {
			if ($s['session_id'] === $sessionId) { return $s; }
		}
		return null;
	}

	public function filterSelf(array $sessions, ?string $selfSurfaceId, ?string $selfSessionId): array {
		return array_values(array_filter($sessions, function ($s) use ($selfSurfaceId, $selfSessionId) {
			if ($selfSurfaceId && ($s['surface_ref'] ?? null) === $selfSurfaceId) { return false; }
			if ($selfSurfaceId && ($s['surface_id'] ?? null) === $selfSurfaceId) { return false; }
			if ($selfSessionId && ($s['session_id'] ?? null) === $selfSessionId) { return false; }
			return true;
		}));
	}

	/**
	 * PURE. Why a busy check refuses this session — or null when bury may proceed.
	 *
	 * 'active': the idle clock is inside the floor, or an active-turn marker is on
	 * screen. 'unreadable': $lastScreen is null, so the screen read FAILED and an
	 * active turn cannot be ruled out. No evidence has to read as busy, because bury
	 * types into a live REPL and then kills a process tree. Nothing else backstops it
	 * on two paths: a _probed row is gate-1 exempt (passesPreExportGate()) and carries
	 * an idle time that may be unknown, and the codex gate 1 is OS-exact and reads no
	 * screen at all.
	 *
	 * The two reasons stay apart because --force means something different in each:
	 * 'active' is a session to leave alone, 'unreadable' is a transport that answered
	 * nothing.
	 */
	public function busyReason(int $idleSeconds, int $idleFloor, ?string $lastScreen): ?string {
		if ($lastScreen === null) { return 'unreadable'; }
		if ($idleSeconds < $idleFloor) { return 'active'; }
		return preg_match(self::ACTIVE_TURN_RE, $lastScreen) ? 'active' : null;
	}

	/** PURE. What a busyReason() tells the operator: [the skip, the --force override]. */
	public function busyMessages(string $reason, string $title): array {
		if ($reason === 'unreadable') {
			return [
				"  Skipping {$title} — could not read its screen, so an active turn cannot be ruled out (use --force to override).",
				'  Could not read the session\'s screen but --force given; proceeding.',
			];
		}
		return [
			"  Skipping {$title} — session looks busy (use --force to override).",
			'  Session looks busy but --force given; proceeding.',
		];
	}

	public function isBusy(int $idleSeconds, int $idleFloor, ?string $lastScreen): bool {
		return $this->busyReason($idleSeconds, $idleFloor, $lastScreen) !== null;
	}

	/** null when the read FAILED, '' when the surface really is blank. @see SessionTransport::readScreen() */
	public function readLastScreen(string $surfaceRef, string $workspaceRef, int $lines = 6): ?string {
		return $this->transport->readScreen($surfaceRef, $workspaceRef, $lines);
	}

	/** @see Helpers\AgentArtifacts::codexLastActivity() — a rollout read, not a transport concern. */
	public function codexLastActivity(string $rolloutPath): ?int {
		return $this->artifacts->codexLastActivity($rolloutPath);
	}

	/**
	 * Every live agent session, from the transport, already normalized.
	 *
	 * The join that produces these rows (ps ancestry, CMUX_SURFACE_ID, the
	 * debug-terminals dump, the content probe) is transport-specific and lives in the
	 * implementation. Liveness is annotated in exactly ONE place — tombstones(), off
	 * this method — never at a call site.
	 */
	public function liveSessions(): array {
		$rows = $this->registry ? $this->registry->liveSessions() : $this->transport->liveSessions();
		foreach ($rows as $row) {
			if (($row['agent'] ?? '') === 'codex' && !empty($row['rollout_path'])) {
				$this->artifacts->registerCodexRollout($row['session_id'], $row['rollout_path']);
			}
		}
		return $rows;
	}

	/** Read-only, newline-safe names for shell completion; no candidate verdicts. */
	public function completionTargets(bool $workspaces = false): array {
		$rawNames = [];
		foreach ($this->searchTransports() as $transport) {
			$rawNames = array_merge($rawNames, $transport->completionNames($workspaces));
		}
		$names = [];
		foreach ($rawNames as $name) {
			if (trim($name) !== '' && !str_contains($name, "\n") && !str_contains($name, "\r")) {
				$names[] = $name;
			}
		}
		return array_values(array_unique($names));
	}

	/**
	 * The transport that HOSTS a live row, which is not always the primary one.
	 *
	 * Discovery is a union, so a row handed to bury may belong to either multiplexer —
	 * and its `surface_ref`/`workspace_ref` are only meaningful to the one that
	 * produced it. Driving the wrong transport with them does not fail cleanly: a
	 * matching ref there names a DIFFERENT pane, so `/export` would be typed into
	 * somebody else's REPL. That is why every row carries its transport, and why bury
	 * needs no flag.
	 *
	 * A row naming no transport predates the union (a fixture, or a caller that built
	 * the row itself) and belongs to the primary.
	 */
	protected function transportForRow(array $row): Transport\SessionTransport {
		if (!$this->registry || ($row['transport'] ?? '') === '') { return $this->transport; }
		return $this->registry->forRow($row);
	}

	/**
	 * Run $fn with the row's own transport bound as the drive target.
	 *
	 * Bury reaches the transport through a dozen small helpers that take refs rather
	 * than rows (sendExportCommand, readLastScreen, closeSurfaceOrWorkspace…). Binding
	 * once at the top of the bury of a single session routes all of them together,
	 * rather than threading a transport argument through every one and leaving the next
	 * helper to be the one that forgets.
	 */
	protected function driveRow(array $row, callable $fn) {
		return $this->driveVia($this->transportForRow($row), $fn);
	}

	/** @see driveRow() — same binding, for a target resolved by handle rather than by row. */
	protected function driveVia(Transport\SessionTransport $transport, callable $fn) {
		$previous        = $this->transport;
		$this->transport = $transport;
		try {
			return $fn();
		} finally {
			$this->transport = $previous;
		}
	}

	/**
	 * Where to look for a target named by a handle rather than carried on a row — a
	 * workspace title, a pane ref. Primary first, then the rest of the union.
	 *
	 * With one transport this is a one-element list, so every lookup below behaves
	 * exactly as it did before the union existed.
	 *
	 * @return list<Transport\SessionTransport>
	 */
	protected function searchTransports(): array {
		if (!$this->registry) { return [$this->transport]; }
		$out = [$this->transport];
		foreach ($this->registry->available() as $t) {
			if ($t !== $this->transport) { $out[] = $t; }
		}
		return $out;
	}

	/**
	 * Resolve a workspace name/ref against every transport, and say which one has it.
	 *
	 * A handle is only meaningful to its own transport, so the answer must name one:
	 * `['transport' => …, 'info' => resolveWorkspace()'s array]`, or null for no match.
	 * Two transports both matching a title is a genuine ambiguity — burying the wrong
	 * workspace closes real surfaces — so it is refused, not guessed. An ambiguity
	 * *within* one transport surfaces as its own RuntimeException, and is only
	 * re-thrown when nothing else matched: a clean hit elsewhere is the better answer.
	 */
	protected function resolveWorkspaceAcrossTransports(string $nameOrRef): ?array {
		$hits  = [];
		$error = null;
		foreach ($this->searchTransports() as $t) {
			try {
				$info = $t->resolveWorkspace($nameOrRef);
			} catch (\RuntimeException $e) {
				$error = $error ?: $e;
				continue;
			}
			if ($info) { $hits[] = ['transport' => $t, 'info' => $info]; }
		}

		if (count($hits) === 1) { return $hits[0]; }
		if (count($hits) > 1) {
			throw new \RuntimeException(sprintf(
				"Ambiguous workspace '%s' — matches under %s. Pass the %s ref instead.",
				$nameOrRef,
				implode(' and ', array_map(fn($h) => $h['transport']->name(), $hits)),
				$hits[0]['transport']->name()
			));
		}
		if ($error) { throw $error; }
		return null;
	}

	/** @see Helpers\AgentArtifacts::dedupBySessionId() — a row-shape helper every transport needs. */
	public function dedupBySessionId(array $rows): array {
		return $this->artifacts->dedupBySessionId($rows);
	}

	/**
	 * PURE. Pick a STABLE workspace group id so re-burying the same workspace keeps
	 * the same resurrect id (and overwrites its manifest in place instead of minting
	 * a fresh one + orphaning the old). Resurrect leaves tombstones in place and
	 * `claude --resume` keeps each session's id, so a resurrected member still carries
	 * its original group_id in its tombstone — we read it back rather than re-minting.
	 *
	 *   $memberSids   the classified members' session ids (this bury).
	 *   $sidToGroup   [session_id => group_id] from surviving tombstones.
	 *   $mintFresh    callable(): string — a new random id (uuidv4), used only when
	 *                 the members map to no single prior group.
	 *
	 * Distinct prior group_ids among the members decide it:
	 *   0 groups → brand-new workspace           → mint fresh.
	 *   1 group  → the common re-bury case        → reuse it (stable id).
	 *   >1 group → sessions from different plots merged into one workspace → treat as a
	 *              genuinely new workspace → mint fresh.
	 */
	public function stableGroupId(array $memberSids, array $sidToGroup, callable $mintFresh): string {
		$priorGroups = [];
		foreach ($memberSids as $sid) {
			$g = $sidToGroup[(string) $sid] ?? null;
			if ($g !== null && $g !== '') { $priorGroups[$g] = true; }
		}
		return count($priorGroups) === 1 ? (string) array_key_first($priorGroups) : $mintFresh();
	}

	/**
	 * PURE. The group_pos a group manifest already reserves for $sessionId, or null
	 * if that session is not one of the manifest's members. The layout slot (position,
	 * pane, geometry) is stamped for EVERY member at the workspace bury — including one
	 * whose own bury later failed — so finishing a half-bury just reuses this pos.
	 */
	public function reservedGroupPos(array $manifest, string $sessionId): ?int {
		foreach ($manifest['layout'] ?? [] as $e) {
			if (($e['claude_session_id'] ?? '') === $sessionId) {
				return isset($e['group_pos']) ? (int) $e['group_pos'] : null;
			}
		}
		return null;
	}

	/**
	 * PURE. The copy-paste command that finishes burying one still-alive session into
	 * its group after a partial workspace bury. Uses 8-char id prefixes (both resolve
	 * by prefix) so the printed line stays short and readable.
	 */
	public function finishBuryCommand(string $sessionId, string $groupId): string {
		return 'graveyard bury ' . substr($sessionId, 0, 8) . ' --group ' . substr($groupId, 0, 8);
	}

	/** Full group ids whose dir-name prefix-matches $ref and carry a manifest (exact match wins alone). */
	public function matchGroupIds(string $ref): array {
		$root = $this->storeRoot() . '/workspaces';
		if ($ref !== '' && is_file($root . '/' . $ref . '/manifest.json')) { return [$ref]; }
		$out = [];
		foreach (glob($root . '/*/manifest.json') ?: [] as $mf) {
			$gid = basename(dirname($mf));
			if ($ref !== '' && strpos($gid, $ref) === 0) { $out[] = $gid; }
		}
		return $out;
	}

	/**
	 * Whether the archived transcript already reflects all genuine activity, so
	 * bury can skip re-exporting. True iff a transcript exists on disk AND no real
	 * (non-synthetic) turn has landed since it was written — i.e. the newest genuine
	 * turn is older than the transcript's mtime. /export appends only synthetic
	 * command turns (ignored by lastRealActivity), so a repeat bury, or a bury right
	 * after a manual /export, costs no export round-trip. A stale skip is still
	 * backstopped by GATE 2, which re-checks recent turns against the kept transcript.
	 */
	public function transcriptUpToDate(string $sessionId, string $cwd): bool {
		$tp = $this->transcriptPath($sessionId);
		if (!is_file($tp)) { return false; }
		$lastReal = $this->artifacts->lastRealActivity($sessionId, $cwd);
		if ($lastReal === null) { return true; } // transcript exists, nothing genuine to capture
		clearstatcache(true, $tp);
		return $lastReal < filemtime($tp);
	}

	# =========================================================================
	# Codex bury/resurrect (dotfiles-nvf, schema per dotfiles-51b).
	#
	# Codex does not reuse Claude's gates — it gets stronger ones. Claude's GATE 1
	# scrapes the REPL statusline for a cwd because its session<->surface join is
	# heuristic; codex can be proved outright. The live codex on a surface is
	# identified by CMUX_SURFACE_ID (read from the process's own environment) and
	# its session id by the rollout it holds open — both from the OS, not the
	# screen. So GATE 1 becomes "the codex process on this surface IS this session",
	# and GATE 2 becomes an exact session_meta match on the archived copy instead of
	# fuzzy turn-text matching.
	# =========================================================================

	/** Archive a codex session by copying its rollout. False (never an empty archive) if unavailable. */
	public function archiveCodexRollout(array $sess): bool {
		$sid  = (string) $sess['session_id'];
		$live = $this->artifacts->codexRolloutPathFor($sid);
		if ($live === null || !is_file($live) || filesize($live) === 0) {
			return false;
		}

		$dest = $this->codexRolloutArchivePath($sid);
		$dir  = dirname($dest);
		if (!is_dir($dir)) { mkdir($dir, 0755, true); }

		// The live file of a resumed session is only its newest segment; the archive is
		// the whole history, or nothing.
		$history = $this->artifacts->codexRolloutHistory($live);
		if ($history === null || $history === '') { return false; }

		// Write to a temp name then rename, so a partially-written rollout can never be
		// mistaken for a complete archive by the gate that follows.
		$tmp = $dest . '.tmp';
		if (@file_put_contents($tmp, $history) !== strlen($history)) {
			@unlink($tmp);
			return false;
		}
		return @rename($tmp, $dest);
	}

	/**
	 * GATE 2 (codex): the archived rollout must BE this session's thread.
	 *
	 * Identity is the file's own session_meta — the LAST one — read via
	 * CodexRollout::selfMeta(), and compared on `id`. The two things that look like
	 * shortcuts here are both wrong:
	 *
	 * - `session_id` on the first record. That is what this gate shipped with, and it names
	 *   the ANCESTOR thread on anything forked or resumed. Codex writes a fresh rollout per
	 *   resume, so it refused every resumed session — bury → resurrect → bury could never
	 *   complete — and reported it as "the archive is not this session's".
	 * - any session_meta whose id matches. A subagent thread's rollout opens with a verbatim
	 *   copy of its PARENT's records, header included, so that would accept a child archived
	 *   under its parent's id. Only the file's own thread counts.
	 */
	public function codexArchiveBelongsToSession(string $path, string $sessionId): bool {
		$id = $this->codexRollout()->selfMeta($path)['id'];
		return $id !== null && $id === $sessionId;
	}

	/** Is the archived rollout at least as new as the live one? */
	public function codexArchiveUpToDate(string $sessionId): bool {
		$archived = $this->codexRolloutArchivePath($sessionId);
		if (!is_file($archived)) { return false; }
		$live = $this->artifacts->codexRolloutPathFor($sessionId);
		if ($live === null || !is_file($live)) { return true; } // nothing left to capture
		clearstatcache(true, $archived);
		clearstatcache(true, $live);
		return filemtime($live) <= filemtime($archived);
	}

	/**
	 * [ surface_ref => session_id ] for every live codex bound to a surface.
	 * Public so tests can substitute it without shelling out to cmux/lsof.
	 */
	public function liveCodexBySurfaceRef(): array {
		$bySurf = [];
		foreach ($this->transport->surfaces() as $s) {
			if (($s['agent'] ?? null) !== 'codex') { continue; }
			if (($s['surface_ref'] ?? '') !== '' && !empty($s['session_id'])) {
				$bySurf[$s['surface_ref']] = $s['session_id'];
			}
		}
		return $bySurf;
	}

	/** Surface refs hosting any Codex TUI, including zero-turn sessions with no rollout. */
	public function liveCodexSurfaceRefs(): array {
		$out = [];
		foreach ($this->transport->surfaces() as $s) {
			$ref = (string) ($s['surface_ref'] ?? '');
			if (($s['agent'] ?? null) === 'codex' && $ref !== '') { $out[$ref] = true; }
		}
		return $out;
	}

	/**
	 * GATE 1 (codex): re-derive, right now, which codex session occupies this surface
	 * and require it to be the one we're about to destroy. Replaces the statusline
	 * heuristic with OS-level proof; a surface hosting something else, or nothing,
	 * fails closed.
	 */
	public function codexSurfaceHostsSession(string $surfaceRef, string $sessionId): bool {
		return ($this->liveCodexBySurfaceRef()[$surfaceRef] ?? null) === $sessionId;
	}

	/** PURE. Which agent a tombstone describes. Archives written before codex support have no kind. */
	public function tombstoneAgent(array $tomb): string {
		return ($tomb['kind'] ?? '') === 'codex' ? 'codex' : 'claude';
	}

	/**
	 * PURE. The one line to say out loud when a codex tombstone cannot restore the
	 * session's sandbox/approval — null when it can, so callers just print what they
	 * get (dotfiles-f1n).
	 *
	 * Two ways in, because the flag is younger than the graveyard: buildTombstone
	 * stamps `agent_opts_unknown` from now on, and every Codex Desktop session buried
	 * BEFORE it existed is recognised by the consequence instead — empty
	 * sandbox+approval, which is exactly what makes `codex resume` fall through to
	 * config.toml. Claude never qualifies: `--resume` rehydrates its own permission
	 * mode, and skip_perms is recorded outright.
	 */
	public function agentOptsUnknownWarning(array $tomb): ?string {
		if ($this->tombstoneAgent($tomb) !== 'codex') { return null; }

		$opts     = is_array($tomb['agent_opts'] ?? null) ? $tomb['agent_opts'] : [];
		$nothing  = ($opts['sandbox'] ?? '') === '' && ($opts['approval'] ?? '') === '';
		if (empty($tomb['agent_opts_unknown']) && !$nothing) { return null; }

		return '  ⚠ sandbox/approval were NOT preserved for this codex session — its rollout '
			. 'recorded no turn_context, so it resumes under whatever ~/.codex/config.toml '
			. 'currently defaults to, not what it was running under.';
	}

	/**
	 * Bury a codex session. Mirrors buryOne's shape but with the codex gates, and
	 * kept as its own method so the Claude path stays byte-identical.
	 */
	protected function buryCodexOne(array $sess, bool $force, bool $autoConfirm, ?array $group = null, bool $deferClose = false): bool {
		$sid = (string) $sess['session_id'];
		$id  = substr($sid, 0, 8);

		// GATE 1 (codex): prove this surface really hosts this session.
		if (!$this->codexSurfaceHostsSession((string) $sess['surface_ref'], $sid)) {
			$this->cli->err("  Refusing to bury {$id} (gate 1): {$sess['surface_ref']} does not currently host this codex session — leaving it ALIVE.");
			return false;
		}

		// Busy check. Idle comes from the rollout's last record; the screen regex also
		// catches codex's "Esc to interrupt" working indicator.
		//
		// This is the ONLY gate on the codex path that looks at a screen — gate 1 above
		// is an OS-exact host check that reads none, and gate 2 compares archived files.
		// So an unreadable screen has nothing else standing behind it here, and
		// busyReason() refuses on it rather than falling back to the rollout's idle
		// clock alone: that clock is written by codex's own turn records, which stop
		// being a liveness signal the moment the rollout is the thing we cannot read.
		$screen = $this->readLastScreen((string) $sess['surface_ref'], (string) $sess['workspace_ref']);
		$busy   = $this->busyReason((int) $sess['idle_seconds'], self::IDLE_FLOOR_DEFAULT, $screen);
		if ($busy !== null) {
			[$skip, $override] = $this->busyMessages($busy, (string) $sess['tab_title']);
			if (!$force) {
				$this->cli->msg($skip, 'yellow');
				return false;
			}
			$this->cli->msg($override, 'yellow');
		}

		if ($this->codexArchiveUpToDate($sid)) {
			$this->cli->msg("  Rollout already archived for {$id} — skipping copy.", 'cyan');
		} else {
			$this->cli->msg("  Archiving rollout for {$id}…", 'cyan');
			if (!$this->archiveCodexRollout($sess)) {
				$this->cli->err('  Archive failed (no rollout copied) — leaving session ALIVE.');
				return false;
			}
		}

		// GATE 2 (codex): exact — the archived copy must be this session's rollout.
		if (!$this->codexArchiveBelongsToSession($this->codexRolloutArchivePath($sid), $sid)) {
			$this->cli->err("  Refusing to tear down {$id} (gate 2): archived rollout is not this session's — leaving it ALIVE (archive kept for inspection).");
			return false;
		}

		$summary = $this->deriveSummary($sess);
		$tomb = $this->buildTombstone($sess, [
			'workspace_title' => $sess['workspace_title'],
			'tab_title'       => $sess['tab_title'],
		], $summary, gmdate('Y-m-d\TH:i:s\Z'), $group);
		file_put_contents($this->metaPath($sid), json_encode($tomb, JSON_PRETTY_PRINT));
		$this->upsertIndex($tomb);
		// Render the transcript now so a just-buried codex session is immediately greppable
		// by `search --full-text` and openable by `show`. A render failure is NOT a bury
		// failure: the lossless rollout is already archived and gates 2/3 have passed, and
		// ensureTranscript() will retry on the next read anyway.
		try { $this->ensureTranscript($tomb); } catch (\Throwable) {
			$this->cli->msg('  Could not render the rollout as a transcript — the raw rollout is archived.', 'yellow');
		}
		$this->cli->successMsg($this->ellipsizeText('  Buried [codex]: ' . $this->cleanSummaryText($summary, getenv('HOME') ?: ''), $this->termWidth()));
		// Say it at burial too, not only at resurrect: this is the moment the archive's
		// limits are decided, and it is the last moment the live session could be asked.
		if ($warn = $this->agentOptsUnknownWarning($tomb)) { $this->cli->msg($warn, 'yellow'); }

		if (!$autoConfirm && !$this->cli->confirm('  Close the cmux tab and kill this session now?')) {
			$this->cli->msg('  Left the tab open; rollout is archived.', 'yellow');
			return true;
		}

		$ok = $deferClose ? $this->killMember($sess) : $this->teardown($sess);
		if ($ok) {
			$this->cli->msg('  Process terminated — RAM freed.', 'green');
		} else {
			$this->cli->err('  Archived, but could not terminate the live session automatically — kill it manually (rollout is safe).');
		}
		return true;
	}

	/**
	 * Archive the session's transcript. Prefers export-session.mjs (reads the session
	 * JSONL straight off disk: works on a dead session, ~100ms, appends nothing to the
	 * target, mutates nothing) and falls back to typing /export into the live REPL when
	 * that binary is absent — or present but broken, which must not cost graveyard a
	 * capability it had before this seam existed.
	 *
	 * Either way GATE 2 (bury, post-export) re-checks the written transcript against the
	 * session's recent genuine turns before anything destructive happens.
	 */
	public function exportTranscript(array $sess, int $timeoutSecs = 30): bool {
		$bin = $this->exportBinPath();
		if ($bin !== '') {
			if ($this->exportTranscriptViaBin($sess, $bin)) { return true; }
			$this->cli->msg('  export-session.mjs produced nothing — falling back to typing /export into the REPL.', 'yellow');
		}
		return $this->exportTranscriptViaRepl($sess, $timeoutSecs);
	}

	/**
	 * Resolved path to export-session.mjs, or '' when it is not usable here (caller
	 * falls back to the REPL). GRAVEYARD_EXPORT_BIN overrides ABSOLUTELY — a set-but-
	 * missing override resolves to '' rather than quietly running the machine's install,
	 * which is what makes both branches of exportTranscript() unit-testable (same seam
	 * shape as GODO_DIRMAP_BIN in src/Godo.php).
	 *
	 * Otherwise: the claude-plugins working checkout first (that is the copy JT edits and
	 * the one Claude Code loads from), then any marketplace-installed session-tools cache,
	 * newest version dir first. All $HOME-relative, so this resolves on Linux too.
	 */
	public function exportBinPath(): string {
		$env = getenv('GRAVEYARD_EXPORT_BIN');
		if ($env !== false && $env !== '') {
			// Escape hatch: GRAVEYARD_EXPORT_BIN=off pins bury back to Claude Code's own
			// /export renderer without a code change. The archive-fidelity gap that first
			// motivated it (dropped slash-command prompts and tool output, dotfiles-6bx) is
			// fixed upstream, so the remaining difference is FORM: the binary emits markdown
			// source (transcript.md), /export emits rendered TUI text (transcript.txt).
			// Checked before the filesystem so the token means "off" even if a file by that
			// name happens to exist.
			if (in_array(strtolower($env), ['off', '0', 'none', 'false', 'repl'], true)) { return ''; }
			return $this->usableExportBin($env) ? $env : '';
		}

		$home  = getenv('HOME') ?: '';
		$leaf  = '/scripts/export-session.mjs';
		$cands = [$home . '/Code/claude-plugins/plugins/session-tools' . $leaf];
		$cache = glob($home . '/.claude/plugins/cache/*/session-tools/*' . $leaf) ?: [];
		rsort($cache);

		foreach (array_merge($cands, $cache) as $cand) {
			if ($this->usableExportBin($cand)) { return $cand; }
		}
		return '';
	}

	protected function usableExportBin(string $path): bool {
		return $path !== '' && is_file($path) && is_executable($path);
	}

	/**
	 * PURE. The export-session.mjs invocation graveyard wants.
	 *
	 * `--format md` is the full-fidelity renderer: every turn, no window, no per-turn
	 * character cap. The digest formats window recent turns and clip turn text, and
	 * graveyard is writing a PERMANENT archive that GATE 2 then matches against the tail
	 * of the session's genuine turns — so no --window/--truncate/--max-chars/--fast here.
	 * `--no-beads` skips a `bd show` round-trip whose output the md renderer never emits.
	 * `--cwd` only disambiguates name lookups; the full session id resolves ahead of it.
	 */
	public function exportBinCommand(string $bin, string $sessionId, string $cwd): string {
		$cmd = escapeshellcmd($bin) . ' ' . escapeshellarg($sessionId) . ' --format md --no-beads';
		if ($cwd !== '') { $cmd .= ' --cwd ' . escapeshellarg($cwd); }
		return $cmd;
	}

	/**
	 * I/O. Render the transcript with export-session.mjs and land it atomically.
	 *
	 * A non-zero exit (no such session, ambiguous id, parse failure) or empty output is a
	 * FAILURE, not an empty archive: bury would otherwise tear a session down against a
	 * transcript with no turns in it.
	 */
	public function exportTranscriptViaBin(array $sess, string $bin): bool {
		$id  = (string) $sess['session_id'];
		$cwd = (string) ($sess['cwd'] ?? '');

		$out  = [];
		$code = 0;
		exec($this->exportBinCommand($bin, $id, $cwd) . ' 2>/dev/null', $out, $code);
		if ($code !== 0) { return false; }

		$text = trim(implode("\n", $out));
		if ($text === '') { return false; }

		$tmp = $this->transcriptTmpPath($sess);
		if (file_put_contents($tmp, $text . "\n") === false) { return false; }
		if (@rename($tmp, $this->transcriptMdPath($id))) {
			$this->dropSupersededArchive($this->transcriptTxtPath($id));
			return true;
		}
		@unlink($tmp);
		return false;
	}

	/**
	 * One archive per session, named for the renderer that wrote it. Called only AFTER the
	 * fresh export is safely in place, to remove the other renderer's file.
	 *
	 * Not housekeeping — correctness. transcriptPath() prefers .md, so an /export-rendered
	 * .txt landing next to a surviving .md would leave every reader (GATE 2 included) on
	 * the STALE file. Legacy archives are untouched: nothing re-exports them.
	 */
	protected function dropSupersededArchive(string $path): void {
		if (is_file($path)) { @unlink($path); }
	}

	/** The temp file an in-flight export writes before it is renamed into place. */
	protected function transcriptTmpPath(array $sess): string {
		$dir = $this->sessionDir((string) $sess['session_id']);
		if (!is_dir($dir)) { mkdir($dir, 0755, true); }
		$tmp = $dir . '/.transcript.' . ($sess['pid'] ?? getmypid()) . '.tmp';
		if (file_exists($tmp)) { @unlink($tmp); }
		return $tmp;
	}

	/**
	 * Legacy path: drive Claude Code's own /export by typing it into the live REPL and
	 * polling for the file to stop growing. Needs the session alive in a pane, appends a
	 * synthetic turn to it, and costs up to $timeoutSecs. Kept as the fallback for when
	 * export-session.mjs is unavailable.
	 */
	public function exportTranscriptViaRepl(array $sess, int $timeoutSecs = 30): bool {
		$id  = $sess['session_id'];
		$tmp = $this->transcriptTmpPath($sess);

		$this->sendExportCommand($sess, $tmp);

		$deadline = time() + $timeoutSecs;
		$lastSize = -1;
		while (time() < $deadline) {
			clearstatcache(true, $tmp);
			if (is_file($tmp)) {
				$size = filesize($tmp);
				if ($size > 0 && $size === $lastSize) {
					if (!@rename($tmp, $this->transcriptTxtPath($id))) { return false; }
					$this->dropSupersededArchive($this->transcriptMdPath($id));
					return true;
				}
				$lastSize = $size;
			}
			usleep(400000);
		}
		@unlink($tmp);
		return false;
	}

	/**
	 * Type "/export <tmp>" into the target REPL's prompt and submit it.
	 *
	 * Clears any half-typed text already in the prompt box FIRST. Without this a
	 * leftover fragment gets prepended — a stray "for t" turns "/export …" into
	 * "for t/export …", which Claude Code cannot parse, so the export silently
	 * never runs. The session is gate-1 + busy-checked idle before we reach here,
	 * so the clearing Ctrl-C only nukes the input buffer (it never interrupts a
	 * live turn). The clear rides the text `send` path, not send-key: `cmux
	 * send-key ctrl+c` does not reach Claude Code's REPL as a working interrupt.
	 *
	 * Inside a running Claude Code TUI a sent "\n" only inserts a newline in the
	 * prompt — it does not submit. So send the command text, then press Return as
	 * a real key event to submit it.
	 */
	public function sendExportCommand(array $sess, string $tmp): void {
		$this->transport->sendText($sess['surface_ref'], $sess['workspace_ref'], self::CLEAR_PROMPT);
		$this->transport->sendText($sess['surface_ref'], $sess['workspace_ref'], '/export ' . $tmp);
		$this->transport->sendKey($sess['surface_ref'], $sess['workspace_ref'], 'Return');
	}

	/**
	 * I/O. Ask a Claude REPL who it is by sending /status and reading the identity modal
	 * it prints ("Session ID: <uuid>" + "cwd: <path>"). Returns parseStatusProbe()'s
	 * result (['session_id'=>..,'cwd'=>..]) or null on timeout / no id.
	 *
	 * This is the last-resort bind for a surface the statusline content-probe cannot pin
	 * to a session (fresh/non-resumed sessions that cd'd: on-screen cwd drifted from the
	 * recorded launch cwd, and the drifted cwd collides with other sessions). /status
	 * bypasses both cwd-drift and tty-sharing — it prints the definitive identity.
	 *
	 * The prompt is cleared first (same reason as /export: a half-typed fragment would
	 * corrupt the command). /status opens a MODAL ("Esc to cancel"); we ALWAYS send Escape
	 * afterward — success or timeout — so the REPL is left clean for the /export that
	 * follows. Interactive + adds a turn, so it lives only in the bury path, never in the
	 * liveSessions()/ls hot path.
	 */
	public function probeSurfaceIdentity(string $surfaceRef, string $wsRef, int $timeoutSeconds = 6): ?array {
		$this->transport->sendText($surfaceRef, $wsRef, self::CLEAR_PROMPT);
		$this->transport->sendText($surfaceRef, $wsRef, '/status');
		$this->transport->sendKey($surfaceRef, $wsRef, 'Return');

		$found    = null;
		$deadline = time() + max(1, $timeoutSeconds);
		while (time() < $deadline) {
			usleep(400000); // 0.4s — let the modal render before reading
			// Poller: a failed read costs this iteration, not the probe.
			$probe = $this->parseStatusProbe($this->readLastScreen($surfaceRef, $wsRef, 40) ?? '');
			if ($probe) { $found = $probe; break; }
		}

		$this->transport->sendKey($surfaceRef, $wsRef, 'Escape'); // dismiss modal (always)
		return $found;
	}

	/**
	 * PURE: reduce a raw user-message body to a short human summary, or '' if the
	 * message is noise (empty, a tool/skill wrapper, a local-command dump).
	 *
	 * A slash-command invocation — which Claude Code records as
	 * "<command-message>..</command-message><command-name>/foo</command-name>"
	 * (optionally with <command-args>) — collapses to "/foo [args]" rather than
	 * leaking the raw tags into the tombstone summary.
	 */
	public function summarizeUserText(string $raw): string {
		$text = trim($raw);
		if ($text === '') { return ''; }

		// Slash-command invocation → "/command-name [args]".
		if (preg_match('#<command-name>\s*/?([^<]+?)\s*</command-name>#i', $text, $m)) {
			$cmd = '/' . trim($m[1]);
			if (preg_match('#<command-args>\s*(.*?)\s*</command-args>#is', $text, $a) && trim($a[1]) !== '') {
				$cmd .= ' ' . trim($a[1]);
			}
			return trim(mb_substr(preg_replace('/\s+/', ' ', $cmd), 0, 100));
		}

		// Machine-generated noise that isn't a human prompt — skip to the next entry.
		// Wrapper tags mirror Cmux::isSyntheticEntry (incl. <local-command-caveat>, the
		// one whose omission let a "Caveat: …" turn become a tombstone summary); the
		// plain-text prefixes catch the same content after tag-stripping.
		$noisePrefixes = [
			'<command-message>', '<command-args>', '<local-command-stdout>', '<local-command-caveat>',
			'Base directory for this skill:', 'Caveat: The messages below',
		];
		foreach ($noisePrefixes as $prefix) {
			if (stripos($text, $prefix) === 0) { return ''; }
		}

		// Strip any stray tags, collapse whitespace.
		$clean = trim(preg_replace('/\s+/', ' ', preg_replace('/<[^>]+>/', ' ', $text)));
		if ($clean === '') { return ''; }

		return mb_substr($clean, 0, 100);
	}

	/**
	 * PURE. Which agent a row belongs to, for rows of EITHER shape.
	 *
	 * A live session row carries `agent` while a tombstone carries `kind`, and code that
	 * reads both (deriveSummary, called at bury time with a live row and by repair with a
	 * tombstone) needs one answer. tombstoneAgent() stays the tombstone-only reader it was.
	 */
	public function rowAgent(array $row): string {
		if (($row['agent'] ?? '') === 'codex' || ($row['kind'] ?? '') === 'codex') { return 'codex'; }
		return 'claude';
	}

	/** The codex rollout reader, held so its per-file parse cache survives across views. */
	protected function codexRollout(): Helpers\CodexRollout {
		return $this->codexRollout ??= new Helpers\CodexRollout();
	}

	/**
	 * The best rollout to READ for a codex session: the live one if it still exists, else
	 * the archived copy, else ''.
	 *
	 * Live first because bury derives a summary while the session is still running, and the
	 * live file is the one with the newest turns in it. Archive second so everything keeps
	 * working after the session is gone — which is the whole point of archiving it.
	 */
	public function codexRolloutReadPath(string $sessionId): string {
		// Live-first is the CLI's answer, and only the CLI's: the page server is built with
		// Helpers\NullAgentArtifacts, whose codexRolloutPathFor() is null, so a request
		// handler always falls through to the archive even while the session is running
		// (dotfiles-dnc). NullCmux used to stub the artifact reads along with the cmux
		// ones; the transport seam split them, and the null reader is what puts that
		// guarantee back on a class instead of on a coincidence.
		$live = $this->artifacts->codexRolloutPathFor($sessionId);
		if ($live !== null && is_file($live)) {
			if (!$this->artifacts->codexRolloutIsPaginated($live)) { return $live; }
			// A resumed session's live file starts mid-conversation, so readers that want
			// the opening prompt or every turn get the joined history instead.
			$history = $this->artifacts->codexRolloutHistory($live);
			if ($history !== null) {
				$joined = sys_get_temp_dir() . "/graveyard-codex-history-{$sessionId}.jsonl";
				if (@file_put_contents($joined, $history) === strlen($history)) { return $joined; }
			}
			return $live;
		}
		$archived = $this->codexRolloutArchivePath($sessionId);
		return is_file($archived) ? $archived : '';
	}

	public function deriveSummary(array $sess): string {
		// Codex keeps its prompts in a rollout, not a Claude jsonl, so reading the jsonl
		// path found nothing and every codex headstone fell through to its tab title —
		// which is a DIRECTORY name. The live store's one codex tombstone reads
		// ".dotfiles" where its opening prompt was "/system-watchdog".
		//
		// The text is handed to summarizeUserText() unchanged rather than pre-cleaned: that
		// method is what turns a "<command-name>/foo</command-name>" wrapper into "/foo",
		// so a slash-command session names itself the same way for both agents.
		if ($this->rowAgent($sess) === 'codex') {
			$rollout = $this->codexRolloutReadPath((string) $sess['session_id']);
			if ($rollout !== '') {
				$summary = $this->summarizeUserText($this->codexRollout()->firstUserText($rollout));
				if ($summary !== '') { return $summary; }
			}
			return $this->summaryFallback($sess);
		}

		$jsonl = $this->artifacts->jsonlPathFor($sess['session_id'], $sess['cwd'] ?? '');
		if (is_file($jsonl)) {
			$fh = fopen($jsonl, 'r');
			while (($line = fgets($fh)) !== false) {
				$e = json_decode($line, true);
				if (($e['type'] ?? '') === 'user') {
					$content = $e['message']['content'] ?? '';
					if (is_array($content)) {
						$text = '';
						foreach ($content as $c) { if (($c['type'] ?? '') === 'text') { $text = $c['text']; break; } }
						$content = $text;
					}
					if (is_string($content)) {
						$summary = $this->summarizeUserText($content);
						if ($summary !== '') {
							fclose($fh);
							return $summary;
						}
					}
				}
			}
			fclose($fh);
		}
		return $this->summaryFallback($sess);
	}

	/** PURE. The last resort for a summary: the tab title, minus the REPL's status glyph. */
	protected function summaryFallback(array $sess): string {
		$title = $sess['tab_title'] ?? '';
		// strip Claude Code's leading status glyph
		return trim(preg_replace('/^[^\x00-\x7F]+\s*/u', '', $title)) ?: '(no summary)';
	}


	/**
	 * PURE. Parse the identity block a Claude REPL prints in response to /status
	 * ("Session ID:  <uuid>" + "cwd:  <path>"). Returns ['session_id'=>.., 'cwd'=>..]
	 * when a session id is found (cwd is '' if its line is absent), or [] when no
	 * session id is present (the probe is useless without it). The cwd MAY CONTAIN
	 * SPACES, so capture the whole field to end of line — same rule as
	 * extractStatuslineCwd(). This bypasses the cwd-drift / tty-sharing that make a
	 * fresh (non-resumed) session's surface unbindable by the statusline content-probe.
	 */
	public function parseStatusProbe(string $screen): array {
		if (!preg_match('/Session ID:\s*([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $screen, $m)) {
			return [];
		}
		$cwd = '';
		if (preg_match('/\bcwd:\s*(.+)/i', $screen, $c)) {
			$cwd = trim($c[1]);
		}
		return ['session_id' => strtolower($m[1]), 'cwd' => $cwd];
	}

	/**
	 * PURE. Build a targetable liveSessions()-shaped row for a Claude surface bound via
	 * the /status probe (parseStatusProbe), so classifyWorkspaceLayout treats it as a
	 * member and buryOne can act on it. Returns null when the probe carried no session id
	 * or the id is not tracked by any live pid file (nothing to bury).
	 *
	 * $liveRows is liveSessions() output; the probed session is always in it (a fresh or
	 * cwd-drifted session IS reported, just as targetable=false — which is what made us
	 * probe), and $surface is that surface's transport row. The row's cwd is
	 * the session file's LAUNCH cwd — NOT the probe's current cwd — because every
	 * JSONL-based step downstream (gate 2 needles, deriveSummary, last_active, and
	 * resurrect's `claude --resume`) resolves ~/.claude/projects/<encoded-cwd>/<sid>.jsonl
	 * by the launch cwd; the drifted current cwd points at the wrong project dir. The
	 * mismatch the probe defeats (statusline shows current cwd) is instead handled by
	 * passesPreExportGate(), which bypasses gate 1 for _probed rows.
	 *
	 * Idle comes from that same live row unless a caller names one, and NOT from
	 * PHP_INT_MAX. That is this codebase's "idle is unmeasurable" sentinel, which the
	 * views meeting it SKIP (buryIdle, candidates) — but a busy check does not skip, it
	 * COMPARES, and PHP_INT_MAX compares as infinitely idle, the strongest possible
	 * not-busy vote, on the one row shape gate 1 does not backstop. $meta is this very
	 * session's live row, so its idle is measured from this session's own JSONL; the
	 * sentinel survives only where that row's idle is itself unmeasurable, and there it
	 * still means unknown.
	 *
	 * The pid comes from the session file that records this session id, so killMember's
	 * gate 3 (claudeSessionIdForPid === target) still holds. Marked _probed so
	 * buryWorkspace's member loop uses this row directly instead of re-resolving via
	 * liveSessions() (which cannot bind a fresh/drifted session — the whole reason we
	 * probed).
	 */
	public function synthesizeProbedRow(string $ref, string $wsRef, array $probe, array $liveRows, array $surface, ?int $idleSeconds = null): ?array {
		$sid = $probe['session_id'] ?? '';
		if ($sid === '') { return null; }

		$meta = null;
		foreach ($liveRows as $r) {
			if (($r['session_id'] ?? '') === $sid) { $meta = $r; break; }
		}
		if ($meta === null) { return null; }

		$cwd = (string) ($meta['cwd'] ?? '');

		return [
			'session_id'      => $sid,
			'cwd'             => $cwd,
			'model'           => $meta['model'] ?? null,
			'skip_perms'      => $meta['skip_perms'] ?? null,
			'pid'             => isset($meta['pid']) ? (int) $meta['pid'] : null,
			'tty'             => '',
			'surface_ref'     => $ref,
			'surface_id'      => $surface['surface_id'] ?? $ref,
			'workspace_ref'   => $wsRef,
			'workspace_title' => $surface['workspace_title'] ?? '',
			'tab_title'       => $surface['title'] ?? '',
			'pinned_title'    => $surface['pinned_title'] ?? null,
			'idle_seconds'    => $idleSeconds ?? (int) ($meta['idle_seconds'] ?? PHP_INT_MAX),
			'targetable'      => true,
			'reason'          => 'bound via /status probe',
			'_probed'         => true,
		];
	}



	/**
	 * PURE. GATE 1 decision for buryOne: may we type /export into this surface? For a
	 * normal row this is the statusline-cwd heuristic (statuslineMatchesSession). A
	 * _probed row is exempt: the /status probe already read the surface's own Session ID
	 * back, which is a STRONGER surface↔session proof than matching an abbreviated,
	 * cwd-drifting statusline — and the row deliberately carries the launch cwd (for JSONL
	 * resolution), which would fail the heuristic against the drifted on-screen cwd.
	 */
	public function passesPreExportGate(array $sess, string $screen): bool {
		if (!empty($sess['_probed'])) { return true; }
		$identity = $this->statuslineIdentity($screen, (string) ($sess['session_id'] ?? ''));
		if ($identity !== null) { return $identity; }
		return $this->statuslineMatchesSession($screen, (string) ($sess['cwd'] ?? ''));
	}

	/**
	 * PURE. Pick the row buryWorkspace's member loop should actually bury. A _probed
	 * member MUST use its synthesized (targetable) row: re-resolving via liveSessions()
	 * returns at best the untargetable row that triggered the probe (a fresh/drifted
	 * session IS present in liveSessions(), just as targetable=false / "no resume-script
	 * ancestor"), which buryOne's gate 0 would reject. A normal member uses the freshly
	 * re-resolved row ($resolved), which may be null if the session vanished after classify.
	 */
	public function memberRowToBury(array $member, ?array $resolved): ?array {
		return !empty($member['_probed']) ? $member : $resolved;
	}


	/**
	 * PURE. GATE 2 predicate: does an exported transcript belong to the target? Assert
	 * the session's first meaningful prompt appears in the rendered transcript text
	 * (whitespace-insensitive). Empty needle → cannot assert → do not block.
	 *
	 * Needles come from genuineTurns(), which reads the raw JSONL and keeps inline
	 * markdown (**bold**, `code`, _em_). Claude Code's /export STRIPS those markers
	 * from the rendered transcript, so a literal substring test false-negatives on
	 * any turn that leads with formatting. Normalize markdown on both sides at compare
	 * time only — genuineTurns()/peek/tombstone output stay untouched.
	 */
	public function transcriptMatchesSession(string $transcriptText, string $firstPrompt): bool {
		$demark = fn(string $s): string => preg_replace('/[`*_]/', '', preg_replace('/\s+/', ' ', $s));
		$needle = trim($demark(mb_substr($firstPrompt, 0, 60)));
		if ($needle === '') { return true; }
		return mb_strpos($demark($transcriptText), $needle) !== false;
	}

	public function teardown(array $sess): bool {
		$killed = $this->killMember($sess);
		if ($killed) { $this->closeSurfaceOrWorkspace($sess); }
		return $killed;
	}

	/**
	 * GATE 3 + kill. Only kill a pid whose ~/.claude/sessions/<pid>.json sessionId
	 * equals the target. Never kill by surface/tty membership — recycled ttys mean a
	 * tty can host a different live session. Last-line defense that makes a wrong join
	 * non-destructive. Returns true iff the verified claude pid (and descendants) died.
	 */
	protected function killMember(array $sess): bool {
		$target = $sess['session_id'] ?? '';
		$pid    = (int) ($sess['pid'] ?? 0);
		if ($pid <= 0) {
			$this->cli->err('  Teardown aborted: no resolved pid for this session — leaving it ALIVE.');
			return false;
		}
		// GATE 3: the pid must still map to the target session. Claude publishes that in
		// ~/.claude/sessions/<pid>.json; a codex process instead holds its rollout open,
		// whose filename carries the session id — plus one per subagent thread it spawned,
		// so the pid's OWN thread has to be picked out (codexSessionIdForPid). Reading
		// "the first open rollout" aborted teardown of healthy sessions with
		// "pid N maps to session <a subagent>".
		$pidSid = ($sess['agent'] ?? 'claude') === 'codex'
			? $this->artifacts->codexSessionIdForPid($pid)
			: $this->artifacts->claudeSessionIdForPid($pid);
		if ($pidSid !== $target) {
			$this->cli->err("  Teardown aborted (gate 3): pid {$pid} maps to session " . substr((string) $pidSid, 0, 8) . ", not target " . substr($target, 0, 8) . " — leaving it ALIVE.");
			return false;
		}
		return $this->killPidTree($pid);
	}

	/** Close a single member's surface, or the workspace if it's the last surface. */
	protected function closeSurfaceOrWorkspace(array $sess): void {
		$wsRef = $sess['workspace_ref'] ?? '';
		$count = $wsRef ? $this->transport->workspaceSurfaceCount($wsRef) : 0;
		$res = ($count <= 1)
			? $this->transport->closeWorkspace($wsRef)
			: $this->transport->closeSurface((string) $sess['surface_ref']);
		if (($res['exitCode'] ?? 1) !== 0) {
			$this->cli->msg('  (Process terminated, but the now-empty cmux tab lingered — close it manually.)', 'yellow');
		}
	}

	/** Close an entire workspace (and every remaining surface in it). */
	protected function closeWorkspace(string $wsRef): bool {
		if ($wsRef === '') { return false; }
		$res = $this->transport->closeWorkspace($wsRef);
		return ($res['exitCode'] ?? 1) === 0;
	}

	/** Kill $pid and its descendants (SIGTERM, then SIGKILL survivors). True if $pid is dead after. */
	protected function killPidTree(int $pid): bool {
		if ($pid <= 0) { return false; }
		$proc = $this->proc->parseProcTable($this->proc->psProcTable());
		$pids = $this->proc->descendantPids($proc, $pid); // $pid + subagents
		$this->signalPids($pids, defined('SIGTERM') ? SIGTERM : 15);
		$deadline = time() + 3;
		while (time() < $deadline && $this->proc->pidIsAlive($pid)) { usleep(200000); }
		if ($this->proc->pidIsAlive($pid)) {
			$proc = $this->proc->parseProcTable($this->proc->psProcTable());
			$this->signalPids($this->proc->descendantPids($proc, $pid), 9);
		}
		return !$this->proc->pidIsAlive($pid);
	}

	protected function signalPids(array $pids, int $signal): void {
		foreach ($pids as $pid) {
			if (function_exists('posix_kill')) { posix_kill((int) $pid, $signal); }
			else { $this->cli->runCommand('kill -' . $signal . ' ' . (int) $pid); }
		}
	}

	/**
	 * Bury one live session, driving the transport that reported it.
	 *
	 * The routing lives here rather than inside the gates because everything below
	 * this point — the screen reads, the /export, the teardown — has to reach the SAME
	 * multiplexer, and a row's refs mean nothing to any other one.
	 */
	public function buryOne(array $sess, bool $force, bool $autoConfirm, ?array $group = null, bool $deferClose = false): bool {
		return $this->driveRow($sess, fn() => $this->buryOneVia($sess, $force, $autoConfirm, $group, $deferClose));
	}

	protected function buryOneVia(array $sess, bool $force, bool $autoConfirm, ?array $group = null, bool $deferClose = false): bool {
		$id      = substr((string) $sess['session_id'], 0, 8);
		$idFloor = self::IDLE_FLOOR_DEFAULT;

		// GATE 0a: the agent must be one we have gates for. Claude and codex each have
		// their own set — the gates below are Claude-shaped (GATE 1 matches the Claude
		// REPL statusline cwd, the busy check greps a Claude active-turn spinner, the
		// /status probe reads a Claude Session ID off the screen), and running any other
		// agent through them would sail past the very checks that exist to stop us
		// destroying the wrong session, then kill a process tree and close a surface.
		// Ahead of everything else so a refusal reads no screen and never types into a
		// surface.
		$agent = $sess['agent'] ?? 'claude';
		if ($agent !== 'claude' && $agent !== 'codex') {
			$this->cli->err("  Refusing to bury {$id}: unknown agent '{$agent}' — no gates exist for it. Close it by hand, or leave it running.");
			return false;
		}

		// Refuse sessions the join could not bind to a single surface with confidence.
		// --force does NOT override this: an unresolved surface_ref means we don't know
		// which tab we'd act on, and guessing risks clobbering a different live session.
		if (!($sess['targetable'] ?? false)) {
			$this->cli->err("  Refusing to bury {$id}: untargetable — " . ($sess['reason'] ?: 'ambiguous session↔surface mapping') . '. Resolve it first.');
			return false;
		}

		// Codex has its own gates (stronger than the statusline heuristic below) and its
		// own archiving (a rollout copy, not /export typed into a REPL). Split here so
		// the Claude path stays exactly as it was.
		if ($agent === 'codex') {
			return $this->buryCodexOne($sess, $force, $autoConfirm, $group, $deferClose);
		}

		$screen = $this->readLastScreen($sess['surface_ref'], $sess['workspace_ref'], self::STATUSLINE_TAIL_LINES);

		// GATE 1 (pre-export): the resolved surface must actually be showing THIS
		// session's idle Claude REPL. A statusline cwd mismatch means the join pointed
		// at the wrong tab; abort before typing /export into someone else's session.
		// A /status-probed row is exempt — the probe already read this surface's Session
		// ID back, a stronger proof than the drift-prone statusline heuristic.
		// A failed read ('' here, null in $screen) reads to gate 1 as "no statusline",
		// which is what already made it refuse. The busy check below keeps the null so
		// it can tell an unreadable surface from a quiet one.
		if (!$this->passesPreExportGate($sess, $screen ?? '')) {
			$onscreenIds = $this->statuslineSessionIds($screen ?? '');
			$onscreen    = $this->extractStatuslineCwd($screen ?? '');
			$this->cli->err("  Refusing to bury {$id} (gate 1): resolved surface shows "
				. ($onscreenIds ? "session " . implode(', ', array_map(fn($i) => substr($i, 0, 8), $onscreenIds))
					: ($onscreen !== null ? "cwd '{$onscreen}'" : 'neither its session id nor a Claude REPL statusline cwd'))
				. ", not session {$id} / cwd '{$sess['cwd']}' — leaving it ALIVE.");
			return false;
		}

		$busy = $this->busyReason((int) $sess['idle_seconds'], $idFloor, $screen);
		if ($busy !== null) {
			[$skip, $override] = $this->busyMessages($busy, (string) $sess['tab_title']);
			if (!$force) {
				$this->cli->msg($skip, 'yellow');
				return false;
			}
			$this->cli->msg($override, 'yellow');
		}

		if ($this->transcriptUpToDate((string) $sess['session_id'], (string) ($sess['cwd'] ?? ''))) {
			$this->cli->msg("  Transcript already current for {$id} — skipping export.", 'cyan');
		} else {
			$this->cli->msg("  Exporting transcript for {$id}…", 'cyan');
			if (!$this->exportTranscript($sess)) {
				$this->cli->err("  Export failed (no transcript written) — leaving session ALIVE.");
				return false;
			}
		}

		// GATE 2 (post-export, pre-teardown): confirm the exported transcript actually
		// belongs to the target before anything destructive. Match on the session's
		// RECENT genuine turns (tag-stripped) rather than its first turn: /export renders
		// only the post-compaction / current-bridge conversation, and opening turns are
		// often machine caveats or skill preambles absent from the export — so the tail is
		// the reliable anchor. The transcript is already safe on disk, so a mismatch aborts
		// teardown (session left ALIVE).
		$exported = (string) @file_get_contents($this->transcriptPath($sess['session_id']));
		$needles  = $this->recentTurnNeedles((string) $sess['session_id'], (string) $sess['cwd']);
		if (!$this->transcriptBelongsToSession($exported, $needles)) {
			$this->cli->err("  Refusing to tear down {$id} (gate 2): exported transcript does not match this session's recent turns — leaving it ALIVE (transcript kept for inspection).");
			return false;
		}

		$summary = $this->deriveSummary($sess);
		$tomb = $this->buildTombstone($sess, [
			'workspace_title' => $sess['workspace_title'],
			'tab_title'       => $sess['tab_title'],
		], $summary, gmdate('Y-m-d\TH:i:s\Z'), $group);
		file_put_contents($this->metaPath($sess['session_id']), json_encode($tomb, JSON_PRETTY_PRINT));
		$this->upsertIndex($tomb);
		$this->cli->successMsg($this->ellipsizeText("  Buried: " . $this->cleanSummaryText($summary, getenv('HOME') ?: ''), $this->termWidth()));

		if (!$autoConfirm && !$this->cli->confirm("  Close the cmux tab and kill this session now?")) {
			$this->cli->msg('  Left the tab open; transcript is archived.', 'yellow');
			return true;
		}

		// In a grouped workspace bury we kill each member here but defer closing to a
		// single workspace-level close (which also sweeps the non-claude surfaces).
		if ($deferClose) {
			if ($this->killMember($sess)) {
				$this->cli->msg('  Process terminated — RAM freed.', 'green');
			} else {
				$this->cli->err('  Archived, but could not terminate the live session automatically — kill it manually (transcript is safe).');
			}
			return true;
		}

		if ($this->teardown($sess)) {
			$this->cli->msg('  Process terminated — RAM freed.', 'green');
		} else {
			$this->cli->err('  Archived, but could not terminate the live session automatically — kill it manually (transcript is safe).');
		}
		return true;
	}

	// =========================================================================
	// Workspace-level (grouped) bury  (dotfiles-c8a)
	// =========================================================================

	/**
	 * PURE. Classify a workspace's surfaces into a layout + member lists.
	 *
	 * Inputs (all injectable for testing):
	 *   $surfaces      the transport's surfaces() rows for this scope (a whole workspace,
	 *                  or one pane), in layout order — group_pos is that order.
	 *   $liveByRef     [surface_ref => liveSessions row] for TARGETABLE claude rows
	 *   $isClaudeByRef [surface_ref => bool]  content-probe result (has a Claude REPL
	 *                  statusline). A shell has no statusline. Reliable for fresh+resumed.
	 *   $isCodexByRef  [surface_ref => bool]  a live codex is bound to this surface (from
	 *                  liveCodexBySurfaceRef(), targetable or not). Codex runs in a plain
	 *                  'terminal' with no Claude statusline, so without this signal it
	 *                  looks like a shell and a workspace bury CLOSES it unarchived
	 *                  (dotfiles-5p5, data loss).
	 *   $cwdByRef      [surface_ref => cwd] cwd probes for plain terminal surfaces.
	 *   $unboundByRef  [surface_ref => liveSessions row] for non-targetable join rows.
	 *
	 * Returns:
	 *   'layout'      ordered list of surface entries with position + type + title +
	 *                 cwd/url + claude_session_id (for members) — the manifest body.
	 *   'members'     targetable agent liveSessions rows (claude OR codex) to bury, with
	 *                 group_pos set. buryOne() dispatches each to its agent's bury path.
	 *   'untargetable' agent surfaces detected but not bound to a targetable row
	 *                 (fresh/ambiguous) — presence forces abort unless --force. Each
	 *                 carries its 'agent' so the abort report can explain it correctly.
	 */
	public function classifyWorkspaceLayout(array $surfaces, array $liveByRef, array $isClaudeByRef, array $isCodexByRef = [], array $cwdByRef = [], array $unboundByRef = []): array {
		$layout = [];
		$members = [];
		$untargetable = [];
		$pos = 0;

		foreach ($surfaces as $surf) {
			$ref  = $surf['surface_ref'] ?? '';
			$type = $surf['type'] ?? 'terminal';
			$row  = $liveByRef[$ref] ?? null;
			$unboundRow = $unboundByRef[$ref] ?? null;
			$isClaude = $isClaudeByRef[$ref] ?? false;

			$entry = [
				'group_pos'    => $pos,
				'pane_index'   => $surf['pane_index'] ?? 0,
				'index_in_pane'=> $surf['position'] ?? 0,
				'ref'          => $ref,
				'type'         => $type,
				'title'        => $surf['title'] ?? '',
				'url'          => $surf['url'] ?? null,
				'cwd'          => $row['cwd'] ?? $cwdByRef[$ref] ?? null,
				'kind'         => 'shell',
				'claude_session_id' => null,
				// Whether this was the tab showing in its pane, so resurrect can bring
				// the same one back to the front instead of whichever it created last.
				'selected_in_pane' => (bool) ($surf['selected_in_pane'] ?? false),
			];

			// A non-terminal, non-browser surface is a cmux-native agent session
			// (e.g. type "agentSession", the React Claude UI). It has no tty for the
			// join/statusline machinery, so it can never be a bound member — but it
			// IS Claude, so treat it as claude (untargetable) to force an abort rather
			// than silently closing it as if it were a shell.
			$claudeSurface = $isClaude || ($type !== 'terminal' && $type !== 'browser');

			// A codex session lives in a PLAIN terminal and shows no Claude statusline,
			// so it never trips $claudeSurface. Detect it from the codex surface-probe
			// (all live codex, targetable or not) or a bound codex row — otherwise a
			// workspace bury would class it 'shell' and CLOSE it without archiving
			// (dotfiles-5p5, data loss). Checked before Claude so a codex terminal is
			// never mistaken for one.
			$isCodex = $isCodexByRef[$ref] ?? false;
			$codexSurface = $type !== 'browser'
				&& ($isCodex || ($row && $this->rowAgent($row) === 'codex'));

			if ($type === 'browser') {
				$entry['kind'] = 'browser';
			} elseif ($codexSurface && $row && ($row['targetable'] ?? false)) {
				$entry['kind'] = 'codex';
				// Reuse claude_session_id as the generic agent-session id the manifest
				// and resurrect key on; a codex tombstone stores this same id as
				// session_id, so manifestPositions()/tombBySid resolve it.
				$entry['claude_session_id'] = $row['session_id'];
				$m = $row; $m['group_pos'] = $pos;
				$members[] = $m;
			} elseif ($codexSurface) {
				// A live codex the join could not bind to a unique targetable surface.
				// Like an untargetable Claude: detected, not buryable → forces abort
				// (unless --force skips it, left alive) rather than closing it as a shell.
				$entry['kind'] = 'codex-untargetable';
				$untargetable[] = [
					'ref'            => $ref,
					'title'          => $surf['title'] ?? '',
					'type'           => $type,
					'agent'          => 'codex',
					'session_reason' => $unboundRow['reason'] ?? null,
					'no_bridge'      => $unboundRow['no_bridge'] ?? null,
				];
			} elseif ($claudeSurface && $row && ($row['targetable'] ?? false)) {
				$entry['kind'] = 'claude';
				$entry['claude_session_id'] = $row['session_id'];
				$m = $row; $m['group_pos'] = $pos;
				$members[] = $m;
			} elseif ($claudeSurface) {
				// A Claude surface the join could not bind to a targetable session
				// (fresh/non-resumed, ambiguous, or a native agent session). Detected,
				// not buryable → forces abort (unless --force skips it, alive).
				$entry['kind'] = 'claude-untargetable';
				$untargetable[] = [
					'ref'            => $ref,
					'title'          => $surf['title'] ?? '',
					'type'           => $type,
					'agent'          => 'claude',
					'session_reason' => $unboundRow['reason'] ?? null,
					'no_bridge'      => $unboundRow['no_bridge'] ?? null,
				];
			}

			$layout[] = $entry;
			$pos++;
		}

		return ['layout' => $layout, 'members' => $members, 'untargetable' => $untargetable];
	}

	/**
	 * PURE. Which surface to bring to the front in each pane on resurrect: the entry
	 * that was `selected_in_pane` at bury. Returns [pane_index => group_pos]; panes with
	 * no flagged tab are omitted (leave cmux's default selection). Last flagged entry per
	 * pane wins, though cmux only ever marks one.
	 */
	public function paneSelections(array $layout): array {
		$sel = [];
		foreach ($layout as $e) {
			if (!empty($e['selected_in_pane'])) { $sel[$e['pane_index']] = $e['group_pos']; }
		}
		return $sel;
	}

	/**
	 * I/O glue: re-select the tab that was showing in each pane at bury. Maps the pure
	 * paneSelections() result (pane => group_pos) onto the restored surface refs and asks
	 * cmux to bring each to the front. $refByPos: [group_pos => restored surface ref].
	 */
	private function applyPaneSelections(array $layout, array $refByPos, string $wsRef): void {
		foreach ($this->paneSelections($layout) as $pos) {
			$ref = $refByPos[$pos] ?? null;
			if ($ref) { $this->transport->selectSurface($wsRef, (string) $ref); }
		}
	}

	/**
	 * PURE. Turn a stored workspace layout (flat, ordered surface entries, each
	 * tagged with pane_index) into ordered restore steps that rebuild the pane
	 * splits and per-pane tab stacks — instead of dumping every surface into one
	 * pane. Each step:
	 *   op 'first' — the very first entry: reuse the new workspace's initial surface.
	 *   op 'split' — the first entry of every SUBSEQUENT pane: open a new split/pane.
	 *   op 'tab'   — any later entry within a pane: a new tab inside that pane.
	 * cmux tree exposes no split direction/geometry (verified: neither the workspace
	 * nor pane node carries it), so splits default to 'right' — side-by-side columns,
	 * the common multi-pane shape. Grouping is by first-seen pane_index, so it is
	 * robust even if entries for a pane are not perfectly contiguous.
	 */
	public function planLayoutRestore(array $layout): array {
		$steps = [];
		$seenPanes = [];
		foreach ($layout as $e) {
			$pane = $e['pane_index'] ?? 0;
			$firstInPane = !in_array($pane, $seenPanes, true);
			if ($firstInPane) { $seenPanes[] = $pane; }

			if ($firstInPane && count($seenPanes) === 1) {
				$op = 'first';
			} elseif ($firstInPane) {
				$op = 'split';
			} else {
				$op = 'tab';
			}

			$step = ['op' => $op, 'pane_index' => $pane, 'entry' => $e];
			if ($op === 'split') { $step['dir'] = 'right'; }
			$steps[] = $step;
		}
		return $steps;
	}

	/**
	 * PURE. Count leaf surfaces in a cmux layout tree, through the one implementation
	 * in Cmux (cmux-bak gates its own restore on the same count). Used to gate the
	 * geometry-restore path: cmux drops unsupported surface types (agent-session,
	 * markdown, …) when capturing a layout, so a captured tree can hold fewer surfaces
	 * than the manifest's flat layout[]. When the counts disagree the positional
	 * surface↔session join is untrustworthy, so resurrect falls back to the manual
	 * pane rebuild.
	 */
	public function layoutTreeSurfaceCount(array $node): int {
		return $this->transport->layoutTreeSurfaceCount($node);
	}

	/**
	 * PURE. Strip per-surface `command` from a captured layout tree, through the one
	 * implementation in Cmux. cmux records the command a surface was launched with;
	 * replaying it via `new-workspace --layout` would re-run it (double-launching
	 * Claude) — graveyard drives every launch itself afterward. Geometry, type, and
	 * cwd are preserved.
	 */
	public function sanitizeLayoutTree(array $node): array {
		return $this->transport->sanitizeLayoutTree($node);
	}

	/** Launch one restored surface: resume Claude, open browser, or cd a shell. */
	private function launchLayoutEntry(array $e, string $surfRef, string $wsRef, array $tombBySid, bool $fromTranscript, int &$restored): void {
		// claude AND codex members resume through launchSessionIntoSurface(), which is
		// agent-aware (buildTombstoneLaunch replays `codex resume …` for a codex tomb).
		// Without codex here a resurrected codex member would just cd a bare shell
		// (dotfiles-5p5). tombBySid is keyed by session_id, which the entry mirrors.
		if (in_array($e['kind'] ?? '', ['claude', 'codex'], true) && !empty($e['claude_session_id']) && isset($tombBySid[$e['claude_session_id']])) {
			$mode = $this->launchSessionIntoSurface($tombBySid[$e['claude_session_id']], $surfRef, $wsRef, $fromTranscript);
			$this->cli->msg('  ↺ ' . substr($e['claude_session_id'], 0, 8) . " ({$mode})", 'green');
			$restored++;
		} elseif ($e['kind'] === 'browser') {
			// url already applied at surface creation
		} elseif (!empty($e['cwd'])) {
			$this->transport->sendText($surfRef, $wsRef, 'cd ' . escapeshellarg($e['cwd']) . "\n");
		}
	}

	/**
	 * PURE. Human reason WHY a detected Claude surface is untargetable, from injectable
	 * facts, so the abort report tells JT whether to fix, wait, or --force:
	 *   type              cmux surface type
	 *   has_script        surface launched via a cmux resume wrapper
	 *   has_shell         that wrapper's shell chain is alive
	 *   has_claude        a live claude process exists under it
	 *   has_session_file  that claude has a ~/.claude/sessions/<pid>.json
	 *   no_bridge         whether the join found neither surface bridge
	 *   session_reason    the join's concrete untargetable reason
	 *   cwd               the surface's working dir (for the fresh-session message)
	 *   cwd_session_count how many live Claude sessions share that cwd (>1 = ambiguous)
	 */
	public function untargetableReasonFor(array $f): string {
		$type = $f['type'] ?? 'terminal';
		if ($type !== 'terminal' && $type !== 'browser') {
			return 'cmux-native agent session (not a Claude CLI terminal) — unsupported by bury';
		}
		if (!empty($f['session_reason']) && ($f['no_bridge'] ?? null) === false) {
			return (string) $f['session_reason'];
		}
		if (empty($f['has_script'])) {
			$cwd   = trim((string) ($f['cwd'] ?? ''));
			$count = (int) ($f['cwd_session_count'] ?? 0);
			$where = $cwd !== '' ? " in {$cwd}" : '';
			// Fresh = not launched via graveyard/cmux, so there's no resume-script link
			// from surface→process. The only fallback is matching the tab's on-screen cwd
			// to a session's cwd — which fails when several live sessions share that cwd.
			if ($count > 1) {
				return "fresh/non-resumed Claude{$where}: {$count} live Claude sessions share this cwd, "
					. "so bury can't tell which process backs this tab — it wasn't started via graveyard, "
					. "so there's no resume-script link, and the shared cwd makes the on-screen fallback "
					. "ambiguous (bury won't guess which session to /export + kill). Fix: bury/close the "
					. "other sessions in this cwd first (then this one becomes the unique match), or re-run "
					. "with --force to skip it (left alive).";
			}
			return "fresh/non-resumed Claude{$where}: no resume-script link and its on-screen cwd "
				. "couldn't be matched to this session's cwd (statusline missing, scrolled, or mismatched). "
				. "Fix: give the tab a moment and retry, or re-run with --force to skip it (left alive).";
		}
		if (empty($f['has_shell']))   { return 'resumed surface with no live shell — stale; nothing to bury'; }
		if (empty($f['has_claude']))  { return 'resumed Claude not running (exited or never launched) — no live session to bury'; }
		if (empty($f['has_session_file'])) { return 'Claude running but no session file yet (no conversation) — wait, or start a turn'; }
		if (!empty($f['bound_elsewhere'])) {
			$sid = substr((string) ($f['session_id'] ?? ''), 0, 8);
			return "duplicate live view of session {$sid} (already bound to {$f['bound_elsewhere']}) — close this extra tab";
		}
		if (!empty($f['session_reason'])) { return (string) $f['session_reason']; }
		return 'live Claude session present but could not be bound to this surface (ambiguous)';
	}

	/**
	 * Gather untargetable-surface facts (I/O) and delegate to untargetableReasonFor().
	 * $surfaceByRef is the transport's surfaces() rows keyed by surface_ref.
	 */
	protected function diagnoseUntargetableSurface(string $ref, string $type, array $surfaceByRef, array $proc, ?array $liveSessions = null): string {
		$script = $surfaceByRef[$ref]['script'] ?? null;
		$roots  = [];
		if ($script !== null) {
			foreach ($proc as $pid => $info) {
				if (strpos($info['cmd'], $script) !== false) { $roots[] = $pid; }
			}
		}
		$claude = null;
		foreach ($roots as $r) {
			$c = $this->artifacts->descendantClaudePid($proc, (int) $r);
			if ($c) { $claude = $c; break; }
		}
		$sid = $claude !== null ? $this->artifacts->claudeSessionIdForPid((int) $claude) : null;
		$live = $liveSessions ?? $this->liveSessions();

		// If this surface's session is live but bound to a DIFFERENT surface, it's a
		// duplicate view (same session on two surfaces; the join deduped to the other).
		$boundElsewhere = null; $sessionReason = null;
		if ($sid !== null) {
			foreach ($live as $lr) {
				if ($lr['session_id'] !== $sid) { continue; }
				if (($lr['targetable'] ?? false) && $lr['surface_ref'] !== '' && $lr['surface_ref'] !== $ref) {
					$boundElsewhere = $lr['surface_ref'];
				} else {
					$sessionReason = $lr['reason'] ?: null;
				}
				break;
			}
		}

		// For the fresh-session message: diagnose from the ON-SCREEN statusline cwd (the
		// exact signal the cwd-match fallback uses), not the surface's shell cwd — a claude
		// launched from ~ but running in ~/.dotfiles shows the latter. Count how many live
		// sessions that statusline cwd matches; >1 is the ambiguity that blocks the bind.
		// Diagnostic only (it names WHY a row is untargetable); an unreadable surface
		// simply yields no on-screen cwd, which is already one of the cases below.
		$screen    = $this->readLastScreen($ref, (string) ($surfaceByRef[$ref]['workspace_ref'] ?? ''), self::STATUSLINE_TAIL_LINES) ?? '';
		$cwd       = (string) ($this->extractStatuslineCwd($screen) ?? '');
		$cwdSessionCount = 0;
		if ($cwd !== '') {
			// Counted over the live Claude sessions, which is what makes the on-screen
			// fallback ambiguous — bound or not, they all compete for this cwd.
			foreach ($live as $s) {
				if (($s['agent'] ?? 'claude') !== 'claude') { continue; }
				if ($this->statuslineMatchesSession($screen, (string) ($s['cwd'] ?? ''))) { $cwdSessionCount++; }
			}
		}

		return $this->untargetableReasonFor([
			'type'              => $type,
			'has_script'        => $script !== null,
			'has_shell'         => (bool) $roots,
			'has_claude'        => $claude !== null,
			'has_session_file'  => $sid !== null,
			'session_id'        => $sid,
			'bound_elsewhere'   => $boundElsewhere,
			'session_reason'    => $sessionReason,
			'cwd'               => $cwd,
			'cwd_session_count' => $cwdSessionCount,
		]);
	}

	/**
	 * PURE. Given a resolved workspace-group manifest and the current live-session
	 * rows (liveSessions() shape), return the cmux workspace_ref that hosts the
	 * group's members, or null if none of them are live. Members are matched by
	 * claude_session_id — resurrect preserves session ids, so a resurrected group's
	 * live sessions still carry the ids the manifest recorded at bury. All members
	 * normally share one workspace; if a stray duplicate view splits them, the
	 * workspace hosting the MOST members wins, ties broken by lowest ref string, so
	 * the target stays deterministic instead of depending on iteration order.
	 */
	public function liveWorkspaceForGroup(array $manifest, array $liveSessions): ?string {
		$memberSids = [];
		foreach ($manifest['layout'] ?? [] as $e) {
			$sid = $e['claude_session_id'] ?? null;
			if ($sid) { $memberSids[$sid] = true; }
		}
		if (!$memberSids) { return null; }

		$countByRef = [];
		foreach ($liveSessions as $r) {
			$sid = $r['session_id'] ?? null;
			$ref = (string) ($r['workspace_ref'] ?? '');
			if ($sid !== null && $ref !== '' && isset($memberSids[$sid])) {
				$countByRef[$ref] = ($countByRef[$ref] ?? 0) + 1;
			}
		}
		if (!$countByRef) { return null; }

		$refs = array_keys($countByRef);
		usort($refs, fn($a, $b) => [$countByRef[$b], $a] <=> [$countByRef[$a], $b]);
		return $refs[0];
	}

	/**
	 * Resolve a buried group manifest to the cmux target that bury --workspace should
	 * act on. Precise first: the live workspace whose sessions match the group's
	 * recorded session ids (holds under --resume, and even if the workspace was
	 * renamed after resurrect). Fallback: the group_title, which resurrect stamps as
	 * the new workspace's title — this is what survives a transcript-mode resurrect,
	 * where Claude is relaunched on the exported transcript and mints a NEW session id
	 * so the id match can't hit. Returns a workspace ref, a title string (both accepted
	 * by resolveWorkspaceNode), or null when neither is available.
	 */
	public function groupBuryTarget(array $manifest, array $liveSessions): ?string {
		$ref = $this->liveWorkspaceForGroup($manifest, $liveSessions);
		if ($ref !== null) { return $ref; }
		$title = trim((string) ($manifest['group_title'] ?? ''));
		return $title !== '' ? $title : null;
	}

	/**
	 * PURE. Pick one pane out of the transport's surfaces() rows by its ref (pane:N) or
	 * stable UUID, and return that pane's surfaces plus where they live:
	 *   ['surfaces' => [<row>,..], 'ws_ref' => .., 'ws_title' => .., 'window_ref' => ..]
	 * or null if no pane matches. Backs a pane bury: the pane's surfaces go through the
	 * same classification the whole-workspace bury runs, and the ws/window refs target
	 * the manifest at the right workspace.
	 */
	public function findPaneSurfaces(array $surfaces, string $paneRefOrId): ?array {
		$out = null;
		foreach ($surfaces as $s) {
			if (($s['pane_ref'] ?? null) !== $paneRefOrId
				&& (($s['pane_id'] ?? '') === '' || $s['pane_id'] !== $paneRefOrId)) { continue; }
			$out ??= [
				'surfaces'   => [],
				'ws_ref'     => (string) ($s['workspace_ref'] ?? ''),
				'ws_title'   => (string) ($s['workspace_title'] ?? ''),
				'window_ref' => (string) ($s['window_ref'] ?? ''),
			];
			$out['surfaces'][] = $s;
		}
		return $out;
	}

	/**
	 * PURE. Decide how a pane bury proceeds, from an already-built classification
	 * ($cls with 'members' = targetable agent sessions, 'untargetable' = detected agent
	 * surfaces bury can't safely bind). Branches on AGENT-session count (JT's call):
	 *   - none          → error (nothing to bury).
	 *   - exactly one member, no untargetable agent → a plain single bury of it.
	 *   - otherwise (≥2, or a member alongside an untargetable) → the pane group bury.
	 * Counting a member alongside an untargetable as a group is deliberate: it keeps the
	 * pair together AND routes through the group path's untargetable-abort guard, rather
	 * than a single bury that would silently leave the untargetable one behind.
	 */
	public function paneBuryDecision(array $cls): array {
		$members      = $cls['members'] ?? [];
		$untargetable = $cls['untargetable'] ?? [];
		if (!$members && !$untargetable) { return ['action' => 'none']; }
		if (count($members) === 1 && !$untargetable) {
			return ['action' => 'single', 'single_sid' => $members[0]['session_id']];
		}
		return ['action' => 'group'];
	}

	/**
	 * Bury a cmux PANE (from a `pane_ref=`/`pane_id=` paste). Resolves the pane, runs the
	 * same surface classification a whole-workspace bury runs (scoped to the one pane),
	 * then per paneBuryDecision either buries a lone session directly or buries the pane's
	 * sessions as a GROUP that resurrects into a new workspace named at bury time (a
	 * "<parent-workspace> (pane)" default under -y). Only the pane's surfaces are closed;
	 * the rest of the parent workspace stays alive.
	 */
	public function buryPane(string $paneRefOrId, bool $force, bool $autoConfirm): array {
		// A pane ref belongs to one transport, so look in each until one owns it, then
		// stay bound to that one for the rest of the bury.
		$loc  = null;
		$host = $this->transport;
		foreach ($this->searchTransports() as $t) {
			$loc = $this->findPaneSurfaces($t->surfaces(), $paneRefOrId);
			if ($loc) { $host = $t; break; }
		}
		if (!$loc) { $this->cli->exitErr("No live pane matches '{$paneRefOrId}'."); return self::NO_NOTE_TARGET; }

		return $this->driveVia($host, fn() => $this->buryPaneAt($loc, $paneRefOrId, $force, $autoConfirm));
	}

	/** @see buryPane() — the pane's own transport is already bound when this runs. */
	protected function buryPaneAt(array $loc, string $paneRefOrId, bool $force, bool $autoConfirm): array {
		$cls = $this->buildBuryClassification($loc['surfaces'], $loc['ws_ref'], $loc['ws_title']);
		$decision = $this->paneBuryDecision($cls);

		if ($decision['action'] === 'none') {
			$this->cli->exitErr("No agent sessions in that pane to bury (nothing bury could bind — try the surface id, or bury the whole workspace).");
			return self::NO_NOTE_TARGET;
		}

		if ($decision['action'] === 'single') {
			// One agent in the pane → today's plain single-session bury; sibling non-agent
			// surfaces in the pane are left untouched, exactly like `bury <session>`.
			return $this->buryIds([$decision['single_sid']], $autoConfirm, $force);
		}

		// ≥2 agents (or a member + an untargetable) → group the pane into a new workspace.
		$default = trim($loc['ws_title']) !== '' ? trim($loc['ws_title']) . ' (pane)' : 'buried pane';
		$title = $default;
		if (!$autoConfirm) {
			$answer = trim((string) $this->cli->ask("Name for the resurrected workspace [{$default}]:"));
			if ($answer !== '') { $title = $answer; }
		}

		return $this->buryClassifiedAsGroup($cls, $loc['ws_ref'], $title, $loc['window_ref'], $force, $autoConfirm, [
			'label'             => 'pane group',
			'captureLayoutTree' => false,
			'close'             => 'surfaces',
			'rerun'             => 'graveyard bury ' . escapeshellarg($paneRefOrId),
		]);
	}

	public function buryWorkspace(string $nameOrRef, bool $force, bool $autoConfirm): array {
		$liveSessions = null;
		// Group-id symmetry with resurrect (dotfiles-bury-group-target): resurrect
		// accepts a buried group-id prefix, so bury --workspace does too. If the arg
		// resolves to a buried group, retarget to the LIVE cmux workspace that group was
		// resurrected into — rather than letting the group id fall through to a
		// title-substring guess. resolveGroup returns null for any non-group arg (refs,
		// titles), so normal resolution below is unchanged.
		if ($grp = $this->resolveGroup($nameOrRef)) {
			$target = $this->groupBuryTarget($grp, $liveSessions ??= $this->liveSessions());
			if ($target === null) {
				$this->cli->exitErr(sprintf(
					'Group %s ("%s") has no live sessions or title to target — resurrect it first, or it may already be buried.',
					substr((string) ($grp['group_id'] ?? $nameOrRef), 0, 8), (string) ($grp['group_title'] ?? '')
				));
				return self::NO_NOTE_TARGET;
			}
			$nameOrRef = $target;
		}

		try {
			$hit = $this->resolveWorkspaceAcrossTransports($nameOrRef);
		} catch (\RuntimeException $e) {
			$this->cli->exitErr($e->getMessage());
			return self::NO_NOTE_TARGET;
		}
		if (!$hit) { $this->cli->exitErr("No workspace matches '{$nameOrRef}'."); return self::NO_NOTE_TARGET; }

		$wsInfo  = $hit['info'];
		$wsRef   = $wsInfo['ref'];
		$wsTitle = $wsInfo['title'];

		// Bound for the whole bury: classification, the /export typing and the close all
		// have to reach the transport this workspace actually lives in.
		return $this->driveVia($hit['transport'], function () use ($wsRef, $wsTitle, $wsInfo, $force, $autoConfirm) {
			$cls = $this->buildBuryClassification($this->transport->surfaces($wsRef), $wsRef, $wsTitle);

			return $this->buryClassifiedAsGroup($cls, $wsRef, $wsTitle, (string) ($wsInfo['window_ref'] ?? ''), $force, $autoConfirm, [
				'label'             => 'workspace',
				'captureLayoutTree' => true,
				'close'             => 'workspace',
				'rerun'             => 'graveyard bury -ws ' . escapeshellarg($wsTitle),
			]);
		});
	}

	/**
	 * I/O. Probe every surface in a scope (a whole workspace, or a single pane — the
	 * transport's surfaces() rows either way) and classify it into burial members +
	 * untargetable agents + a layout, via classifyWorkspaceLayout. Self-guards against
	 * burying the caller's own session.
	 * Shared by buryWorkspace and buryPane so both get the SAME detection — including
	 * the codex OS-bind and the /status last-resort probe that keep an agent from
	 * being misread as a shell and closed unarchived (dotfiles-5p5).
	 */
	public function buildBuryClassification(array $surfaces, string $wsRef, string $wsTitle): array {
		$liveSessions = $this->liveSessions();

		// Index this live-session snapshot by surface_ref. Keep unbound rows too: their
		// join reason explains collisions and other surface-attributable failures more
		// accurately than the legacy resume-script diagnostic, and avoids a second
		// liveSessions() call to recover it.
		$liveByRef = [];
		$unboundByRef = [];
		foreach ($liveSessions as $r) {
			$ref = (string) ($r['surface_ref'] ?? '');
			if ($ref === '') { continue; }
			if ($r['targetable'] ?? false) {
				$liveByRef[$ref] = $r;
			} else {
				$unboundByRef[$ref] = $r;
			}
		}
		// A surface showing a LIVE Claude session's id on its statusline is a Claude REPL
		// even when the statusline has no 📁 cwd token to find.
		$liveClaudeIds = array_values(array_filter(array_map(
			fn($r) => (($r['agent'] ?? 'claude') === 'claude') ? (string) ($r['session_id'] ?? '') : '',
			$liveSessions
		)));
		$isClaudeByRef = [];
		$surfaceByRef  = [];
		foreach ($surfaces as $surf) {
			$ref = $surf['surface_ref'] ?? '';
			$surfaceByRef[$ref] = $surf;
			if ($ref === '' || ($surf['type'] ?? '') === 'browser') { $isClaudeByRef[$ref] = false; continue; }
			// An unreadable surface is not a Claude surface as far as classify is
			// concerned — same answer a blank screen gives, and both are safe: a
			// misclassified Claude tab is refused by bury's gates, not torn down.
			$screen = $this->readLastScreen($ref, $wsRef, self::STATUSLINE_TAIL_LINES) ?? '';
			$isClaudeByRef[$ref] = $this->extractStatuslineCwd($screen) !== null
				|| array_intersect($this->statuslineSessionIds($screen), $liveClaudeIds) !== [];
		}
		// Every live codex bound to a surface (targetable or not), so classify can tell a
		// codex terminal from a shell — codex shows no Claude statusline, so the probe above
		// can't see it. Without this a codex tab is buried as a shell: closed, not archived
		// (dotfiles-5p5, data loss). OS-level bind (CMUX_SURFACE_ID), not a screen scrape.
		$isCodexByRef = [];
		foreach ($this->liveCodexBySurfaceRef() as $ref => $sid) {
			if ($ref !== '' && $sid !== '') { $isCodexByRef[$ref] = true; }
		}
		foreach ($this->liveCodexSurfaceRefs() as $ref => $present) {
			if ($present) { $isCodexByRef[$ref] = true; }
		}

		// Plain terminal surfaces have no session join to supply a cwd. Capture their
		// foreground process cwd while the workspace still exists so resurrect can cd
		// the restored shell back to where it was buried.
		$cwdByRef = [];
		foreach ($surfaces as $surf) {
			$ref = $surf['surface_ref'] ?? '';
			if (($surf['type'] ?? '') !== 'terminal' || $ref === '' || isset($liveByRef[$ref]) || ($isClaudeByRef[$ref] ?? false) || ($isCodexByRef[$ref] ?? false)) { continue; }
			$tty = (string) ($surf['tty'] ?? '');
			if ($tty !== '') { $cwdByRef[$ref] = $this->proc->getCwdForTty($tty); }
		}

		// Last-resort bind: for a Claude surface the join left unbound (a fresh /
		// non-resumed session that cd'd — its on-screen cwd drifted from its recorded
		// launch cwd, so the statusline content-probe can't pin it, and the drifted cwd
		// collides with other sessions' launch cwds), ask it who it is via /status and
		// synthesize a targetable row. Interactive (sends keystrokes + reads a modal), so
		// it lives ONLY here in the bury path — never the liveSessions()/ls hot path. Never
		// probe the caller's own surface (that would type /status into our own REPL).
		$selfSurf = $this->selfSurfaceId();
		foreach ($isClaudeByRef as $ref => $isClaude) {
			if (!$isClaude || $ref === '' || isset($liveByRef[$ref])) { continue; }
			if ($selfSurf && ($ref === $selfSurf || ($surfaceByRef[$ref]['surface_id'] ?? null) === $selfSurf)) { continue; }
			$probe = $this->probeSurfaceIdentity($ref, $wsRef);
			if (!$probe) { continue; }
			$row = $this->synthesizeProbedRow($ref, $wsRef, $probe, $liveSessions, $surfaceByRef[$ref] ?? []);
			if ($row) {
				$this->cli->msg('  Bound ' . $ref . ' via /status → ' . substr($row['session_id'], 0, 8) . ' (' . $row['cwd'] . ').', 'cyan');
				$liveByRef[$ref] = $row;
			}
		}

		$cls = $this->classifyWorkspaceLayout($surfaces, $liveByRef, $isClaudeByRef, $isCodexByRef, $cwdByRef, $unboundByRef);

		// Self-guard: never bury a group (workspace or pane) containing the caller's own
		// session. exitErr() exits; the return keeps the : array contract satisfied.
		$selfSid = $this->selfSessionId();
		foreach ($cls['members'] as $m) {
			if ($selfSid && $m['session_id'] === $selfSid) {
				$this->cli->exitErr('Refusing to bury a group containing the caller\'s own session.');
				return $cls;
			}
		}
		return $cls;
	}

	/**
	 * Stamp a shared group + layout manifest for an already-classified node, bury each
	 * member behind its gates, then close. Shared by buryWorkspace and buryPane; $opts
	 * carries the two differences: 'captureLayoutTree' (whole-workspace split geometry,
	 * off for a single pane), 'close' ('workspace' closes the whole workspace when clean,
	 * 'surfaces' closes only this node's surfaces), 'label' (noun for messages), and
	 * 'rerun' (the exact re-run command on total gate failure). Keeps the untargetable
	 * abort guard for both callers.
	 */
	public function buryClassifiedAsGroup(array $cls, string $wsRef, string $title, string $windowRef, bool $force, bool $autoConfirm, array $opts): array {
		$wsTitle = $title;
		$label   = $opts['label'] ?? 'workspace';
		// Abort on any detected-but-unbindable agent surface, unless --force skips them.
		// Each line carries the SPECIFIC reason so JT knows whether to fix, wait, or --force.
		if ($cls['untargetable']) {
			$w     = $this->termWidth();
			$proc  = $this->proc->parseProcTable($this->proc->psProcTable());
			$surfaceByRef = [];
			foreach ($this->transport->surfaces($wsRef) as $s) { $surfaceByRef[$s['surface_ref']] = $s; }
			$this->cli->msg(ucfirst($label) . ' "' . $wsTitle . '" has ' . count($cls['untargetable']) . ' agent surface(s) not safely targetable:', 'yellow');
			foreach ($cls['untargetable'] as $u) {
				// diagnoseUntargetableSurface() is Claude-shaped (walks to a Claude pid,
				// reads a Claude statusline). Codex has no such surface, so give it a plain
				// codex reason instead of running the Claude diagnoser against it.
				if (($u['agent'] ?? 'claude') === 'codex') {
					$reason = 'live codex session the join could not bind to a unique surface — resolve it (or re-run with --force to skip it, left alive).';
				} elseif (!empty($u['session_reason']) && ($u['no_bridge'] ?? null) === false) {
					$reason = $this->untargetableReasonFor([
						'type' => $u['type'] ?? 'terminal',
						'session_reason' => $u['session_reason'],
						'no_bridge' => false,
					]);
				} else {
					$reason = $this->diagnoseUntargetableSurface($u['ref'], $u['type'] ?? 'terminal', $surfaceByRef, $proc);
				}
				$this->cli->msg('  ' . $this->ellipsizeText($u['ref'] . '  ' . $this->stripGlyph((string) $u['title']), $w - 2), 'yellow');
				// Wrap the reason (never ellipsize) so the full explanation + fix is always shown.
				foreach (explode("\n", wordwrap($reason, max(30, $w - 8))) as $line) {
					$this->cli->msg('      ↳ ' . $line, 'yellow');
				}
			}
			if (!$force) {
				$this->cli->exitErr('Refusing to partially destroy a ' . $label . '. Resolve these (or re-run with --force to skip them and leave them alive).');
				return self::NO_NOTE_TARGET;
			}
			$this->cli->msg('  --force: skipping the above (left ALIVE); the ' . $label . ' will not be fully closed.', 'yellow');
		}

		if (!$cls['members']) { $this->cli->exitErr('No targetable agent sessions in that ' . $label . ' to bury.'); return self::NO_NOTE_TARGET; }

		$this->cli->msg(sprintf('%s "%s" (%s): %d agent session(s), %d other surface(s).',
			ucfirst($label), $wsTitle, $wsRef, count($cls['members']), count($cls['layout']) - count($cls['members'])), 'yellow');
		foreach ($cls['members'] as $m) {
			$this->cli->msg(sprintf('  %s  %-20.20s  %s', substr($m['session_id'], 0, 8), $m['tab_title'] ?? '', $m['cwd'] ?? ''));
		}
		if (!$autoConfirm && !$this->cli->confirm('Bury this ' . $label . ' (' . count($cls['members']) . ' session(s)) as a group?')) {
			$this->cli->msg('Aborted.', 'yellow');
			return self::NO_NOTE_TARGET;
		}

		// Stamp a shared group + write the layout manifest BEFORE any destruction.
		// Reuse the group id these members were last buried under (resurrect keeps
		// tombstones + session ids), so the resurrect id stays stable across re-buries;
		// mint fresh only for a brand-new or merged-from-multiple-plots workspace.
		$sidToGroup = [];
		foreach ($this->readIndex()['tombstones'] ?? [] as $t) {
			if (!empty($t['group_id'])) { $sidToGroup[(string) $t['session_id']] = (string) $t['group_id']; }
		}
		$group = $this->stableGroupId(
			array_map(fn($m) => (string) $m['session_id'], $cls['members']),
			$sidToGroup,
			fn() => $this->artifacts->uuidv4()
		);
		$buriedAt = gmdate('Y-m-d\TH:i:s\Z');
		$dir = $this->workspaceGroupDir($group);
		if (!is_dir($dir)) { mkdir($dir, 0755, true); }

		// Capture cmux's true split geometry (orientation, divider, nesting) while the
		// workspace is still alive — resurrect replays it exactly. Null when cmux has no
		// layout API; resurrect then rebuilds panes manually.
		$layoutTree = !empty($opts['captureLayoutTree']) ? $this->transport->captureLayoutTree($wsRef) : null;

		$manifest = [
			'group_id'    => $group,
			'group_title' => $wsTitle,
			'window_ref'  => $windowRef,
			'buried_at'   => $buriedAt,
			'layout'      => $cls['layout'],
		];
		if ($layoutTree !== null) { $manifest['layout_tree'] = $this->sanitizeLayoutTree($layoutTree); }
		file_put_contents($this->manifestPath($group), json_encode($manifest, JSON_PRETTY_PRINT));

		// Bury each member (per-member gates), deferring the tab close. Track members
		// left ALIVE by a failed gate (buryOne false) — distinct from ones already gone
		// — so we can print an exact "finish it" command for each once the group exists.
		$buried = 0; $failed = 0; $stillAlive = [];
		foreach ($cls['members'] as $m) {
			$sid = $m['session_id'];
			// A /status-probed member uses its synthesized row directly: re-resolving via
			// liveSessions() returns the untargetable row that made us probe (fresh sessions
			// ARE in liveSessions(), just as targetable=false), which gate 0 rejects. The
			// probe confirmed it alive, and buryOne re-reads the live screen for its gates.
			$fresh = $this->memberRowToBury($m, $this->resolveLiveBySessionId($sid));
			if (!$fresh) { $this->cli->msg("  {$sid} is gone — skipping.", 'yellow'); $failed++; continue; }
			$fresh['group_pos'] = $m['group_pos'];
			$grp = ['group_id' => $group, 'group_title' => $wsTitle, 'group_pos' => $m['group_pos']];
			if ($this->buryOne($fresh, $force, true, $grp, true)) { $buried++; }
			else { $failed++; $stillAlive[] = $sid; }
		}

		// Nothing actually buried (every member failed a gate): this is a FAILURE, not a
		// bury. Do not claim success, do not leave a group/manifest artifact behind, do
		// not close anything. Remove the pre-written (now-empty) group dir and exit non-zero.
		// No group survives, so point back at re-running the whole-workspace bury.
		if ($buried === 0) {
			$this->removeGroupArtifact($group);
			$this->cli->err("Buried 0 of " . count($cls['members']) . " session(s) in \"{$wsTitle}\" — every member was refused by a gate; {$label} left intact. No group created.");
			$this->cli->msg('  Resolve the cause, then re-run:', 'yellow');
			$this->cli->msg('      ' . ($opts['rerun'] ?? ('graveyard bury -ws ' . escapeshellarg($wsTitle))), 'cyan');
			exit(1);
		}

		// Close cleanly: a whole-workspace bury closes the workspace when nothing was left
		// alive; a pane bury ('surfaces') always closes only this node's own surfaces, never
		// the workspace. Otherwise (a survivor or an untargetable) close just the buried +
		// non-agent surfaces, leaving anything still alive.
		$clean = $failed === 0 && !$cls['untargetable'];
		if (($opts['close'] ?? 'workspace') === 'workspace' && $clean) {
			$this->closeWorkspace($wsRef);
		} else {
			foreach ($cls['layout'] as $e) {
				// Untargetable agents were left ALIVE — never close their surface.
				if (in_array($e['kind'], ['claude-untargetable', 'codex-untargetable'], true)) { continue; }
				// Buried members (claude/codex) were already killed; their surface closes
				// when the shell exits. Only genuine shells/browsers get an explicit close.
				if (in_array($e['kind'], ['claude', 'codex'], true)) { continue; }
				$this->transport->closeSurface((string) $e['ref']);
			}
			if (!$clean) {
				$this->cli->msg('  ' . ucfirst($label) . ' left open (some surfaces preserved).', 'yellow');
			}
		}

		// The group + layout manifest persist (buried > 0), with a slot still reserved for
		// each member a gate left alive. Print the exact command to finish burying each into
		// that reserved slot once the cause is resolved — no fresh group, pane position kept.
		if ($stillAlive) {
			$this->cli->msg('  ' . count($stillAlive) . ' session(s) left ALIVE. Resolve the cause, then finish each into its group slot:', 'yellow');
			foreach ($stillAlive as $sid) {
				$this->cli->msg('      ' . $this->finishBuryCommand($sid, $group), 'cyan');
			}
		}

		$pruned = $this->pruneOrphanedManifests();
		if ($pruned) {
			$this->cli->msg('  Pruned ' . count($pruned) . ' stale workspace manifest(s) from earlier buries.', 'cyan');
		}

		$this->cli->successMsg("Buried {$label} \"{$wsTitle}\" — group {$group} ({$buried} session(s)).");

		// The whole plot is one note target, however many members it holds — so a group
		// bury offers the PLOT note exactly once. A member a gate left alive is finished
		// later by buryIntoGroup, which deliberately never re-offers it.
		return ['note_target' => ['kind' => 'group', 'id' => $group]];
	}

	/**
	 * Bury ONE still-alive session into an EXISTING group, at the slot that group's
	 * layout manifest already reserves for it. This is the recovery path when a
	 * `bury -ws` left a member alive (a per-member gate failed): re-running `bury -ws`
	 * would mint a fresh singleton group and split the survivor off, losing its pane
	 * position. Reusing the reserved group_pos keeps the plot whole — resurrect replays
	 * the original layout with this session back in place.
	 *
	 * Refuses if the session is not a member of that group's manifest (out of scope to
	 * graft a brand-new session into an existing plot; use `bury <id>` or `bury -ws`).
	 *
	 * Returns void, unlike the other bury verbs: this finishes a group an earlier
	 * `bury -ws` created and already offered the plot note for, so there is deliberately
	 * no note target to hand noteOffer() — see NO_NOTE_TARGET.
	 */
	public function buryIntoGroup(string $sessionRef, string $groupRef, bool $force, bool $autoConfirm): void {
		$gids = $this->matchGroupIds($groupRef);
		if (!$gids) { $this->cli->exitErr("No buried group matches '{$groupRef}'."); return; }
		if (count($gids) > 1) {
			$this->cli->msg("'{$groupRef}' is ambiguous — matches " . count($gids) . ' group(s):', 'yellow');
			foreach ($gids as $g) { $this->cli->msg('  ' . $g); }
			$this->cli->exitErr("'{$groupRef}' is ambiguous — pass a longer prefix.");
			return;
		}
		$gid = $gids[0];
		$manifest = json_decode((string) @file_get_contents($this->manifestPath($gid)), true);
		if (!is_array($manifest)) { $this->cli->exitErr("Group {$gid} has no readable manifest."); return; }

		$matches = $this->resolveLiveByIdentifier($sessionRef);
		if (!$matches) { $this->cli->exitErr("No live session matches '{$sessionRef}'."); return; }
		if (count($matches) > 1) {
			$this->cli->msg("'{$sessionRef}' is ambiguous — matches " . count($matches) . ' live session(s):', 'yellow');
			foreach ($matches as $m) {
				$this->cli->msg(sprintf('  %s  %-20.20s  %.40s', substr($m['session_id'], 0, 8), $m['workspace_title'] ?? '', $m['tab_title'] ?? ''));
			}
			$this->cli->exitErr("'{$sessionRef}' is ambiguous — narrow it or pass a full session-id.");
			return;
		}
		$fresh = $matches[0];
		$sid   = (string) $fresh['session_id'];
		$id    = substr($sid, 0, 8);

		if ($this->selfSessionId() && $sid === $this->selfSessionId()) {
			$this->cli->exitErr('Refusing to bury the caller\'s own session.');
			return;
		}

		$pos = $this->reservedGroupPos($manifest, $sid);
		if ($pos === null) {
			$this->cli->exitErr("Session {$id} is not a member of group " . substr($gid, 0, 8)
				. "'s layout — refusing. Use `graveyard bury {$id}` to bury it standalone, or `graveyard bury -ws` for its workspace.");
			return;
		}

		$grp = ['group_id' => $gid, 'group_title' => $manifest['group_title'] ?? '', 'group_pos' => $pos];
		$this->cli->msg("Burying {$id} into group " . substr($gid, 0, 8) . " at reserved pos {$pos}…", 'cyan');
		if ($this->buryOne($fresh, $force, $autoConfirm, $grp, false)) {
			$this->cli->successMsg("  Finished — {$id} rejoined group " . substr($gid, 0, 8) . " (pos {$pos}).");
		}
	}

	/**
	 * Remove workspace group manifests that no tombstone points to any more, returning
	 * the removed group ids. Re-burying a workspace mints a fresh group + manifest and
	 * re-points the members' tombstones (deduped by session_id) to it, orphaning the
	 * prior group's manifest — which then lingers in ls/page and resurrects to
	 * "0 Claude session(s) restored". Run after a bury (once tombstones are upserted, so
	 * the just-created group is never mistaken for an orphan) to keep exactly the live
	 * groups on disk.
	 */
	public function pruneOrphanedManifests(): array {
		$removed = [];
		foreach ($this->orphanedManifestGroups() as $gid) {
			$this->removeGroupArtifact($gid);
			$removed[] = $gid;
		}
		return $removed;
	}

	/**
	 * PURE-ish. The group-dir ids whose manifest no live tombstone references (see
	 * pruneOrphanedManifests). Detection only — no deletion — so callers can report a
	 * dry run before pruning.
	 */
	public function orphanedManifestGroups(): array {
		$root = $this->storeRoot() . '/workspaces';
		if (!is_dir($root)) { return []; }
		$live = [];
		foreach ($this->readIndex()['tombstones'] ?? [] as $t) {
			if (!empty($t['group_id'])) { $live[$t['group_id']] = true; }
		}
		$orphans = [];
		foreach (glob($root . '/*/manifest.json') ?: [] as $mf) {
			$gid  = basename(dirname($mf));
			$m    = json_decode((string) @file_get_contents($mf), true);
			$mgid = $m['group_id'] ?? $gid;
			if (!isset($live[$mgid])) { $orphans[] = $gid; }
		}
		return $orphans;
	}

	/** Remove a workspace group directory + manifest (used to clean up a failed bury). */
	protected function removeGroupArtifact(string $group): void {
		$dir = $this->workspaceGroupDir($group);
		@unlink($this->manifestPath($group));
		if (is_dir($dir)) { @rmdir($dir); }
	}

	# =========================================================================
	# Width-aware output formatting (dotfiles-rgk). Pure formatters take an
	# explicit $width so they're testable at 60/80/120 cols without a real tty.
	# =========================================================================

	/** Terminal width from COLUMNS or `tput cols`; clamped, fallback 80. */
	protected function termWidth(): int {
		$c = getenv('COLUMNS');
		if ($c !== false && ctype_digit(trim($c))) { return max(40, (int) trim($c)); }
		$t = trim((string) shell_exec('tput cols 2>/dev/null'));
		if ($t !== '' && ctype_digit($t)) { return max(40, (int) $t); }
		return 80;
	}

	/** PURE. Truncate to at most $max display chars, appending … when cut. */
	public function ellipsizeText(string $s, int $max): string {
		$s = trim($s);
		if ($max <= 0) { return ''; }
		if (mb_strlen($s) <= $max) { return $s; }
		if ($max === 1) { return '…'; }
		return rtrim(mb_substr($s, 0, $max - 1)) . '…';
	}

	/** PURE. Truncate from the LEFT with a leading … (keeps the tail). */
	public function ellipsizeLeft(string $s, int $max): string {
		if ($max <= 0) { return ''; }
		if (mb_strlen($s) <= $max) { return $s; }
		if ($max === 1) { return '…'; }
		return '…' . mb_substr($s, -($max - 1));
	}

	/** PURE. Strip machine noise from a raw summary: <tags>, [MACHINE_KEY: ...], home→~. */
	public function cleanSummaryText(string $s, string $home = ''): string {
		$s = preg_replace('/<[^>]*>/', ' ', $s);               // <command-message> …
		$s = preg_replace('/\[[A-Z0-9_]+:[^\]]*\]/', ' ', $s); // [CALL_ID: …] [MODE: …]
		if ($home !== '') { $s = str_replace($home, '~', $s); }
		return trim(preg_replace('/\s+/', ' ', $s));
	}

	/**
	 * PURE. A title-like label for a tombstone: prefer a cleaned first-prompt summary,
	 * but fall back to the session's own title when the summary is empty or just a bare
	 * slash-command (e.g. "/hotline:ringing"), then the workspace title. A slash command
	 * does win when that title is only the basename of the recorded working directory.
	 */
	public function titleizeSummary(array $t, string $home = ''): string {
		// A custom name (via `graveyard rename`) always wins as the display title.
		$name = trim((string) ($t['name'] ?? ''));
		if ($name !== '') { return $name; }
		$sum = $this->cleanSummaryText((string) ($t['summary'] ?? ''), $home);
		// A summary that's actually machine noise (a leaked caveat / skill preamble from
		// an older tombstone) is not a title — treat it as empty so we fall back.
		if (stripos($sum, 'Caveat: The messages below') === 0 || stripos($sum, 'Base directory for this skill:') === 0) { $sum = ''; }
		$tab = $this->stripGlyph((string) ($t['tab_title'] ?? ''));
		$goodTab = ($tab !== '' && $tab !== 'Terminal');
		$isSlashSummary = $sum !== '' && $sum[0] === '/';
		if (($sum === '' || ($isSlashSummary && (!$this->isSlashCommand($sum) || !$this->isBareDirectoryTab($t, $tab)))) && $goodTab) { return $tab; }
		if ($sum !== '') { return $sum; }
		if ($goodTab) { return $tab; }
		$ws = trim((string) ($t['workspace_title'] ?? ''));
		return $ws !== '' ? $ws : '(untitled)';
	}

	/** A slash command's first token has one leading slash, unlike an absolute path. */
	private function isSlashCommand(string $summary): bool {
		$first = preg_split('/\\s+/', trim($summary), 2)[0] ?? '';
		return (bool) preg_match('#^/[^/\\s]+$#', $first);
	}

	/** A generic tab title is useful only as a fallback when it names the cwd itself. */
	private function isBareDirectoryTab(array $t, string $tab): bool {
		$cwd = rtrim((string) ($t['cwd'] ?? ''), '/');
		return $cwd !== '' && basename($cwd) === $tab;
	}

	/** PURE. Home→~, then elide middle components with … so the result fits $max. */
	public function shortenCwd(string $cwd, string $home, int $max): string {
		$cwd = rtrim($cwd, '/');
		if ($cwd === '' || $max <= 0) { return ''; }
		if ($home !== '' && ($cwd === $home || strncmp($cwd, $home . '/', strlen($home) + 1) === 0)) {
			$cwd = '~' . substr($cwd, strlen($home));
		}
		if (mb_strlen($cwd) <= $max) { return $cwd; }

		$abs    = ($cwd[0] === '/');
		$comps  = array_values(array_filter(explode('/', $cwd), fn($p) => $p !== ''));
		$prefix = $abs ? '' : (string) array_shift($comps); // '' (leading /) or '~'/first comp
		$tail   = [];
		for ($i = count($comps) - 1; $i >= 0; $i--) {
			$try = $prefix . '/…/' . implode('/', array_merge([$comps[$i]], $tail));
			if (mb_strlen($try) <= $max) { array_unshift($tail, $comps[$i]); }
			else { break; }
		}
		if ($tail) { return $prefix . '/…/' . implode('/', $tail); }
		return $this->ellipsizeLeft($cwd, $max); // nothing fits with prefix → keep the tail
	}

	/**
	 * PURE. One tombstone entry as display lines that never exceed $width and never
	 * wrap. Returns ['primary'=>string, 'secondary'=>?string]. Wide terminals get a
	 * single line (id · title · cwd · date); below the threshold it stacks the title on
	 * line 1 and dim cwd·date on line 2 — one consistent shape for grouped & loose.
	 *
	 * $marker is an optional glyph column between the id and the title, used by search
	 * to flag which members of a plot actually matched. It's budgeted into the width, so
	 * passing a single space for the unmatched siblings keeps a plot's titles aligned.
	 * Empty (the default, i.e. ls) emits no column at all.
	 */
	public function lsEntryLines(array $t, int $width, string $home, int $indent = 0, string $marker = ''): array {
		$id    = substr((string) $t['session_id'], 0, 8);
		$date  = substr((string) ($t['buried_at'] ?? ''), 0, 10);
		$title = $this->titleizeSummary($t, $home);
		$cwd   = (string) ($t['cwd'] ?? '');
		$pad   = str_repeat(' ', $indent);
		// `candidates` already tags live codex rows "[codex]"; a BURIED one was
		// indistinguishable from a Claude headstone. Folded into $marker rather than the
		// title so the existing width arithmetic covers it and lines still fit.
		$tag   = $this->tombstoneAgent($t) === 'codex' ? '[codex] ' : '';
		$tag  .= isset($t['note']) ? self::NOTE_MARK . ' ' : '';
		$mark  = ($marker === '' ? '' : $marker . ' ') . $tag;
		$desc  = trim((string) ($t['description'] ?? ''));
		// Under the title, aligned with it (past the id column). Not through ellipsizeText
		// with the pad attached: it trims leading whitespace.
		$dtPad  = str_repeat(' ', $indent + 10);
		$detail = $desc === '' ? null : $dtPad . $this->ellipsizeText($desc, max(8, $width - mb_strlen($dtPad)));
		$mw    = mb_strlen($mark);
		$STACK_BELOW = 100;

		if ($width >= $STACK_BELOW) {
			$avail = $width - $indent - 8 - 6 - $mw - strlen($date); // id + three 2-space gaps + marker + date
			if ($avail >= 24) {
				$cwdMax   = min(40, intdiv($avail, 2));
				$shortCwd = $this->shortenCwd($cwd, $home, $cwdMax);
				$titleTxt = $this->ellipsizeText($title, $avail - mb_strlen($shortCwd));
				return ['primary' => $pad . $id . '  ' . $mark . $titleTxt . '  ' . $shortCwd . '  ' . $date, 'secondary' => null, 'detail' => $detail];
			}
		}

		// Stacked: bright title line + dim, indented cwd·date line. (Do NOT run the
		// secondary through ellipsizeText — it trims the leading indent; the fields are
		// already sized to fit within $width here.)
		$titleTxt  = $this->ellipsizeText($title, $width - $indent - 8 - 2 - $mw);
		$primary   = $pad . $id . '  ' . $mark . $titleTxt;
		$dPad      = str_repeat(' ', $indent + 2);
		$cwdMax    = $width - mb_strlen($dPad) - 3 - strlen($date);
		$shortCwd  = $this->shortenCwd($cwd, $home, max(0, $cwdMax));
		$secondary = $dPad . ($shortCwd !== '' ? $shortCwd . ' · ' : '') . $date;
		return ['primary' => $primary, 'secondary' => $secondary, 'detail' => $detail];
	}

	/** PURE. Group header line, truncated to $width. */
	public function groupHeaderLine(string $title, int $count, string $date, int $width): string {
		$meta = sprintf('  (%d session%s)  %s', $count, $count === 1 ? '' : 's', $date);
		$titleMax = $width - 2 - mb_strlen($meta); // "▸ "
		return '▸ ' . $this->ellipsizeText($title, max(4, $titleMax)) . $meta;
	}

	public function listTombstones(): void {
		$this->printTombstones(false);
	}

	public function listTombstonesJson(): void {
		$this->printTombstones(true);
	}

	protected function printTombstones(bool $json): void {
		$tombs = $this->tombstones();
		if (!$tombs) {
			if ($json) { echo json_encode(['workspaces' => [], 'sessions' => []], JSON_PRETTY_PRINT) . "\n"; return; }
			$this->cli->msg('Graveyard is empty.', 'yellow'); return;
		}
		usort($tombs, fn($a, $b) => strcmp($b['buried_at'] ?? '', $a['buried_at'] ?? ''));
		if ($json) { echo json_encode($this->lsJson($tombs), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"; return; }

		$w    = $this->termWidth();
		$home = getenv('HOME') ?: '';
		[$groups, $loose] = $this->groupTombstones($tombs);

		foreach ($groups as $gid => $members) {
			$title = $members[0]['group_title'] ?? '(workspace)';
			$date  = substr($members[0]['buried_at'] ?? '', 0, 10);
			$this->cli->msg($this->groupHeaderLine($title, count($members), $date, $w), 'green');
			$this->cli->msg('  ↻ graveyard resurrect --workspace ' . substr($gid, 0, 8), 'blue');
			foreach ($members as $t) { $this->printLsEntry($t, $w, $home, 4); }
		}
		if ($groups && $loose) { $this->cli->msg(''); }
		foreach ($loose as $t) { $this->printLsEntry($t, $w, $home, 0); }
	}

	protected function printLsEntry(array $t, int $width, string $home, int $indent, string $marker = ''): void {
		// A resurrected session keeps its tombstone, so distinguish "buried" from
		// "archived but running again" rather than implying it is still down.
		if (!empty($t['live'])) {
			$marker = trim($marker . ' ↑') ;
		}
		$lines = $this->lsEntryLines($t, $width, $home, $indent, $marker);
		$this->cli->msg($lines['primary']);
		if ($lines['secondary'] !== null) { $this->cli->msg($lines['secondary'], 'cyan'); }
		if ($lines['detail'] !== null) { $this->cli->msg($lines['detail']); }
	}

	/** PURE: split tombstones into [group_id => members[], loose[]], preserving order. */
	public function groupTombstones(array $tombs): array {
		$groups = [];
		$loose  = [];
		foreach ($tombs as $t) {
			$gid = $t['group_id'] ?? null;
			if ($gid) { $groups[$gid][] = $t; }
			else { $loose[] = $t; }
		}
		foreach ($groups as &$members) {
			usort($members, fn($a, $b) => ($a['group_pos'] ?? 0) <=> ($b['group_pos'] ?? 0));
		}
		unset($members);
		return [$groups, $loose];
	}


	/**
	 * Search buried tombstones by a case-insensitive term across the human-meaningful
	 * metadata (workspace_title/tab_title/cwd/summary) plus the title of the workspace a
	 * session was buried with. group_title is in there because a plot's own name is
	 * stamped at the bury and can differ from every member's per-session titles — without
	 * it, a workspace is unfindable by its name. With $fullText, also grep the rendered
	 * transcript body for tombstones whose metadata didn't already match.
	 *
	 * Each hit is stamped with `match_scope`: 'session' when the term hit that session's
	 * own fields (tab_title/cwd/summary, or the transcript) and 'group' when only the
	 * plot-level ones did (group_title/workspace_title — for a grouped session those name
	 * the workspace, not the session, and every member carries them). So a plot named for
	 * the term surfaces whole, and display can still tell which member you actually meant.
	 * A loose session has no plot, so its workspace_title counts as its own. Sorted
	 * newest-first (buried_at desc).
	 */
	public function searchTombstones(string $term, bool $fullText = false): array {
		$needle = mb_strtolower(trim($term));
		$tombs  = $this->tombstones();
		$hits   = [];
		foreach ($tombs as $t) {
			if ($needle === '') { continue; }
			$grouped = !empty($t['group_id']);
			$own = mb_strtolower(implode(' ', array_merge(
				$grouped ? [] : [(string) ($t['workspace_title'] ?? '')],
				[
					(string) ($t['tab_title'] ?? ''),
					(string) ($t['cwd'] ?? ''),
					(string) ($t['summary'] ?? ''),
					(string) ($t['name'] ?? ''),
					(string) ($t['description'] ?? ''),
					(string) ($t['note'] ?? ''),
				]
			)));
			if (str_contains($own, $needle)) { $hits[] = $t + ['match_scope' => 'session']; continue; }

			$plot = $grouped
				? mb_strtolower(implode(' ', [(string) ($t['group_title'] ?? ''), (string) ($t['workspace_title'] ?? ''), (string) ($t['plot_note'] ?? '')]))
				: '';
			if (trim($plot) !== '' && str_contains($plot, $needle)) { $hits[] = $t + ['match_scope' => 'group']; continue; }

			if ($fullText) {
				// ensureTranscript, not transcriptPath: a codex archive is a raw rollout until
				// something renders it, and a body nobody rendered is a body nobody can grep.
				$tp = $this->ensureTranscript($t);
				if (is_file($tp) && $this->fileContains($tp, $needle)) { $hits[] = $t + ['match_scope' => 'session']; }
			}
		}
		usort($hits, fn($a, $b) => strcmp($b['buried_at'] ?? '', $a['buried_at'] ?? ''));
		return $hits;
	}

	/** Streamed case-insensitive substring scan, preserving chunk overlap for line breaks. */
	protected function fileContains(string $path, string $needleLower): bool {
		$h = @fopen($path, 'r');
		if (!$h) { return false; }
		$found = false;
		$tail = '';
		$overlap = max(0, strlen($needleLower) - 1);
		while (($chunk = fread($h, 8192)) !== false && $chunk !== '') {
			$scan = $tail . $chunk;
			if (str_contains(mb_strtolower($scan), $needleLower)) { $found = true; break; }
			$tail = $overlap ? substr($scan, -$overlap) : '';
		}
		fclose($h);
		return $found;
	}

	/**
	 * PURE: a search hit reduced to the stable JSON-friendly field set. Pass $matched to
	 * append the flag search uses when a row is a plot sibling that rode along unmatched;
	 * omit it (ls, and the legacy flat search rows) to keep the original key set.
	 */
	public function searchRowJson(array $t, ?bool $matched = null): array {
		$row = [
			'session_id'      => $t['session_id'] ?? '',
			'workspace_title' => $t['workspace_title'] ?? '',
			'tab_title'       => $t['tab_title'] ?? '',
			'cwd'             => $t['cwd'] ?? '',
			'summary'         => $t['summary'] ?? '',
			'buried_at'       => $t['buried_at'] ?? '',
			'last_active'     => $t['last_active'] ?? null,
			// Which agent this session belongs to. Structured output is a VIEW (AGENTS.md):
			// a codex row was indistinguishable from a Claude one here — only `live_agent`
			// said so, and only while the session happened to be running.
			'agent'           => $this->tombstoneAgent($t),
			// resurrect keeps the tombstone so it can be resurrected again, so a row can
			// describe a session that is running right now. Say which.
			'live'            => (bool) ($t['live'] ?? false),
		];
		if (!empty($t['live_agent'])) { $row['live_agent'] = $t['live_agent']; }
		// Only when present, so a row without them keeps its exact original shape.
		if (trim((string) ($t['description'] ?? '')) !== '') {
			$row['description']       = $t['description'];
			$row['description_model'] = $t['description_model'] ?? null;
		}
		if (isset($t['note'])) { $row['note'] = $t['note']; }
		// What this archive could NOT preserve. Structured output is a VIEW: a fact the
		// text path warns about and the JSON omits is the same bug in machine-readable
		// form. Only emitted when true, so every other row keeps its exact shape.
		if ($this->agentOptsUnknownWarning($t) !== null) { $row['agent_opts_unknown'] = true; }
		if ($matched !== null) { $row['matched'] = $matched; }
		return $row;
	}

	/**
	 * PURE. Promote search hits from a flat session list to the same grouped view ls
	 * shows: any hit that belongs to a buried workspace pulls in its WHOLE plot, because
	 * the plot is the resurrect unit — you want the siblings and the group id, not one
	 * orphaned row. Returns
	 *   ['workspaces' => [['group_id','title','buried_at','sessions'=>members (group_pos
	 *                      order), 'matched'=>[session_id => true]]],
	 *    'sessions'   => loose hits (newest-first, as given)]
	 * Plots sort newest-first by their newest member; $hits order is otherwise preserved.
	 */
	public function expandSearchHits(array $hits, array $allTombs): array {
		$matchedIds = [];
		$groupIds   = [];
		$loose      = [];
		foreach ($hits as $t) {
			// A member that only matched via its plot's shared title isn't what you were
			// looking for — it rides along like any other sibling, unflagged.
			if (($t['match_scope'] ?? 'session') !== 'group') {
				$matchedIds[(string) ($t['session_id'] ?? '')] = true;
			}
			$gid = $t['group_id'] ?? null;
			if ($gid) { $groupIds[$gid] = true; }
			else { $loose[] = $t; }
		}

		$workspaces = [];
		foreach (array_keys($groupIds) as $gid) {
			$members = array_values(array_filter($allTombs, fn($t) => ($t['group_id'] ?? null) === $gid));
			usort($members, fn($a, $b) => ($a['group_pos'] ?? 0) <=> ($b['group_pos'] ?? 0));
			if (!$members) { continue; }
			$matched = [];
			$newest  = '';
			foreach ($members as $m) {
				$sid = (string) ($m['session_id'] ?? '');
				if (isset($matchedIds[$sid])) { $matched[$sid] = true; }
				$at = (string) ($m['buried_at'] ?? '');
				if (strcmp($at, $newest) > 0) { $newest = $at; }
			}
			$workspaces[] = [
				'group_id'  => $gid,
				'title'     => $members[0]['group_title'] ?? '',
				'buried_at' => substr((string) ($members[0]['buried_at'] ?? ''), 0, 10),
				'newest'    => $newest,
				'sessions'  => $members,
				'matched'   => $matched,
			];
		}
		usort($workspaces, fn($a, $b) => strcmp($b['newest'], $a['newest']));

		return ['workspaces' => $workspaces, 'sessions' => $loose];
	}

	/**
	 * PURE. search --json: the same {workspaces,sessions} shape as ls --json, so one
	 * consumer handles both, plus a `matched` flag on every session row.
	 */
	public function searchJson(array $hits, array $allTombs): array {
		$grouped = $this->expandSearchHits($hits, $allTombs);
		$out     = ['workspaces' => [], 'sessions' => []];
		foreach ($grouped['workspaces'] as $ws) {
			$out['workspaces'][] = $this->withPlotNote([
				'group_id' => $ws['group_id'],
				'title'    => $ws['title'],
				'sessions' => array_map(
					fn($t) => $this->searchRowJson($t, isset($ws['matched'][(string) ($t['session_id'] ?? '')])),
					$ws['sessions']
				),
			], $ws['sessions']);
		}
		$out['sessions'] = array_map(fn($t) => $this->searchRowJson($t, true), $grouped['sessions']);
		return $out;
	}

	public function resolveTombstone(string $prefix): ?array {
		$tombs = $this->readIndex()['tombstones'] ?? [];
		$matches = array_values(array_filter($tombs, fn($t) => str_starts_with($t['session_id'], $prefix)));
		if (count($matches) === 1) { return $matches[0]; }
		if (count($matches) > 1) {
			$this->cli->err("Ambiguous id '{$prefix}' — matches " . count($matches) . " tombstones:");
			foreach ($matches as $m) { $this->cli->msg('  ' . substr($m['session_id'], 0, 12) . '  ' . $m['summary']); }
		}
		return null;
	}

	/**
	 * Resolve a buried tombstone by fuzzy reference: exact session-id, unique session-id
	 * prefix, OR a workspace/tab title substring (case-insensitive) — the same resolution
	 * order as the live-session matchIdentifier(). Returns a result shape (no side-channel
	 * state): ['match' => ?tombstone, 'candidates' => tombstones[] (the ambiguous set),
	 * 'ambiguous' => bool]. Ambiguity is reported and yields match=null, never auto-picked.
	 */
	public function resolveTombstoneFuzzy(string $ref): array {
		$none = ['match' => null, 'candidates' => [], 'ambiguous' => false];
		$tombs = $this->readIndex()['tombstones'] ?? [];
		if (!$tombs || $ref === '') { return $none; }

		// 1) exact session-id
		$exact = array_values(array_filter($tombs, fn($t) => ($t['session_id'] ?? null) === $ref));
		if (count($exact) === 1) { return ['match' => $exact[0], 'candidates' => [], 'ambiguous' => false]; }

		// 2) unique session-id prefix (explicit so prefix wins over title, stays backward-compatible)
		$prefix = array_values(array_filter($tombs, fn($t) => str_starts_with((string) ($t['session_id'] ?? ''), $ref)));
		if (count($prefix) === 1) { return ['match' => $prefix[0], 'candidates' => [], 'ambiguous' => false]; }
		if (count($prefix) > 1) {
			return ['match' => null, 'candidates' => $prefix, 'ambiguous' => true];
		}

		// 3) title substring via the shared matcher (workspace_title/tab_title)
		$byTitle = $this->matchIdentifier($tombs, $ref);
		if (count($byTitle) === 1) { return ['match' => $byTitle[0], 'candidates' => [], 'ambiguous' => false]; }
		if (count($byTitle) > 1) {
			return ['match' => null, 'candidates' => $byTitle, 'ambiguous' => true];
		}

		return $none;
	}

	/** Convenience: the matched tombstone, or null when none/ambiguous. */
	public function findTombstone(string $ref): ?array {
		return $this->resolveTombstoneFuzzy($ref)['match'];
	}

	protected function reportAmbiguousTombstones(string $ref, array $matches): void {
		$this->cli->msg("'{$ref}' is ambiguous — matches " . count($matches) . ' buried session(s):', 'yellow');
		foreach ($matches as $m) {
			$this->cli->msg(sprintf(
				'  %s  %-24.24s  %.40s  %s',
				substr((string) $m['session_id'], 0, 8),
				$m['workspace_title'] ?? '',
				$m['tab_title'] ?? '',
				substr((string) ($m['buried_at'] ?? ''), 0, 10)
			));
		}
	}

	public function printSearch(string $term, bool $json, bool $fullText): void {
		$hits = $this->searchTombstones($term, $fullText);
		// Siblings too, so a plot member that rode along unmatched carries the same
		// annotations (liveness, notes) as the hit beside it.
		$all  = $this->tombstones();
		if ($json) {
			echo json_encode($this->searchJson($hits, $all), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
			return;
		}
		if (!$hits) { $this->cli->msg("No buried sessions match '{$term}'.", 'yellow'); return; }

		$w       = $this->termWidth();
		$home    = getenv('HOME') ?: '';
		$grouped = $this->expandSearchHits($hits, $all);

		foreach ($grouped['workspaces'] as $ws) {
			$title = $ws['title'] !== '' ? $ws['title'] : '(workspace)';
			$this->cli->msg($this->groupHeaderLine($title, count($ws['sessions']), $ws['buried_at'], $w), 'green');
			$this->cli->msg('  ↻ graveyard resurrect --workspace ' . substr((string) $ws['group_id'], 0, 8), 'blue');
			foreach ($ws['sessions'] as $t) {
				$hit = isset($ws['matched'][(string) ($t['session_id'] ?? '')]);
				$this->printLsEntry($t, $w, $home, 4, $hit ? self::MATCH_MARK : ' ');
			}
		}
		if ($grouped['workspaces'] && $grouped['sessions']) { $this->cli->msg(''); }
		foreach ($grouped['sessions'] as $t) { $this->printLsEntry($t, $w, $home, 0); }
	}

	public function showTombstone(string $prefix): void {
		$res = $this->resolveTombstoneFuzzy($prefix);
		$t = $res['match'];
		if (!$t) {
			if ($res['ambiguous']) { $this->cli->exitErr("'{$prefix}' is ambiguous — narrow it or pass a full session-id."); }
			$this->cli->exitErr("No buried session matches '{$prefix}'.");
		}
		$path = $this->ensureTranscript($t);
		if (!is_file($path)) { $this->cli->exitErr("Transcript missing: {$path}"); }
		$editor = trim((string) shell_exec('command -v code 2>/dev/null'));
		if ($editor) { shell_exec('code -r ' . escapeshellarg($path)); }
		else { $ed = getenv('EDITOR') ?: 'vi'; $this->cli->runCommand($ed . ' ' . escapeshellarg($path)); }
		$this->cli->successMsg("Opened {$path}");
	}

	# =========================================================================
	# graveyard serve (dotfiles-vn5.1): PHP built-in server + tiny JSON API,
	# progressively enhancing index.html's copy-command UI into live mutation.
	# =========================================================================

	/**
	 * PURE-ish (fs mutations only, no HTTP/socket I/O). Handle one JSON API
	 * request for the router `php -S` runs. Never shells out with user input —
	 * ids are resolved fuzzily against the current store, same as the CLI
	 * verbs, before any mutation touches disk. Returns ['status'=>int,'body'=>array].
	 */
	public function handleApi(string $method, string $path, array $body): array {
		if ($method !== 'POST') {
			return ['status' => 405, 'body' => ['ok' => false, 'error' => 'method not allowed']];
		}
		if ($path !== '/api/rename' && $path !== '/api/delete' && $path !== '/api/summarize') {
			return ['status' => 404, 'body' => ['ok' => false, 'error' => 'not found']];
		}

		$scope = (string) ($body['scope'] ?? '');
		$id    = (string) ($body['id'] ?? '');
		if ($scope !== 'session' && $scope !== 'group') {
			return ['status' => 400, 'body' => ['ok' => false, 'error' => "invalid scope '{$scope}'"]];
		}

		if ($path === '/api/summarize') {
			return $this->apiSummarize($scope, $id);
		}

		if ($path === '/api/rename') {
			$name = trim((string) ($body['name'] ?? ''));
			if ($name === '') {
				return ['status' => 400, 'body' => ['ok' => false, 'error' => 'name required']];
			}
			if ($scope === 'session') {
				$t = $this->resolveTombstoneFuzzy($id)['match'];
				if (!$t) { return ['status' => 404, 'body' => ['ok' => false, 'error' => 'session not found']]; }
				$this->setSessionName((string) $t['session_id'], $name);
			} else {
				$m = $this->resolveGroup($id);
				if (!$m) { return ['status' => 404, 'body' => ['ok' => false, 'error' => 'group not found']]; }
				$this->setGroupName((string) $m['group_id'], $name);
			}
			return ['status' => 200, 'body' => ['ok' => true, 'name' => $name]];
		}

		if ($path === '/api/delete') {
			if ($scope === 'session') {
				$t = $this->resolveTombstoneFuzzy($id)['match'];
				if (!$t) { return ['status' => 404, 'body' => ['ok' => false, 'error' => 'session not found']]; }
				$this->purgeSession((string) $t['session_id']);
			} else {
				$m = $this->resolveGroup($id);
				if (!$m) { return ['status' => 404, 'body' => ['ok' => false, 'error' => 'group not found']]; }
				$this->purgeGroup((string) $m['group_id']);
			}
			return ['status' => 200, 'body' => ['ok' => true]];
		}

		return ['status' => 404, 'body' => ['ok' => false, 'error' => 'not found']]; // unreachable: guarded above
	}

	/**
	 * I/O (read-only). The human notes a summary should weigh: the plot's note, then the
	 * session's own — the more specific one last, where a small model weighs it most.
	 */
	protected function summaryNotes(array $t): string {
		$parts = [];
		$gid   = (string) ($t['group_id'] ?? '');
		if ($gid !== '' && is_file($this->noteGroupPath($gid))) {
			$parts[] = "Notes on the whole plot (workspace) it belongs to:\n" . trim((string) file_get_contents($this->noteGroupPath($gid)));
		}
		$own = $this->noteSessionPath((string) ($t['session_id'] ?? ''));
		if (is_file($own)) {
			$parts[] = ($parts ? "Notes on this session:\n" : '') . trim((string) file_get_contents($own));
		}
		return implode("\n\n", $parts);
	}

	/**
	 * I/O. The page's summarize button: describe one session with a local model and
	 * save the description. The TITLE is returned but never applied — the page offers
	 * it as a suggestion, since a small model's name should not replace one the person
	 * chose without them seeing it first.
	 */
	protected function apiSummarize(string $scope, string $id): array {
		if ($scope !== 'session') {
			return ['status' => 400, 'body' => ['ok' => false, 'error' => 'only a session can be summarized']];
		}
		$t = $this->resolveTombstoneFuzzy($id)['match'];
		if (!$t) { return ['status' => 404, 'body' => ['ok' => false, 'error' => 'session not found']]; }

		$sid = (string) $t['session_id'];
		$tp  = $this->ensureTranscript($t);
		if (!is_file($tp)) {
			return ['status' => 422, 'body' => ['ok' => false, 'error' => 'no transcript is archived for this session']];
		}

		$r = $this->summarizer()->summarizeSession((string) file_get_contents($tp), null, $this->summaryNotes($t));
		if ($r['error'] !== null) {
			$status = $r['errorType'] === 'input' ? 422 : 502;
			$error  = $r['errorType'] === 'transport'
				? "Could not reach Ollama ({$r['error']}). Is it running?"
				: (string) $r['error'];
			return ['status' => $status, 'body' => ['ok' => false, 'error' => $error, 'model' => $r['model']]];
		}

		$this->setSessionDescription($sid, (string) $r['text'], $r['model']);
		return ['status' => 200, 'body' => [
			'ok'          => true,
			'title'       => $r['title'],
			'description' => $r['text'],
			'model'       => $r['model'],
			'duration_ms' => $r['durationMs'],
		]];
	}

	/**
	 * Verb. Boot PHP's built-in server rooted at the store, serving index.html +
	 * page-data/ as static files plus the JSON API (via bin/graveyard_router.php)
	 * for live rename/delete. BIND is always 127.0.0.1 (the Host header used for
	 * display/open doesn't affect what the server accepts connections on). The
	 * browser is opened at a pretty `http://<host>:<port>/` — default host
	 * `graveyard.localhost`, which every modern browser resolves to 127.0.0.1
	 * with zero config (the *.localhost TLD is reserved for loopback, RFC 6761)
	 * — no /etc/hosts edit, no sudo. CLI tools (curl etc.) may not resolve
	 * *.localhost via the OS resolver, so the plain IP URL is also printed as a
	 * fallback. Regenerates the page first so it's fresh, then blocks until the
	 * server exits (Ctrl+C).
	 */
	public function serve(int $port = 8787, string $host = 'graveyard.localhost'): string {
		return $this->page(false, $port, $host);
	}

	# =========================================================================
	# graveyard page (dotfiles-06t): serve-only. `page` ensures the loopback
	# server is up (spawn detached / reuse via a persisted port) and opens the
	# URL; `page --no-open` prints it; `serve` is a quiet alias. The page is
	# rendered FRESH per request by bin/graveyard_router.php — nothing is
	# written to the store, so a just-buried session shows up on refresh.
	# =========================================================================

	const SERVE_WORKERS = 4;

	/** Where the running-server state (port/pid/url) is persisted. */
	public function serveStatePath(): string { return $this->storeRoot() . '/.serve.json'; }

	/** TRUE if something is accepting TCP connections on 127.0.0.1:$port. */
	protected function serverListening(int $port): bool {
		$fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
		if ($fp) { fclose($fp); return true; }
		return false;
	}

	/**
	 * I/O. One-time cleanup of the pre-serve-only artifacts: the static
	 * index.html snapshot (the stale-page bug) and the page-data/*.js dir (the
	 * router renders transcripts on demand now). Safe to call repeatedly.
	 */
	protected function cleanStaticArtifacts(): void {
		@unlink($this->pageFilePath());
		$dir = $this->pageDataDir();
		if (is_dir($dir)) {
			foreach (glob($dir . '/*.js') ?: [] as $f) { @unlink($f); }
			@rmdir($dir);
		}
	}

	/**
	 * Absolute path to the `php -S` router script. It lives in bin/ (executed by
	 * the server), while this class lives in src/ — so it is one level up from
	 * __DIR__, NOT beside it. Resolving it wrong makes `graveyard page`/`serve`
	 * fail at request time with "Failed opening required .../src/graveyard_router.php".
	 */
	public function routerPath(): string {
		return dirname(__DIR__) . '/bin/graveyard_router.php';
	}

	/**
	 * I/O. Ensure a loopback server is running and return its pretty URL. Reuses
	 * a healthy one recorded in serveStatePath() (so bookmarks survive re-runs on
	 * the same port); otherwise spawns `php -S` detached (nohup, survives this
	 * CLI exiting), waits until it accepts connections, and persists its port/pid.
	 * BIND is always 127.0.0.1; the *.localhost host is only for a pretty,
	 * zero-config URL (RFC 6761 reserves it for loopback). $portExplicit means the
	 * caller passed --port, so honor it over any persisted port.
	 */
	public function ensureServer(int $port, string $host, bool $portExplicit = false): array {
		$state = [];
		if (is_file($this->serveStatePath())) {
			$decoded = json_decode((string) @file_get_contents($this->serveStatePath()), true);
			if (is_array($decoded)) { $state = $decoded; }
		}
		$statePort = (int) ($state['port'] ?? 0);

		// Reuse a healthy server on the persisted port (unless --port overrides it).
		if (!$portExplicit && $statePort > 0 && $this->serverListening($statePort)) {
			$stateHost = (string) ($state['host'] ?? $host);
			return ['url' => "http://{$stateHost}:{$statePort}/", 'port' => $statePort, 'reused' => true];
		}

		$spawnPort = (!$portExplicit && $statePort > 0) ? $statePort : $port;
		if ($this->serverListening($spawnPort)) {
			// Already up (e.g. persisted pid died but the listener lives) — reuse it.
			$this->writeServeState($spawnPort, $host, 0);
			return ['url' => "http://{$host}:{$spawnPort}/", 'port' => $spawnPort, 'reused' => true];
		}

		$this->cleanStaticArtifacts();
		$root   = $this->storeRoot();
		$router = $this->routerPath();
		$log    = $root . '/.serve.log';
		// Workers, so a summarize request (a local model: seconds to a minute and a half)
		// doesn't stall every other request behind it on a single-threaded `php -S`.
		$serve  = sprintf('php -S 127.0.0.1:%d -t %s %s', $spawnPort, escapeshellarg($root), escapeshellarg($router));
		$spawn  = sprintf('PHP_CLI_SERVER_WORKERS=%d nohup %s > %s 2>&1 & echo $!', self::SERVE_WORKERS, $serve, escapeshellarg($log));
		$pid    = (int) trim((string) shell_exec('sh -c ' . escapeshellarg($spawn)));

		for ($i = 0; $i < 30; $i++) {
			if ($this->serverListening($spawnPort)) { break; }
			usleep(100000); // 100ms, up to ~3s
		}
		if (!$this->serverListening($spawnPort)) {
			$this->cli->exitErr("Could not start the graveyard server on port {$spawnPort} (see {$log}).");
		}
		$this->writeServeState($spawnPort, $host, $pid);
		return ['url' => "http://{$host}:{$spawnPort}/", 'port' => $spawnPort, 'reused' => false, 'pid' => $pid];
	}

	/** I/O. Persist the running-server descriptor for reuse across re-runs. */
	protected function writeServeState(int $port, string $host, int $pid): void {
		@file_put_contents($this->serveStatePath(), json_encode([
			'port' => $port, 'host' => $host, 'pid' => $pid,
			'url' => "http://{$host}:{$port}/", 'started_at' => gmdate('Y-m-d\TH:i:s\Z'),
		], JSON_PRETTY_PRINT));
	}

	/**
	 * Verb. `graveyard page`: ensure the loopback server is up (spawn/reuse) and
	 * open the fresh page in the browser. `--no-open` (and the `serve` alias) skip
	 * opening and just print the URL. Returns the URL. Does NOT block — the server
	 * runs detached in the background and is reused by later invocations.
	 */
	public function page(bool $openInBrowser = true, int $port = 8787, string $host = 'graveyard.localhost', bool $portExplicit = false): string {
		$info = $this->ensureServer($port, $host, $portExplicit);
		$url  = (string) $info['url'];
		$ip   = "http://127.0.0.1:{$info['port']}/";

		$verb = $info['reused'] ? 'Reusing the graveyard server' : 'Serving the graveyard';
		$this->cli->successMsg("{$verb} at {$url}");
		if ($url !== $ip) {
			$this->cli->msg("  (if that host doesn't resolve, use {$ip})", 'yellow');
		}

		if ($openInBrowser) {
			$opener = PHP_OS_FAMILY === 'Darwin' ? 'open' : 'xdg-open';
			if (trim((string) shell_exec('command -v ' . $opener . ' 2>/dev/null')) !== '') {
				shell_exec($opener . ' ' . escapeshellarg($url) . ' >/dev/null 2>&1 &');
			} else {
				$this->cli->msg("No '{$opener}' on PATH — open {$url} manually.", 'yellow');
			}
		}
		return $url;
	}

	# =========================================================================
	# graveyard serve --stop (dotfiles-xr9): shut down the detached loopback
	# server. Reads the persisted descriptor, verifies the recorded pid really
	# is our `php -S` before signalling it (recycled PIDs are never blindly
	# killed), SIGTERMs it, waits for the port to go quiet, and clears state.
	# =========================================================================

	/** I/O (read-only). Parse the persisted server descriptor, or null when missing/unparsable. */
	public function readServeState(): ?array {
		$path = $this->serveStatePath();
		if (!is_file($path)) { return null; }
		$decoded = json_decode((string) @file_get_contents($path), true);
		return is_array($decoded) ? $decoded : null;
	}

	/** TRUE if a process with this pid currently exists (signal-0 probe). */
	protected function pidRunning(int $pid): bool {
		if ($pid <= 0) { return false; }
		if (function_exists('posix_kill')) { return @posix_kill($pid, 0); }
		return trim((string) shell_exec('ps -p ' . (int) $pid . ' -o pid= 2>/dev/null')) !== '';
	}

	/**
	 * TRUE if pid's command line looks like our loopback server on $port. Guards
	 * against killing a recycled PID: a live pid whose command isn't our
	 * `php -S 127.0.0.1:<port>` is treated as "not ours".
	 */
	protected function pidIsOurServer(int $pid, int $port): bool {
		if ($pid <= 0 || !$this->pidRunning($pid)) { return false; }
		$out = (string) shell_exec('ps -p ' . (int) $pid . ' -o command= 2>/dev/null');
		return strpos($out, "php -S 127.0.0.1:{$port}") !== false;
	}

	/** I/O. Find the pid of our loopback server bound to $port, or null. Guards blind kills. */
	protected function findServerPid(int $port): ?int {
		$needle = "php -S 127.0.0.1:{$port}";
		$out    = (string) shell_exec('pgrep -f ' . escapeshellarg($needle) . ' 2>/dev/null');
		$ours   = array_values(array_filter(
			array_map('intval', preg_split('/\s+/', trim($out)) ?: []),
			fn(int $p): bool => $p > 0 && $this->pidIsOurServer($p, $port)
		));
		// Workers match the same command line; the master is the one whose parent isn't ours.
		foreach ($ours as $p) {
			$ppid = (int) trim((string) shell_exec('ps -p ' . $p . ' -o ppid= 2>/dev/null'));
			if (!in_array($ppid, $ours, true)) { return $p; }
		}
		return $ours[0] ?? null;
	}

	/** I/O. The PHP_CLI_SERVER_WORKERS children of our server's master process. */
	protected function workerPids(int $pid, int $port): array {
		$out = (string) shell_exec('pgrep -P ' . (int) $pid . ' 2>/dev/null');
		return array_values(array_filter(
			array_map('intval', preg_split('/\s+/', trim($out)) ?: []),
			fn(int $p): bool => $p > 0 && $this->pidIsOurServer($p, $port)
		));
	}

	/** I/O. Send a signal to a pid. Wrapped for test seams. */
	protected function signalPid(int $pid, int $signal): void {
		if (function_exists('posix_kill')) { @posix_kill($pid, $signal); return; }
		shell_exec('kill -' . (int) $signal . ' ' . (int) $pid . ' 2>/dev/null');
	}

	/**
	 * Verb. `graveyard serve --stop` (and `page --stop`): shut down the detached
	 * loopback server. With no recorded server it's a no-op success — unless a
	 * stray listener holds the port, which is reported and left alone. A recorded
	 * pid is verified to actually be our `php -S <port>` before any signal, so a
	 * recycled PID or a different listener is reported, never killed. SIGTERMs,
	 * waits up to ~2s for the port to go quiet, and clears state on success.
	 * Returns an exit code: 0 on success/no-op, 1 only on genuine failure.
	 */
	public function stopServer(int $port = 8787, bool $portExplicit = false): int {
		$state     = $this->readServeState();
		$statePort = (int) ($state['port'] ?? 0);
		$target    = $portExplicit ? $port : ($statePort > 0 ? $statePort : $port);

		if ($state === null) {
			$this->cli->msg('No graveyard server recorded.', 'yellow');
			if (!$this->serverListening($target)) { return 0; }
			$this->cli->msg("  (something is listening on port {$target}, but graveyard didn't start it — leaving it alone)", 'yellow');
			return 0;
		}

		$pid = (int) ($state['pid'] ?? 0);

		// A recorded pid that is NOT our server → never kill it (recycled PID / other listener).
		if ($pid > 0 && !$this->pidIsOurServer($pid, $target)) {
			if ($this->serverListening($target)) {
				$this->cli->msg("Recorded pid {$pid} is no longer the graveyard server; something else holds port {$target} — leaving it alone.", 'yellow');
			} else {
				@unlink($this->serveStatePath());
				$this->cli->successMsg("No graveyard server running (cleared stale state for port {$target}).");
			}
			return 0;
		}

		// pid==0 (we reused a listener we didn't spawn): only stop it if we can identify it as ours.
		if ($pid <= 0) {
			if (!$this->serverListening($target)) {
				@unlink($this->serveStatePath());
				$this->cli->successMsg("No graveyard server running (cleared stale state for port {$target}).");
				return 0;
			}
			$found = $this->findServerPid($target);
			if ($found === null) {
				$this->cli->msg("A server holds port {$target} but graveyard can't confirm it started it — leaving it alone.", 'yellow');
				return 0;
			}
			$pid = $found;
		}

		$sig = defined('SIGTERM') ? SIGTERM : 15;
		// Workers first: SIGTERM to the master alone orphans them, still holding the port.
		foreach ($this->workerPids($pid, $target) as $worker) { $this->signalPid($worker, $sig); }
		$this->signalPid($pid, $sig);
		for ($i = 0; $i < 20; $i++) {
			if (!$this->serverListening($target)) { break; }
			$this->pauseForPortRelease();
		}
		if ($this->serverListening($target)) {
			$this->cli->err("Sent SIGTERM to pid {$pid} but port {$target} is still listening.");
			return 1;
		}
		@unlink($this->serveStatePath());
		$this->cli->successMsg("Stopped the graveyard server on port {$target}.");
		return 0;
	}

	/** 100ms between port re-checks, up to ~2s. A seam so tests don't sit out the wait. */
	protected function pauseForPortRelease(): void { usleep(100000); }

	/**
	 * I/O (read-only). Render the whole overview page fresh from the CURRENT
	 * store — read the index, sort newest-first, stamp plot positions, and hand
	 * off to pageHtml(). This is the single render path the loopback server
	 * calls per request, so a session buried a moment ago shows up on the next
	 * refresh (no stale index.html snapshot). Never writes anything.
	 */
	public function renderStorePageHtml(): string {
		$tombs = $this->tombstones();
		usort($tombs, fn($a, $b) => strcmp($b['buried_at'] ?? '', $a['buried_at'] ?? ''));
		$tombs = $this->stampPlotPositions($tombs);
		return $this->pageHtml($tombs, gmdate('Y-m-d\TH:i:s\Z'), getenv('HOME') ?: '');
	}

	/**
	 * I/O (read-only). Render one session's transcript as its page-data JS
	 * (window.GYT[id] = "…"), read fresh from the archived transcript on disk.
	 * Returns null when no transcript is archived for the id, so the router can
	 * answer 404 and the modal shows "(no transcript lies here)". Never writes.
	 *
	 * A markdown archive is presented as /export-style TUI text (dotfiles-0p4): the modal
	 * drops this into a `<pre>`, where markdown source reads as a wall of literal `**You:**`
	 * markers with no hanging indents. The FILE stays markdown — `graveyard show` opens it
	 * in an editor that previews it, and full-text search greps the source. Legacy /export
	 * archives are already in this shape and pass through untouched.
	 */
	public function renderTranscriptJs(string $id): ?string {
		if ($id === '') { return null; }
		// Render a codex rollout on demand — the modal said "(no transcript lies here)" for
		// every codex headstone otherwise.
		//
		// Resolved from the session's own meta.json, NOT through tombstones(): `page` and
		// `serve` are store-only verbs that bin/graveyard deliberately does not gate on a
		// cmux ping, and tombstones() annotates liveness by shelling out to cmux/lsof/ps.
		// Going through it made the page server require a running cmux to show a transcript.
		// No annotation is involved in fetching one record, so the store copy is the right
		// source here — the lock-step rule is about views of the COLLECTION not diverging.
		$tp = $this->transcriptPath($id);
		if (!is_file($tp)) {
			$t = $this->sessionMeta($id);
			if ($t !== null) { $tp = $this->ensureTranscript($t); }
		}
		if (!is_file($tp)) { return null; }
		$text = (new Helpers\TuiTranscript())->fromMarkdown((string) file_get_contents($tp));
		return $this->pageTranscriptJs($id, $text);
	}

	/**
	 * PURE. A transcript as an injectable page-data JS file: assigns window.GYT[id].
	 * json_encode does the string escaping; JSON_HEX_TAG prevents a transcript
	 * containing "</script>" from breaking out of the script block, and
	 * INVALID_UTF8_SUBSTITUTE keeps mangled bytes from failing the encode.
	 */
	public function pageTranscriptJs(string $id, string $text): string {
		return 'window.GYT=window.GYT||{};GYT['
			. json_encode($id)
			. ']='
			. json_encode($text, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
			. ';';
	}

	/**
	 * PURE. A family plot's accent hue, derived deterministically from the group
	 * id: the same family always wears the same color across regenerations.
	 * Picks from a muted palette of well-separated hues (used via CSS
	 * --plot-hue for the fence, legend, and a faint bg tint).
	 */
	public function plotHue(string $groupId): int {
		$palette = [30, 60, 95, 160, 205, 255, 300, 345];
		return $palette[crc32($groupId) % count($palette)];
	}

	/**
	 * PURE. How many columns a family plot lays its members across — its "shape".
	 * Derived from the group id + a per-page seed (the generation stamp), so the
	 * arrangement is stable within a page but shuffles across regenerations:
	 * sometimes a single row (cols = n), sometimes a stack (1), sometimes a
	 * square/rectangle in between. Always 1..n. Singletons are always 1 column.
	 */
	public function plotColumns(string $groupId, int $memberCount, string $seed): int {
		if ($memberCount <= 1) { return 1; }
		$cands = array_values(array_unique([1, 2, (int) ceil(sqrt($memberCount)), $memberCount]));
		sort($cands);
		$pick = $cands[crc32($groupId . '|' . $seed) % count($cands)];
		return max(1, min($pick, $memberCount));
	}

	/** Number of headstone "crown" shapes (top silhouettes) defined in the page CSS. */
	public const STONE_CROWNS = 6;

	/**
	 * PURE. Which crown shape a headstone wears — its top silhouette (rounded
	 * arch, gothic bevel, squircle, scoop, …). Derived from the session id so a
	 * grave keeps the same headstone across regenerations. Bottom stays square
	 * (the stone is buried). Returns 0..STONE_CROWNS-1 → CSS class crown-N.
	 */
	public function stoneCrown(string $sessionId): int {
		return crc32($sessionId) % self::STONE_CROWNS;
	}

	/**
	 * PURE. Whether a headstone should wear a "cracked" (chipped) silhouette —
	 * decided deterministically from its title. Sessions whose work was about a
	 * bug/fix/failure/error/breakage get a fractured top edge, so trouble reads
	 * at a glance and stays stable across regenerations (no per-render random).
	 */
	public function stoneCracked(string $title): bool {
		return (bool) preg_match('/bug|fix|fail|error|broken/i', $title);
	}

	/**
	 * PURE. Horizontal offset (px, 0..139) for the perimeter fence's repeating
	 * mask, seeded from a page-level string so the aged pickets (bent/broken,
	 * baked into the 140px tile) land at a stable-but-varied spot per store —
	 * same crc32 philosophy as stoneCrown/plotHue, page-level seed.
	 */
	public function fenceShift(string $seed): int {
		return crc32($seed) % 140;
	}

	/**
	 * PURE. Order tombstones into render units for the page: loose stones and
	 * "family plots" (workspace groups), newest-first. A plot's sort key is its
	 * newest member's buried_at; its members keep their original tab order
	 * (group_pos, via groupTombstones). Ties keep input order.
	 */
	public function pageUnits(array $tombs): array {
		[$groups, $loose] = $this->groupTombstones($tombs);
		$units = [];
		$ord = 0;
		foreach ($loose as $t) {
			$units[] = ['type' => 'stone', 'sort' => (string) ($t['buried_at'] ?? ''), 'tomb' => $t, 'ord' => $ord++];
		}
		foreach ($groups as $gid => $members) {
			$max = '';
			foreach ($members as $m) {
				$b = (string) ($m['buried_at'] ?? '');
				if (strcmp($b, $max) > 0) { $max = $b; }
			}
			$title = trim((string) ($members[0]['group_title'] ?? ''));
			$units[] = [
				'type'    => 'plot',
				'sort'    => $max,
				'title'   => $title !== '' ? $title : '(family plot)',
				'gid'     => (string) $gid,
				'gid8'    => substr((string) $gid, 0, 8),
				'hue'     => $this->plotHue((string) $gid),
				'members' => $members,
				'ord'     => $ord++,
			];
		}
		usort($units, fn($a, $b) => strcmp($b['sort'], $a['sort']) ?: ($a['ord'] <=> $b['ord']));
		return array_map(function ($u) { unset($u['ord']); return $u; }, $units);
	}

	/**
	 * PURE. Map a workspace manifest's agent members to their layout positions:
	 * claude_session_id => ['pane' => pane_index, 'tab' => index_in_pane] (0-based).
	 * Covers both claude and codex members (a codex member stores its codex session id
	 * in claude_session_id — dotfiles-5p5). Non-agent surfaces and unbound entries skip.
	 */
	public function manifestPositions(array $manifest): array {
		$out = [];
		foreach ($manifest['layout'] ?? [] as $e) {
			$kind = $e['kind'] ?? '';
			if ($kind !== 'claude' && $kind !== 'codex') { continue; }
			$sid = (string) ($e['claude_session_id'] ?? '');
			if ($sid === '') { continue; }
			$out[$sid] = [
				'pane' => (int) ($e['pane_index'] ?? 0),
				'tab'  => (int) ($e['index_in_pane'] ?? 0),
			];
		}
		return $out;
	}

	/**
	 * I/O. Stamp each grouped tombstone with its 'plot_pos' (pane/tab) read from the
	 * workspace group's manifest, when one is on disk. Ungrouped tombs and groups
	 * without a manifest are left untouched.
	 */
	protected function stampPlotPositions(array $tombs): array {
		$gids = [];
		foreach ($tombs as $t) {
			$g = (string) ($t['group_id'] ?? '');
			if ($g !== '') { $gids[$g] = true; }
		}
		$posByGid = [];
		foreach (array_keys($gids) as $gid) {
			$mp = $this->manifestPath($gid);
			if (!is_file($mp)) { continue; }
			$m = json_decode((string) @file_get_contents($mp), true);
			if (is_array($m)) { $posByGid[$gid] = $this->manifestPositions($m); }
		}
		foreach ($tombs as &$t) {
			$g   = (string) ($t['group_id'] ?? '');
			$sid = (string) ($t['session_id'] ?? '');
			if ($g !== '' && isset($posByGid[$g][$sid])) { $t['plot_pos'] = $posByGid[$g][$sid]; }
		}
		unset($t);
		return $tombs;
	}

	/**
	 * PURE. One headstone <button>: title + buried-date/short-id meta, with the
	 * modal's display strings riding in escaped data-* attributes (the modal fills
	 * via textContent — no HTML injection). A tombstone carrying a plot_pos (pane/
	 * tab from the workspace manifest, 0-based) shows a 1-based [P…,T…] suffix on
	 * both the stone meta and the modal dates line.
	 */
	protected function stoneHtml(array $t, int $i, string $home): string {
		$e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		$sid    = (string) ($t['session_id'] ?? '');
		$sid8   = substr($sid, 0, 8);
		$title  = $this->titleizeSummary($t, $home);
		$cwd    = $this->shortenCwd((string) ($t['cwd'] ?? ''), $home, 200);
		$ws     = trim((string) ($t['workspace_title'] ?? ''));
		$tab    = $this->stripGlyph((string) ($t['tab_title'] ?? ''));
		$buried = substr((string) ($t['buried_at'] ?? ''), 0, 10);
		$active = substr((string) ($t['last_active'] ?? ''), 0, 10);
		$model  = (string) ($t['model'] ?? '');

		$pos = '';
		if (isset($t['plot_pos']['pane'], $t['plot_pos']['tab'])) {
			$pos = ' [P' . ((int) $t['plot_pos']['pane'] + 1) . ',T' . ((int) $t['plot_pos']['tab'] + 1) . ']';
		}

		// The modal shows the transcript path (display: ~/-collapsed; copy: FULL path).
		// Rendered here too, so the copy button hands over a path that exists.
		$tpath      = $this->ensureTranscript($t);
		$tpathShort = $home !== '' ? str_replace($home, '~', $tpath) : $tpath;

		$where = implode(' · ', array_filter([$cwd, $ws . ($tab !== '' ? ' / ' . $tab : '')], fn($p) => trim($p) !== ''));
		$dates = 'buried ' . $buried
			. ($active !== '' ? ' · last active ' . $active : '')
			. ($model !== '' ? ' · ' . $model : '')
			. $pos;
		$groupTitle = trim((string) ($t['group_title'] ?? ''));

		return $this->renderPartial('stone', [
			'I'                 => (string) min($i, 20),
			'CROWN'             => 'crown-' . $this->stoneCrown($sid) . ($this->stoneCracked($title) ? ' cracked' : ''),
			'SID'               => $e($sid),
			'SID8'              => $e($sid8),
			'TITLE'             => $e($title),
			'WHERE'             => $e($where),
			'DATES'             => $e($dates),
			'TPATH'             => $e($tpath),
			'TPATH_SHORT'       => $e($tpathShort),
			'GROUP_TITLE'       => $e($groupTitle),
			'BURIED'            => $e($buried),
			'POS'               => $e($pos),
			'HAS_NOTE'          => is_file($this->noteSessionPath($sid)) ? '1' : '0',
			'DESCRIPTION'       => $e(trim((string) ($t['description'] ?? ''))),
			'DESCRIPTION_MODEL' => $e((string) ($t['description_model'] ?? '')),
			// What the page's search box matches beyond the title — the same fields `search` reads.
			'SEARCH'            => $e(implode(' ', array_filter([trim((string) ($t['description'] ?? '')), (string) ($t['note'] ?? '')]))),
		]);
	}

	/**
	 * I/O. The inlined Alpine.js source (vendored asset), so the generated page
	 * stays self-contained — no external <script src>, which file:// and a strict
	 * CSP both forbid. Resolves the asset relative to this lib whether it lives in
	 * bin/ (pre-migration) or src/ (post-migration). Empty string if not found —
	 * the page still renders, just non-interactive (and the Alpine test fails loud).
	 */
	protected function alpineJs(): string {
		foreach ([
			dirname(__DIR__) . '/src/assets/alpine.min.js', // lib in bin/
			__DIR__ . '/assets/alpine.min.js',              // lib moved into src/
			__DIR__ . '/../src/assets/alpine.min.js',
		] as $p) {
			if (is_file($p)) { return rtrim((string) file_get_contents($p)); }
		}
		return '';
	}

	/**
	 * I/O. The page's HTML shell template (src/templates/graveyard-page.html),
	 * with %%SUMMARY%% / %%LISTING%% / %%ALPINE%% placeholders that pageHtml
	 * interpolates. Kept in a real .html file so it isn't a giant PHP string.
	 */
	protected function pageTemplate(): string {
		foreach ([
			dirname(__DIR__) . '/src/templates/graveyard-page.html', // lib in bin/
			__DIR__ . '/templates/graveyard-page.html',              // lib moved into src/
			__DIR__ . '/../src/templates/graveyard-page.html',
		] as $p) {
			if (is_file($p)) { return (string) file_get_contents($p); }
		}
		return '';
	}

	/** @var array<string,string> partial template cache */
	protected array $partialCache = [];

	/**
	 * I/O. Render a per-item HTML partial from src/templates/partials/<name>.html,
	 * substituting %%KEY%% placeholders with $vars (values must be pre-escaped by
	 * the caller). Cached per name. Keeps stone/plot markup out of PHP strings.
	 */
	protected function renderPartial(string $name, array $vars): string {
		if (!isset($this->partialCache[$name])) {
			$tpl = '';
			foreach ([
				dirname(__DIR__) . "/src/templates/partials/{$name}.html",
				__DIR__ . "/templates/partials/{$name}.html",
				__DIR__ . "/../src/templates/partials/{$name}.html",
			] as $p) {
				if (is_file($p)) { $tpl = rtrim((string) file_get_contents($p), "\n"); break; }
			}
			$this->partialCache[$name] = $tpl;
		}
		$map = [];
		foreach ($vars as $k => $v) { $map['%%' . $k . '%%'] = $v; }
		return strtr($this->partialCache[$name], $map);
	}

	/**
	 * PURE. Self-contained HTML overview: a full-width FIELD of compact headstones
	 * (auto-fill grid), with workspace groups fenced into "family plots" (a
	 * <fieldset> per group, legend = group title, members in tab order). Clicking
	 * a stone opens a <dialog> with the full card; the transcript loads JIT from
	 * page-data/<id>.js (see page()) and scrolls to the latest end. The modal's
	 * session id is click-to-copy (full id → clipboard, "copied ✓" flash).
	 * Display strings ride in escaped data-* attributes and the modal fills via
	 * textContent — no HTML injection from titles/cwds/transcripts. Units are
	 * rendered in pageUnits() order (newest-first). No external assets; one
	 * inline <script>.
	 */
	public function pageHtml(array $tombs, string $generatedAt, string $home = ''): string {
		$e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		$rows = [];
		$i = 0;
		foreach ($this->pageUnits($tombs) as $u) {
			if ($u['type'] === 'stone') {
				$rows[] = $this->stoneHtml($u['tomb'], $i++, $home);
				continue;
			}
			$stones = [];
			foreach ($u['members'] as $t) { $stones[] = $this->stoneHtml($t, $i++, $home); }
			// NOTE: the fieldset must NOT be display:grid (Chromium/WebKit render
			// grid fieldsets wrong) — the inner div carries the stone grid instead.
			$cols = $this->plotColumns((string) ($u['gid'] ?? ''), count($u['members']), $generatedAt);
			$gid     = (string) ($u['gid'] ?? '');
			$rows[]  = $this->renderPartial('plot', [
				'HUE'      => (string) (int) $u['hue'],
				'COLS'     => (string) $cols,
				'TITLE'    => $e($u['title']),
				'GID'      => $e($gid),
				'GID8'     => $e((string) ($u['gid8'] ?? '')),
				'HAS_NOTE' => ($gid !== '' && is_file($this->noteGroupPath($gid))) ? '1' : '0',
				'SEARCH'   => $e((string) ($u['members'][0]['plot_note'] ?? '')),
				'STONES'   => implode("\n", $stones),
			]);
		}

		$count   = count($tombs);
		$listing = $rows
			? implode("\n", $rows)
			: '    <p class="none empty">🪦<br>The graveyard is empty — no sessions lie here yet.</p>';

		$summary = $count . ' session' . ($count === 1 ? '' : 's')
			. ' lie' . ($count === 1 ? 's' : '') . ' here · generated ' . $e($generatedAt);

		return strtr($this->pageTemplate(), [
			'%%SUMMARY%%'     => $summary,
			'%%LISTING%%'     => $listing,
			'%%FENCE_SHIFT%%' => (string) $this->fenceShift((string) $count),
			'%%ALPINE%%'      => $this->alpineJs(),
		]);
	}

	/** PURE. How a resurrect restored the session, for the success line. */
	protected function resurrectNote(array $t, string $mode): string {
		$agent = $this->tombstoneAgent($t);
		if ($mode === 'resume') {
			return $agent === 'codex' ? 'resumed via `codex resume`' : 'resumed via `claude --resume`';
		}
		return ($agent === 'codex' ? 'codex' : 'Claude') . ' is picking up from the transcript';
	}

	/**
	 * PURE. Where to bring a tombstone back: into the workspace it was buried from
	 * when that workspace still exists, else a fresh one.
	 *
	 * Returns ['mode' => 'in_place', 'workspace_id' => ..., 'pane_id' => ?string]
	 * or ['mode' => 'new_workspace'].
	 *
	 * Only UUIDs are honoured. A positional ref (workspace:32) stored where a uuid
	 * belongs is rejected rather than trusted: refs get reassigned as workspaces open
	 * and close, so one recorded at burial can name a different workspace by now —
	 * the same hazard that keeps tty out of the session joins.
	 *
	 * A missing PANE is not a reason to build a whole new workspace; the tab still
	 * belongs in that workspace, so we return it with pane_id null and let the
	 * transport place it.
	 *
	 * $surfaces is the transport's surfaces() rows — the workspace's live shape,
	 * transport-neutral. A workspace is "still open" iff it still hosts a surface,
	 * which is what a multiplexer means by an open workspace anyway.
	 */
	public function resolveResurrectTarget(array $surfaces, array $tomb): array {
		$wantWs = (string) ($tomb['home_workspace_id'] ?? '');
		if ($wantWs === '' || !$this->looksLikeUuid($wantWs)) {
			return ['mode' => 'new_workspace'];
		}

		$wantPane = (string) ($tomb['home_pane_id'] ?? '');
		$wantPane = ($wantPane !== '' && $this->looksLikeUuid($wantPane)) ? $wantPane : '';

		$found = false;
		foreach ($surfaces as $row) {
			if (($row['workspace_id'] ?? null) !== $wantWs) { continue; }
			$found = true;
			// Keep scanning: the pane may be hosted by a later surface of the same
			// workspace, and a surviving pane beats an early exit on the first row.
			if ($wantPane !== '' && ($row['pane_id'] ?? null) === $wantPane) {
				return ['mode' => 'in_place', 'workspace_id' => $wantWs, 'pane_id' => $wantPane];
			}
		}

		return $found
			? ['mode' => 'in_place', 'workspace_id' => $wantWs, 'pane_id' => null]
			: ['mode' => 'new_workspace'];
	}

	/** PURE. A cmux UUID, as opposed to a positional ref like "workspace:32". */
	protected function looksLikeUuid(string $v): bool {
		return (bool) preg_match('/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/', $v);
	}

	public function resurrect(string $prefix, bool $fromTranscript = false): void {
		$res = $this->resolveTombstoneFuzzy($prefix);
		$t   = $res['match'];
		if (!$t) {
			if ($res['ambiguous']) {
				$this->cli->exitErr("'{$prefix}' is ambiguous — narrow it or pass a full session-id.");
			}
			$this->cli->exitErr("No buried session matches '{$prefix}'.");
		}

		$native        = $this->tombstoneSessionFile($t);
		$hasNative     = $native !== null && is_file($native);
		// The RENDERED archive, not the raw rollout: this path is handed to a fresh agent
		// with "read this to re-orient", and a .jsonl of session_meta/response_item envelopes
		// is a far worse briefing than the transcript ensureTranscript() renders from it.
		$transcript    = $this->ensureTranscript($t);
		$hasTranscript = is_file($transcript);

		if (!$hasNative && !$hasTranscript) {
			$this->cli->exitErr("Neither a live session file nor an archived transcript available for {$t['session_id']} — cannot resurrect.");
		}

		$title = $t['workspace_title'] ?: 'resurrected';
		$cwd   = $t['cwd'] ?? '';

		// Put it back where it came from when that workspace is still open. Burying a
		// tab out of the workspace you're sitting in and getting it back as a brand-new
		// one just leaves you dragging it home by hand.
		$target = $this->resolveResurrectTarget($this->transport->surfaces(), $t);
		if ($target['mode'] === 'in_place') {
			$surfRef = $this->transport->newSurface($target['workspace_id'], $target['pane_id'], 'terminal', null);
			if ($surfRef) {
				$mode  = $this->launchSessionIntoSurface($t, $surfRef, $target['workspace_id'], $fromTranscript);
				$where = $this->transport->describeWorkspace($target['workspace_id'], $title);
				$note  = $this->resurrectNote($t, $mode);
				$this->cli->successMsg("Resurrected in place into {$where} — {$note}.");
				return;
			}
			$this->cli->msg('  Could not add a tab to the original workspace — falling back to a new one.', 'yellow');
		}

		// The transport reports a failed create as null rather than exiting inside its own
		// shelling seam, so the exit lives here at the caller (CLAUDE.md's seam rule).
		$ws = $this->transport->newWorkspace($title, $cwd ?: null, $this->resolveTargetWindow($t['window_ref'] ?? null));
		if (!$ws) { $this->cli->exitErr("Could not create the workspace '{$title}'."); return; }

		$mode = $this->launchSessionIntoSurface($t, $ws['firstSurfRef'], $ws['ref'], $fromTranscript);
		$note = $this->resurrectNote($t, $mode);
		// Name + sidebar slot, not a bare workspace ref — the ref is an internal handle
		// and tells you nothing about which workspace to go look at.
		$where = $this->transport->describeWorkspace($ws['ref'], $title);
		$this->cli->successMsg("Resurrected into {$where} — {$note}.");
	}

	/**
	 * Launch a buried session into an existing cmux surface: --resume when the live
	 * JSONL still exists (unless $fromTranscript), else restart Claude and point it at
	 * the exported transcript. Returns 'resume' or 'transcript'. Shared by single- and
	 * workspace-resurrect so both restore members identically.
	 */
	/**
	 * PURE-ish. The relaunch command for a tombstone, dispatched on agent.
	 *
	 * Codex gets its recorded sandbox/approval/model replayed, because `codex resume`
	 * re-reads config rather than rehydrating the session's own turn_context — bare,
	 * a session that ran read-only comes back with full access (measured). Claude's
	 * command is produced exactly as before.
	 *
	 * When there is nothing to replay because the rollout never recorded it, this
	 * still emits a bare `codex resume <id>` and the session takes config.toml's
	 * defaults. That case is not silent: launchSessionIntoSurface() warns first (see
	 * agentOptsUnknownWarning()) and proceeds.
	 */
	public function buildTombstoneLaunch(array $t, bool $fresh, ?string $prompt = null): string {
		// A fresh launch takes its first prompt as an argument rather than having it typed
		// once the REPL is up: nothing waits on the prompt box, and codex's `$` mention
		// picker never sees a keystroke that could swallow the Enter.
		$arg = ($fresh && $prompt !== null && $prompt !== '') ? ' ' . escapeshellarg($prompt) : '';
		if ($this->tombstoneAgent($t) === 'codex') {
			$opts = is_array($t['agent_opts'] ?? null) ? $t['agent_opts'] : [];
			$home = $t['codex_home'] ?? $this->artifacts->codexHomeForRollout($this->tombstoneSessionFile($t) ?? '');
			$prefix = $this->artifacts->codexHomePrefix($home ?: null);
			return $prefix . ($fresh
				? 'codex' . $arg
				: $this->artifacts->buildAgentResumeCommand('codex', (string) $t['session_id'], false, $t['model'] ?? null, $opts));
		}

		$configDir = !empty($t['claude_config_dir']) ? (string) $t['claude_config_dir'] : null;
		if (!$fresh) {
			return $this->artifacts->buildResumeCommand($t['session_id'], !empty($t['skip_perms']), $t['model'] ?? null, $configDir);
		}
		$launch = $this->artifacts->claudeConfigDirPrefix($configDir) . 'claude';
		if (!empty($t['skip_perms'])) { $launch .= ' --dangerously-skip-permissions'; }
		if (!empty($t['model']))      { $launch .= ' --model=' . $t['model']; }
		return $launch . $arg;
	}

	/** The still-resumable native session file for a tombstone, or null. */
	public function tombstoneSessionFile(array $t): ?string {
		if ($this->tombstoneAgent($t) === 'codex') {
			if (!empty($t['codex_home'])) {
				return $this->artifacts->codexRolloutPathInHome((string) $t['session_id'], $t['codex_home']);
			}
			return $this->artifacts->codexRolloutPathFor((string) $t['session_id']);
		}
		return $this->artifacts->jsonlPathFor($t['session_id'], $t['cwd'] ?? '');
	}

	/** [ surface_ref => agent ] for every live agent session bound to a surface. */
	public function liveAgentSurfaceRefs(): array {
		$out = [];
		foreach ($this->liveSessions() as $r) {
			if (($r['surface_ref'] ?? '') !== '' && !empty($r['session_id'])) {
				$out[$r['surface_ref']] = $r['agent'] ?? 'claude';
			}
		}
		return $out;
	}

	/**
	 * May we type a launch command into this surface? Only if nothing is running in it.
	 *
	 * Defence in depth for a real incident: resurrect resolved a workspace by title,
	 * got a DIFFERENT pre-existing workspace that shared the title, took its first
	 * surface, and typed `codex resume …` into a live Claude Code REPL. The resolution
	 * bug is fixed at its source too, but a launch target must be an idle shell, full
	 * stop — if an agent is already there, the target is wrong by definition, and
	 * keystrokes into someone's REPL cannot be taken back.
	 */
	public function launchTargetIsSafe(string $surfRef): bool {
		return !isset($this->liveAgentSurfaceRefs()[$surfRef]);
	}

	/**
	 * Every tombstone, annotated with liveness — the accessor every user-facing view
	 * (ls, search, page) reads, so they cannot drift apart.
	 *
	 * The renderer was already shared (lsEntryLines/printLsEntry); what wasn't was the
	 * DATA, so `↑` showed up in ls and not in search purely because ls happened to
	 * annotate and search didn't. Annotating in one accessor is what actually keeps
	 * them in lock-step; a shared renderer alone does not.
	 *
	 * The live map is resolved once per process — liveSessions() shells out to cmux,
	 * lsof and ps, so several views (or a search that also lists groups) must not each
	 * pay for it.
	 */
	public function tombstones(): array {
		return $this->annotateLiveness(
			$this->annotateNotes($this->readIndex()['tombstones'] ?? []),
			$this->liveSessionIdsByAgentCached()
		);
	}

	/**
	 * I/O (read-only). Attach each tombstone's human NOTES.md text as `note` and its
	 * plot's as `plot_note`, so every view that reads tombstones() can show and search
	 * them. Keys are absent, not empty, where there is no note.
	 */
	public function annotateNotes(array $tombs): array {
		$plotNotes = [];
		foreach ($tombs as &$t) {
			$sid = (string) ($t['session_id'] ?? '');
			$own = $sid === '' ? null : $this->noteText($this->noteSessionPath($sid));
			if ($own !== null) { $t['note'] = $own; }

			$gid = (string) ($t['group_id'] ?? '');
			if ($gid === '') { continue; }
			if (!array_key_exists($gid, $plotNotes)) { $plotNotes[$gid] = $this->noteText($this->noteGroupPath($gid)); }
			if ($plotNotes[$gid] !== null) { $t['plot_note'] = $plotNotes[$gid]; }
		}
		unset($t);
		return $tombs;
	}

	protected function noteText(string $path): ?string {
		if (!is_file($path)) { return null; }
		$text = trim((string) file_get_contents($path));
		return $text === '' ? null : $text;
	}

	/** liveSessionIdsByAgent(), resolved once per process. */
	protected function liveSessionIdsByAgentCached(): array {
		if ($this->liveIdCache === null) {
			$this->liveIdCache = $this->liveSessionIdsByAgent();
		}
		return $this->liveIdCache;
	}

	/** PURE. Flag tombstones whose session is running again (resurrect keeps the tombstone). */
	public function annotateLiveness(array $tombs, array $liveBySessionId): array {
		foreach ($tombs as &$t) {
			$sid  = (string) ($t['session_id'] ?? '');
			$live = $sid !== '' && isset($liveBySessionId[$sid]);
			$t['live'] = $live;
			if ($live) { $t['live_agent'] = $liveBySessionId[$sid]; }
		}
		unset($t);
		return $tombs;
	}

	/** [ session_id => agent ] for every live agent session, for liveness annotation. */
	public function liveSessionIdsByAgent(): array {
		$out = [];
		foreach ($this->liveSessions() as $r) {
			if (!empty($r['session_id'])) { $out[$r['session_id']] = $r['agent'] ?? 'claude'; }
		}
		return $out;
	}

	protected function launchSessionIntoSurface(array $t, string $surfRef, string $wsRef, bool $fromTranscript): string {
		if (!$this->launchTargetIsSafe($surfRef)) {
			$agent = $this->liveAgentSurfaceRefs()[$surfRef] ?? 'an agent';
			$this->cli->exitErr(
				"Refusing to launch into {$surfRef}: a live {$agent} session is already running there. "
				. 'That surface is not an idle shell, so the resurrect target resolved wrong — '
				. 'nothing was typed into it.'
			);
		}
		$native     = $this->tombstoneSessionFile($t);
		// The RENDERED archive, not the raw rollout: this path is handed to a fresh agent
		// with "read this to re-orient", and a .jsonl of session_meta/response_item envelopes
		// is a far worse briefing than the transcript ensureTranscript() renders from it.
		$transcript = $this->ensureTranscript($t);
		$useResume  = !$fromTranscript && $native !== null && is_file($native);

		// A workspace is restored under one cwd (its first member's), but members can
		// each have their own. `claude --resume <id>` resolves the session against the
		// CURRENT dir's project key, so a member whose cwd differs from the workspace
		// cwd must cd into its own dir first — otherwise resume fails with
		// "No conversation found" (graveyard dotfiles-cwd). Harmless no-op for the
		// single-member resurrect, where the workspace is already created at $t['cwd'].
		$cwd    = (string) ($t['cwd'] ?? '');
		$prefix = $cwd !== '' ? 'cd ' . escapeshellarg($cwd) . ' && ' : '';

		// WARN AND PROCEED (dotfiles-f1n). A codex session whose rollout carried no
		// turn_context — every Codex Desktop session, ~45% of the corpus — has no
		// recorded sandbox/approval to replay, so `codex resume` takes config.toml's
		// instead and a session that ran read-only can come back with full access.
		// Deliberately NOT a refusal: the restore is still the one the user asked for
		// and the widening is only a widening relative to an unknown, so the contract is
		// honesty, not friction. Emitted here rather than in buildTombstoneLaunch() so
		// single, in-place and workspace-member resurrects cannot drift apart — this is
		// the one path all three take.
		if ($warn = $this->agentOptsUnknownWarning($t)) { $this->cli->msg($warn, 'yellow'); }

		// Here, not at each create site, so single, in-place and workspace-member
		// resurrects all restore the name the same way.
		$pinned = (string) ($t['pinned_title'] ?? '');
		if ($pinned !== '' && !$this->transport->renameSurface($wsRef, $surfRef, $pinned)) {
			$this->cli->msg("  Could not restore the tab name \"{$pinned}\".", 'yellow');
		}

		if ($useResume) {
			$launch = $this->buildTombstoneLaunch($t, false);
			$this->transport->sendText($surfRef, $wsRef, $prefix . $launch . "\n");
			$this->transport->sendKey($surfRef, $wsRef, 'enter');
			return 'resume';
		}

		$launch = $this->buildTombstoneLaunch($t, true, $this->resurrectPreamble($t, $transcript));
		$this->transport->sendText($surfRef, $wsRef, $prefix . $launch . "\n");
		$this->transport->sendKey($surfRef, $wsRef, 'enter');
		return 'transcript';
	}

	/**
	 * The first prompt typed into a fresh agent resurrected from its transcript.
	 *
	 * The graveyard-pickup skill (agent-skills/) carries the instructions — read the
	 * tail first, reconcile against commits since burial, brief JT and wait — so they
	 * stay versioned in one place instead of in this string. Falls back to plain prose
	 * when the skill isn't installed: an unknown slash command is rejected outright,
	 * and the whole preamble would be lost with it.
	 */
	public function resurrectPreamble(array $t, string $transcript, ?string $home = null): string {
		$home    = $home ?? (getenv('HOME') ?: '');
		$isCodex = $this->tombstoneAgent($t) === 'codex';
		$skill   = $home . ($isCodex ? '/.agents' : '/.claude') . '/skills/graveyard-pickup/SKILL.md';
		if (!is_file($skill)) {
			return 'Resuming a buried session. Read ' . $transcript . ' — that is a transcript of where we left off. Re-orient from it, then continue.';
		}
		// Codex needs the explicit `$` mention: past its skills context budget it strips
		// descriptions and drops skills from the model-visible list, so naming the skill in
		// prose can miss it entirely, while a mention still loads it.
		$cmd = ($isCodex ? '$' : '/') . 'graveyard-pickup ' . $transcript;
		if (!empty($t['buried_at'])) { $cmd .= ' --buried-at ' . $t['buried_at']; }
		return $cmd;
	}

	/** Resolve a group id by exact or prefix match over stored workspace manifests. */
	public function resolveGroup(string $prefix): ?array {
		$root = $this->storeRoot() . '/workspaces';
		if (!is_dir($root)) { return null; }
		$matches = [];
		foreach (glob($root . '/*/manifest.json') ?: [] as $mf) {
			$gid = basename(dirname($mf));
			if ($gid === $prefix || str_starts_with($gid, $prefix)) {
				$m = json_decode((string) @file_get_contents($mf), true);
				if ($m) { $matches[] = $m; }
			}
		}
		if (count($matches) === 1) { return $matches[0]; }
		if (count($matches) > 1) {
			$this->cli->err("Ambiguous group '{$prefix}' — matches " . count($matches) . ' workspaces.');
		}
		return null;
	}

	public function resurrectWorkspace(string $prefix, bool $fromTranscript = false): void {
		$m = $this->resolveGroup($prefix);
		if (!$m) { $this->cli->exitErr("No single workspace group matches '{$prefix}'."); return; }

		$layout = $m['layout'] ?? [];
		if (!$layout) { $this->cli->exitErr('Manifest has no layout to restore.'); return; }

		// Member tombstones by session id (for resume metadata).
		$tombBySid = [];
		foreach ($this->readIndex()['tombstones'] ?? [] as $t) {
			if (!empty($t['group_id']) && $t['group_id'] === $m['group_id']) { $tombBySid[$t['session_id']] = $t; }
		}

		// A transport that hosts terminals only cannot reproduce everything a cmux bury
		// recorded. Say exactly what is about to be given up, by name, before creating
		// anything — a half-restore is worse than a refused one.
		if (!$this->confirmDegradedRestore($this->degradedRestoreWarnings($layout, $m, $this->transport))) {
			$this->cli->msg('  Restore aborted — nothing was created.', 'yellow');
			return;
		}

		$title    = $m['group_title'] ?: 'resurrected';
		$firstCwd = $layout[0]['cwd'] ?? null;
		$targetWin = $this->resolveTargetWindow($m['window_ref'] ?? null);

		// Preferred path: replay cmux's own captured geometry (exact orientation,
		// divider ratios, nesting, tab order). Gated on a surface-count match — cmux
		// drops unsupported surface types when capturing, so a shorter tree would
		// misalign the positional surface↔session join. On any miss, fall back to the
		// manual pane rebuild (correct panes/tabs, approximated split direction).
		$tree = $m['layout_tree'] ?? null;
		if (is_array($tree) && $this->layoutTreeSurfaceCount($tree) === count($layout)) {
			$node = $this->transport->newWorkspaceWithLayout($title, $firstCwd, $tree, $targetWin);
			if ($node) {
				$refs = [];
				foreach ($node['panes'] ?? [] as $p) {
					foreach ($p['surfaces'] ?? [] as $s) { $refs[] = (string) ($s['ref'] ?? ''); }
				}
				if (count($refs) === count($layout)) {
					$wsRef = (string) ($node['ref'] ?? '');
					$restored = 0;
					$refByPos = [];
					// cmux serializes panes/surfaces in the same order layout[] was walked
					// at bury (verified: tree pane order == layout DFS-leaf order), so a
					// positional zip binds each restored surface to its session.
					foreach ($layout as $k => $e) {
						$this->launchLayoutEntry($e, $refs[$k], $wsRef, $tombBySid, $fromTranscript, $restored);
						$refByPos[$e['group_pos']] = (string) $refs[$k];
					}
					$this->applyPaneSelections($layout, $refByPos, $wsRef);
					$this->cli->successMsg(sprintf('Resurrected workspace %s — layout restored, %d agent session(s) restored.',
						$this->transport->describeWorkspace($wsRef, $title), $restored));
					return;
				}
				$this->cli->msg('  Restored surface count did not match the manifest — falling back to manual rebuild.', 'yellow');
			} else {
				$this->cli->msg('  cmux layout replay failed — falling back to manual rebuild.', 'yellow');
			}
		}

		$this->resurrectWorkspaceManual($m, $layout, $tombBySid, $fromTranscript, $targetWin);
	}

	/**
	 * PURE. Everything a restore into $transport cannot bring back from this manifest,
	 * as the lines a confirm shows. Empty means nothing is lost, so nothing is asked.
	 *
	 * Named, not counted: "3 surfaces will be dropped" is not a decision anyone can
	 * make, whereas "[browser] PR #2393" is. And the loss under herdr is wider than
	 * surface types, which is the other half of why this is a list rather than a flag —
	 * a stacked pane comes back as several panes, the geometry does not come back at
	 * all, and the workspace cannot land in the tab it was buried from.
	 */
	public function degradedRestoreWarnings(array $layout, array $manifest, Transport\SessionTransport $transport): array {
		if ($transport->supportsNonTerminalSurfaces()) { return []; }

		$name    = $transport->name();
		$dropped = [];
		$byPane  = [];
		foreach ($layout as $e) {
			$type = (string) ($e['type'] ?? 'terminal');
			$byPane[(int) ($e['pane_index'] ?? 0)][] = $e;
			if ($type === 'terminal') { continue; }
			$title     = trim((string) ($e['title'] ?? ''));
			$dropped[] = sprintf('    - [%s] %s', $type, $title !== '' ? $title : '(untitled)');
		}

		$lines = [];
		if ($dropped) {
			$lines[] = "  {$name} hosts terminals only. These surfaces will NOT be restored:";
			foreach ($dropped as $line) { $lines[] = $line; }
		}
		foreach ($byPane as $idx => $entries) {
			if (count($entries) < 2) { continue; }
			$lines[] = sprintf(
				'  Pane %d held %d stacked tabs — %s has no tab stack, so they return as %d separate panes.',
				$idx + 1, count($entries), $name, count($entries)
			);
		}
		if (count($byPane) > 1) {
			$lines[] = "  Split ratios and nested orientation are lost — {$name} restores the panes and their order, not the geometry.";
		}
		if ((string) ($manifest['window_ref'] ?? '') !== '') {
			$lines[] = "  A new {$name} workspace cannot be aimed at a tab, so this will not land in the tab it was buried from.";
		}
		return $lines;
	}

	/**
	 * I/O. Show the losses and get a yes. True when there is nothing to warn about.
	 *
	 * With no tty and no -y the answer is NO. There is no one to ask, and proceeding
	 * would drop named surfaces silently — the exact outcome the prompt exists to
	 * prevent — so a scripted restore has to accept the losses explicitly with -y.
	 */
	protected function confirmDegradedRestore(array $warnings): bool {
		if (!$warnings) { return true; }
		foreach ($warnings as $line) { $this->cli->msg($line, 'yellow'); }
		if ($this->cli->isAutoconfirm()) { return true; }
		if (!$this->cli->isInteractive()) {
			$this->cli->err('  Nothing here can answer a prompt — re-run with -y to accept the losses above.');
			return false;
		}
		return $this->cli->confirm('  Restore the terminals anyway?');
	}

	/**
	 * Resolve which window to resurrect a workspace into: the one it was buried from,
	 * if that window still exists. cmux window refs (like surface/tty refs) are only
	 * stable within a running cmux session, so after a restart the stored ref is gone —
	 * we then fall back to the current window (announced). Returns a window ref or null
	 * (null = let cmux use the current window).
	 */
	private function resolveTargetWindow(?string $stored): ?string {
		if (empty($stored)) { return null; }
		if ($this->transport->windowExists($stored)) { return $stored; }
		$this->cli->msg("  Original window ({$stored}) is gone — restoring into the current window.", 'yellow');
		return null;
	}

	/**
	 * Fallback restore when no cmux geometry is stored (pre-layout_tree manifests) or
	 * the layout replay could not be trusted. Rebuilds the pane splits + per-pane tab
	 * stacks from the flat layout[] via planLayoutRestore() rather than flattening every
	 * surface into one pane. cmux exposes no split direction here, so splits default to
	 * side-by-side columns.
	 */
	private function resurrectWorkspaceManual(array $m, array $layout, array $tombBySid, bool $fromTranscript, ?string $targetWin = null): void {
		$firstCwd = $layout[0]['cwd'] ?? null;
		$title = $m['group_title'] ?: 'resurrected';
		$ws = $this->transport->newWorkspace($title, $firstCwd, $targetWin);
		if (!$ws) { $this->cli->exitErr("Could not create the workspace '{$title}'."); return; }
		$wsRef = $ws['ref'];

		$steps         = $this->planLayoutRestore($layout);
		$anchorSurf    = $ws['firstSurfRef'];   // surface in the first pane; splits fork from it
		$paneRefByIdx  = [];                     // pane_index => live cmux pane ref
		$refByPos      = [];                     // layout group_pos => restored surface ref
		$restored      = 0;

		foreach ($steps as $step) {
			$e    = $step['entry'];
			$pIdx = $step['pane_index'];

			if ($step['op'] === 'first') {
				$surfRef = $ws['firstSurfRef'];
				$paneRefByIdx[$pIdx] = $ws['firstPaneRef'] ?? $this->transport->paneRefForSurface($wsRef, (string) $surfRef);
			} elseif ($step['op'] === 'split') {
				$surfRef = $this->transport->newSplit($wsRef, (string) $anchorSurf, $step['dir']);
				if (!$surfRef) { $this->cli->msg("  Could not split for pane {$pIdx} — placing as a tab instead.", 'yellow'); }
				if (!$surfRef) {
					$surfRef = $this->transport->newSurface($wsRef, $paneRefByIdx[array_key_first($paneRefByIdx)] ?? null, 'terminal', null);
				}
				if (!$surfRef) { $this->cli->msg("  Could not create surface for pane {$pIdx} — skipping.", 'yellow'); continue; }
				$paneRefByIdx[$pIdx] = $this->transport->paneRefForSurface($wsRef, (string) $surfRef);
			} else { // 'tab'
				$paneRef = $paneRefByIdx[$pIdx] ?? null;
				$surfRef = $this->transport->newSurface($wsRef, $paneRef, $e['type'] === 'browser' ? 'browser' : 'terminal', $e['url'] ?? null);
				if (!$surfRef) { $this->cli->msg("  Could not create tab in pane {$pIdx} — skipping.", 'yellow'); continue; }
			}

			// A browser landing on a first/split slot got a terminal surface (new-split
			// and the workspace's initial surface are terminal-only). Give it a real
			// browser surface in this pane so its URL is preserved; the starter terminal
			// stays as an extra tab.
			if ($e['kind'] === 'browser' && $step['op'] !== 'tab' && !empty($e['url'])) {
				$b = $this->transport->newSurface($wsRef, $paneRefByIdx[$pIdx] ?? null, 'browser', $e['url']);
				if ($b) { $surfRef = $b; }
			}

			$this->launchLayoutEntry($e, (string) $surfRef, $wsRef, $tombBySid, $fromTranscript, $restored);
			$refByPos[$e['group_pos']] = (string) $surfRef;
		}
		$this->applyPaneSelections($layout, $refByPos, $wsRef);

		$this->cli->successMsg(sprintf('Resurrected workspace %s — %d agent session(s) restored.',
			$this->transport->describeWorkspace($wsRef, (string) $m['group_title']), $restored));
	}

	/**
	 * PURE: match $id against $rows by precedence tiers; first tier with >=1
	 * match wins (no fallthrough to weaker tiers).
	 *   1. exact surface_ref
	 *   2. exact surface_id (UUID)
	 *   3. session_id exact (if any) else session_id prefix matches
	 *   4a. workspace_title/tab_title/name EXACT (normalized, case-insensitive)
	 *   4b. workspace_title/tab_title/name substring (case-insensitive)
	 * Returns [] if nothing matches in any tier.
	 *
	 * # graveyard title-resolver exact-match tiebreak (dotfiles-w7k): same flaw as
	 * resolveWorkspaceNode — cmux auto-titles a workspace/tab after its running command,
	 * so the caller's own workspace gets titled with the literal command line and matches
	 * the query as a substring. An exact normalized-title match wins before we fall back to
	 * substring matching, mirroring Cmux::resolveWorkspaceNode.
	 */
	/**
	 * PURE. Classify a bury identifier that may be one of cmux's ⌘P "key=value" ids.
	 * cmux copies either a single "surface_id=<uuid>" line or the six-line "Copy Ids"
	 * blob (workspace_ref/_id, pane_ref/_id, surface_ref/_id). Returns:
	 *   ['kind' => 'single'|'pane'|'workspace'|'raw', 'field' => <row field>|null, 'value' => <string>]
	 *
	 * - surface_ ids → 'single', matched against ONE row field (the one session).
	 * - pane_ ids → 'pane', matched against ONE row field to find the pane's sessions;
	 *   buryByRef then buries a lone session directly, or a multi-session pane as a group.
	 * - workspace_ ids → 'workspace', routed to the whole-workspace group bury.
	 * - the full blob → the surface line wins: it names the one session, and the
	 *   pane/workspace lines are just where that surface lives.
	 * - anything unlabelled (bare ref, uuid, session-id, title) → 'raw', left to the
	 *   generic matchIdentifier() cascade exactly as before.
	 *
	 * Only the labelled form opts into pane/workspace behaviour; a bare `workspace:29`
	 * never silently escalates to a destructive group bury.
	 */
	public function classifyBuryIdentifier(string $raw): array {
		// UUIDs are kind-blind (a pane_id and a surface_id are both bare UUIDs), so the
		// key must be retained to know which field to match — hence key=>field routing.
		static $route = [
			'surface_id'    => ['single', 'surface_id'],
			'surface_ref'   => ['single', 'surface_ref'],
			'pane_id'       => ['pane', 'home_pane_id'],
			'pane_ref'      => ['pane', 'pane_ref'],
			'workspace_ref' => ['workspace', null],
			'workspace_id'  => ['workspace', null],
		];
		// Most-specific-first: a blob is reduced to whichever of these it carries.
		static $precedence = ['surface_id', 'surface_ref', 'pane_id', 'pane_ref', 'workspace_id', 'workspace_ref'];

		$id = trim($raw);

		if (str_contains($id, "\n")) {
			$pairs = [];
			foreach (preg_split('/\R/', $id) as $line) {
				if (preg_match('/^\s*([a-z_]+)\s*=\s*(.+?)\s*$/', $line, $m) && isset($route[$m[1]])) {
					$pairs[$m[1]] = $m[2];
				}
			}
			foreach ($precedence as $key) {
				if (isset($pairs[$key])) {
					return ['kind' => $route[$key][0], 'field' => $route[$key][1], 'value' => $pairs[$key]];
				}
			}
			return ['kind' => 'raw', 'field' => null, 'value' => $id];
		}

		if (preg_match('/^([a-z_]+)=(.+)$/', $id, $m) && isset($route[$m[1]])) {
			return ['kind' => $route[$m[1]][0], 'field' => $route[$m[1]][1], 'value' => $m[2]];
		}

		return ['kind' => 'raw', 'field' => null, 'value' => $id];
	}

	/** PURE. Rows whose $field exactly equals $value. */
	public function matchByField(array $rows, string $field, string $value): array {
		return array_values(array_filter($rows, fn($r) => ($r[$field] ?? null) === $value));
	}

	public function matchIdentifier(array $rows, string $id): array {
		$exact = array_values(array_filter($rows, fn($r) => ($r['surface_ref'] ?? null) === $id));
		if ($exact) { return $exact; }

		$exact = array_values(array_filter($rows, fn($r) => ($r['surface_id'] ?? null) === $id));
		if ($exact) { return $exact; }

		$sessionExact = array_values(array_filter($rows, fn($r) => ($r['session_id'] ?? null) === $id));
		if ($sessionExact) { return $sessionExact; }
		$prefix = array_values(array_filter($rows, fn($r) => str_starts_with((string) ($r['session_id'] ?? ''), $id)));
		if ($prefix) { return $prefix; }

		$normNeedle = $this->artifacts->normalizeTitle($id);
		$titleExact = array_values(array_filter($rows, function ($r) use ($normNeedle) {
			if ($normNeedle === '') { return false; }
			foreach (['workspace_title', 'tab_title', 'name'] as $k) {
				if ($this->artifacts->normalizeTitle((string) ($r[$k] ?? '')) === $normNeedle) { return true; }
			}
			return false;
		}));
		if ($titleExact) { return $titleExact; }

		$needle = mb_strtolower($id);
		$nameMatches = array_values(array_filter($rows, function ($r) use ($needle) {
			$title  = mb_strtolower((string) ($r['workspace_title'] ?? ''));
			$tab    = mb_strtolower((string) ($r['tab_title'] ?? ''));
			$custom = mb_strtolower((string) ($r['name'] ?? '')); // `graveyard rename` display name
			return ($needle !== '' && (str_contains($title, $needle) || str_contains($tab, $needle) || str_contains($custom, $needle)));
		}));
		if ($nameMatches) { return $nameMatches; }

		return [];
	}

	/** Resolve $id against deduped liveSessions() via matchIdentifier(). */
	public function resolveLiveByIdentifier(string $id): array {
		return $this->matchIdentifier($this->liveSessions(), $id);
	}

	public function buryByRef(string $id, bool $force, bool $autoConfirm): array {
		$class = $this->classifyBuryIdentifier($id);

		// A labelled workspace id (workspace_ref=/workspace_id=) is the whole-workspace
		// group bury — hand it to that path with the pasted value verbatim.
		if ($class['kind'] === 'workspace') {
			return $this->buryWorkspace($class['value'], $force, $autoConfirm);
		}

		// A labelled pane id buries the pane: one agent session → a plain single bury;
		// several → a group into a new workspace (see buryPane).
		if ($class['kind'] === 'pane') {
			return $this->buryPane($class['value'], $force, $autoConfirm);
		}

		// A labelled surface id matches ONE field; a bare identifier uses the generic
		// cascade (surface ref/id, session-id prefix, title substring).
		$matches = $class['kind'] === 'single'
			? $this->matchByField($this->liveSessions(), $class['field'], $class['value'])
			: $this->resolveLiveByIdentifier($id);

		if (!$matches) {
			$this->cli->exitErr("No live session matches '{$id}'.");
			return self::NO_NOTE_TARGET;
		}

		if (count($matches) > 1) {
			$this->cli->msg("'{$id}' is ambiguous — matches " . count($matches) . ' live session(s):', 'yellow');
			foreach ($matches as $m) {
				$this->cli->msg(sprintf(
					'  %s  idle=%ds  %-20.20s  %.40s  %s',
					substr($m['session_id'], 0, 8),
					$m['idle_seconds'] ?? 0,
					$m['workspace_title'] ?? '',
					$m['tab_title'] ?? '',
					$m['cwd'] ?? ''
				));
			}
			$this->cli->exitErr("'{$id}' is ambiguous — narrow it or pass a full session-id.");
			return self::NO_NOTE_TARGET;
		}

		$match = $matches[0];
		$selfSurfaceId = $this->selfSurfaceId();
		$selfSessionId = $this->selfSessionId();
		if ($selfSessionId && ($match['session_id'] ?? null) === $selfSessionId) {
			$this->cli->exitErr('Refusing to bury the caller\'s own session.');
			return self::NO_NOTE_TARGET;
		}
		if ($selfSurfaceId && (($match['surface_id'] ?? null) === $selfSurfaceId || ($match['surface_ref'] ?? null) === $selfSurfaceId)) {
			$this->cli->exitErr('Refusing to bury the caller\'s own session.');
			return self::NO_NOTE_TARGET;
		}

		return $this->buryIds([$match['session_id']], $autoConfirm, $force);
	}

	/**
	 * Live candidate rows: the ONE source text, --porcelain, --json and the bury picker
	 * all read. With $withVerdict each row is annotated here (annotateVerdicts) and
	 * confident-done rows sort first — so no view can show a verdict another lacks.
	 */
	public function candidates(bool $withVerdict = false): array {
		$rows = $this->filterSelf($this->liveSessions(), $this->selfSurfaceId(), $this->selfSessionId());
		$rows = array_values(array_filter($rows, fn($r) => $r['idle_seconds'] !== PHP_INT_MAX));
		usort($rows, function ($a, $b) {
			return $b['idle_seconds'] <=> $a['idle_seconds']
				?: strcmp($a['session_id'], $b['session_id']);
		});

		$out = [];
		$busyReasons = [];
		foreach ($rows as $r) {
			// The busy probe is a screen read, so it goes to the transport that reported
			// the row — a herdr pane ref means nothing to cmux, and the wrong screen
			// would answer "busy?" about somebody else's session. The null a failed read
			// returns is passed through, not coalesced: this column has to agree with
			// what bury will actually do, and bury refuses a surface it cannot read.
			$reason = $this->busyReason(
				(int) $r['idle_seconds'],
				self::IDLE_FLOOR_DEFAULT,
				$this->driveRow($r, fn() => $this->readLastScreen($r['surface_ref'], $r['workspace_ref'], self::STATUSLINE_TAIL_LINES))
			);
			$busyReasons[] = $reason;
			$out[] = $this->candidateRowFor($r, $reason !== null);
		}
		return $withVerdict ? $this->rankByVerdict($this->annotateVerdicts($out, $busyReasons)) : $out;
	}

	/** p(done) at or above this sorts a row into the "probably safe to bury" band. */
	const VERDICT_DONE_BAND = 0.85;

	public function verdictCachePath(): string { return $this->storeRoot() . '/verdicts.json'; }

	/**
	 * Annotate each candidate with verdict / p_done / verdict_source. A RANKING HINT
	 * only — nothing gates a bury on it.
	 *
	 * Cheap answers first, model last: an 'active' busy read is working, a codex row or
	 * a transcript with no assistant text has no verdict, a hotline STATUS line is done,
	 * and an unchanged message reuses its cached verdict. Only what is left reaches the
	 * model, and the first failure stops asking — a down server would otherwise cost one
	 * timeout per row. The cache stores verdicts and hashes, never message text.
	 *
	 * @param array<int,?string> $busyReasons busyReason() per row, same order.
	 */
	public function annotateVerdicts(array $rows, array $busyReasons): array {
		$classifier = $this->stateClassifier();
		$none  = ['verdict' => null, 'p_done' => null, 'verdict_source' => 'unavailable'];
		$cache = $this->readVerdictCache();
		$fresh = [];
		$pending = [];

		foreach ($rows as $i => $r) {
			$sid = (string) $r['session_id'];
			if (($busyReasons[$i] ?? null) === 'active') {
				$rows[$i] += ['verdict' => 'working', 'p_done' => null, 'verdict_source' => 'busy'];
				continue;
			}
			$text = ($r['agent'] ?? 'claude') === 'claude'
				? $this->artifacts->lastAssistantText($sid, $r['cwd'] ?? null)
				: null;
			if ($text === null || $text === '') { $rows[$i] += $none; continue; }

			if ($hit = $classifier->statusLineVerdict($text)) { $rows[$i] += $hit; continue; }

			$fp = $classifier->fingerprint($text);
			$c  = $cache[$sid] ?? null;
			if ($c && ($c['fp'] ?? '') === $fp && ($c['model'] ?? '') === $classifier->resolveModel()) {
				$fresh[$sid] = $c;
				$rows[$i] += ['verdict' => $c['verdict'], 'p_done' => (float) $c['p_done'], 'verdict_source' => 'cache'];
				continue;
			}
			$pending[$i] = [$text, $fp];
		}

		$failed = false;
		$n = 0;
		foreach ($pending as $i => [$text, $fp]) {
			if ($failed) { $rows[$i] += $none; continue; }
			$this->verdictProgress(++$n, count($pending));
			$v = $classifier->classify($text);
			if ($v['verdict'] === null) {
				$failed = true;
				$rows[$i] += $none;
				$this->verdictProgress(0, 0);
				$this->cli->errStderr("graveyard: no bury-candidate verdicts from {$classifier->resolveModel()}: {$v['error']}");
				continue;
			}
			$fresh[(string) $rows[$i]['session_id']] = ['fp' => $fp, 'model' => $classifier->resolveModel(), 'verdict' => $v['verdict'], 'p_done' => $v['p_done']];
			$rows[$i] += ['verdict' => $v['verdict'], 'p_done' => $v['p_done'], 'verdict_source' => 'model'];
		}
		if ($n && !$failed) { $this->verdictProgress(0, 0); }

		// Rewritten to this run's sessions only, so it never outgrows the live set.
		if ($fresh != $cache) { $this->writeVerdictCache($fresh); }

		return $rows;
	}

	/** PURE. Confident-done rows first (idle-desc), then the rest in their existing idle order. */
	public function rankByVerdict(array $rows): array {
		$band = fn($r) => ($r['p_done'] ?? null) !== null && $r['p_done'] >= self::VERDICT_DONE_BAND;
		$top  = array_values(array_filter($rows, $band));
		$rest = array_values(array_filter($rows, fn($r) => !$band($r)));
		return array_merge($top, $rest);
	}

	protected function readVerdictCache(): array {
		$raw = @file_get_contents($this->verdictCachePath());
		$data = $raw === false ? null : json_decode($raw, true);
		return is_array($data) ? $data : [];
	}

	protected function writeVerdictCache(array $cache): void {
		$path = $this->verdictCachePath();
		if (!is_dir(dirname($path))) { @mkdir(dirname($path), 0755, true); }
		$tmp = $path . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false) {
			@rename($tmp, $path);
		}
	}

	/** Progress on stderr, tty only, so captured --json/--porcelain stdout stays clean. ($done=0 clears.) */
	protected function verdictProgress(int $done, int $total): void {
		$on = $this->verdictProgress ?? (defined('STDERR') && stream_isatty(STDERR));
		if (!$on) { return; }
		$this->cli->msgStderr($done ? "\r  classifying {$done}/{$total}…" : "\r\033[K", '', false);
	}

	/**
	 * PURE. The verdict as a short badge: 'done 93%', 'done? 42%' (done, but below the
	 * sort-first band), 'waiting', 'working', '?' — '' when none was asked for.
	 */
	public function verdictBadge(array $r): string {
		if (!array_key_exists('verdict_source', $r) || $r['verdict_source'] === null) { return ''; }
		if (($r['verdict'] ?? null) === null) { return '?'; }
		if ($r['verdict'] !== 'done' || ($r['p_done'] ?? null) === null) { return (string) $r['verdict']; }
		return ($r['p_done'] >= self::VERDICT_DONE_BAND ? 'done ' : 'done? ') . (int) round($r['p_done'] * 100) . '%';
	}

	/** PURE. Column width the badges need — 0 when no row was classified, so --no-verdict output is unchanged. */
	public function verdictBadgeWidth(array $rows): int {
		$w = 0;
		foreach ($rows as $r) { $w = max($w, mb_strlen($this->verdictBadge($r))); }
		return $w;
	}

	/**
	 * PURE. One live-session row reduced to a candidate row.
	 *
	 * `buryable` marks agents bury has gates for. Both Claude and codex now do
	 * (codex via buryCodexOne's own, stronger gates); anything else is listed but
	 * refused, so a caller offering a bury can tell which rows would bounce.
	 */
	public function candidateRowFor(array $r, bool $busy): array {
		$agent = $r['agent'] ?? 'claude';

		return [
			'session_id'      => $r['session_id'],
			'agent'           => $agent,
			// Carried, not re-derived: a candidate row is a view of a union row, and both
			// the [herdr] tag and the --json field read where the session lives from here.
			'transport'       => $r['transport'] ?? 'cmux',
			'idle_seconds'    => $r['idle_seconds'],
			'cwd'             => $r['cwd'],
			'workspace_title' => $r['workspace_title'],
			'tab_title'       => $r['tab_title'],
			'busy'            => $busy,
			'buryable'        => in_array($agent, ['claude', 'codex'], true),
			'surface_ref'     => $r['surface_ref'],
			'workspace_ref'   => $r['workspace_ref'],
			// Locators for --json: a consumer joins a candidate to the live multiplexer
			// on these without a second lookup.
			'surface_id'      => $r['surface_id'] ?? null,
			'pane_ref'        => $r['pane_ref'] ?? null,
			'window_ref'      => $r['window_ref'] ?? null,
			'pid'             => $r['pid'],
			'model'           => $r['model'],
			'skip_perms'      => $r['skip_perms'],
			'targetable'      => $r['targetable'] ?? true,
			'reason'          => $r['reason'] ?? '',
			// Carried for the same reason liveSessions() carries it: whatever reaches
			// buryOne must still know a codex session's recorded sandbox/approval, or
			// resurrect replays nothing and widens it.
			'opts'            => $r['opts'] ?? [],
		];
	}

	/**
	 * PURE: single tab-separated porcelain line for a candidate row. No trailing newline.
	 * Columns: session_id, idle_seconds, busy|idle, targetable|UNTARGETABLE, workspace_title,
	 * cwd, reason, agent, transport, verdict, p_done, verdict_source. The verdict columns
	 * are empty when the row has no verdict (or none was asked for), and are appended for
	 * the same positional reason agent/transport were.
	 *
	 * agent/transport are APPENDED, not slotted in beside the title they describe: these
	 * columns are positional, so anything already reading fields 1-7 has to keep working.
	 * Both are named explicitly rather than left blank for the default pairing — a
	 * porcelain consumer should never have to infer 'claude' or 'cmux' from an empty field.
	 *
	 * Note column 5 is the WORKSPACE title, while the human line shows the TAB title. That
	 * predates the transport work and is deliberate — a workspace title is the stabler
	 * handle to script against — but it does mean the tab title is not available here.
	 */
	public function formatCandidatePorcelain(array $row): string {
		return implode("\t", [
			$row['session_id'],
			(string) $row['idle_seconds'],
			$row['busy'] ? 'busy' : 'idle',
			($row['targetable'] ?? true) ? 'targetable' : 'UNTARGETABLE',
			$row['workspace_title'],
			$row['cwd'],
			$row['reason'] ?? '',
			(string) ($row['agent'] ?? 'claude'),
			(string) ($row['transport'] ?? 'cmux'),
			(string) ($row['verdict'] ?? ''),
			($row['p_done'] ?? null) === null ? '' : sprintf('%.2f', $row['p_done']),
			(string) ($row['verdict_source'] ?? ''),
		]);
	}

	public function idleHuman(int $secs): string {
		if ($secs >= 86400) { return floor($secs / 86400) . 'd'; }
		if ($secs >= 3600)  { return floor($secs / 3600) . 'h'; }
		if ($secs >= 60)    { return floor($secs / 60) . 'm'; }
		return $secs . 's';
	}

	/** PURE: a candidate row reduced to the stable JSON-friendly field set (idle_seconds stays numeric). */
	public function candidatesJson(array $rows): array {
		return array_map(function ($r) {
			$isHerdr = ($r['transport'] ?? 'cmux') === 'herdr';
			return [
				'session_id'      => $r['session_id'] ?? '',
				'agent'           => $r['agent'] ?? 'claude',
				// Which multiplexer hosts it. An agent reading this needs it for the same
				// reason the text view marks it: it says where the session actually is.
				'transport'       => $r['transport'] ?? 'cmux',
				'idle_seconds'    => (int) ($r['idle_seconds'] ?? 0),
				'busy'            => (bool) ($r['busy'] ?? false),
				'buryable'        => (bool) ($r['buryable'] ?? (($r['agent'] ?? 'claude') === 'claude')),
				'targetable'      => (bool) ($r['targetable'] ?? true),
				'reason'          => $r['reason'] ?? '',
				'workspace_title' => $r['workspace_title'] ?? '',
				'tab_title'       => $r['tab_title'] ?? '',
				'cwd'             => $r['cwd'] ?? '',
				// A ranking hint, null when unknown or not asked for (--no-verdict).
				'verdict'         => $r['verdict'] ?? null,
				'p_done'          => $r['p_done'] ?? null,
				'verdict_source'  => $r['verdict_source'] ?? null,
				// Locators, null when the row lacks one. Every key on every row: consumers
				// join on these names.
				'surface_id'      => $r['surface_id'] ?? null,
				'surface_ref'     => $r['surface_ref'] ?? null,
				'pane_ref'        => $r['pane_ref'] ?? null,
				'workspace_ref'   => $r['workspace_ref'] ?? null,
				// herdr rows hold their TAB id in window_ref (a cmux window has no herdr
				// counterpart). Relabelled on the way out so no consumer reads a tab as a window.
				'window_ref'      => $isHerdr ? null : ($r['window_ref'] ?? null),
				'tab_ref'         => $isHerdr ? ($r['window_ref'] ?? null) : null,
			];
		}, $rows);
	}

	/** PURE: buried tombstones as {workspaces:[{group_id,title,sessions[]}], sessions:[loose...]}. */
	/** PURE. A JSON workspace entry gains the plot's note when its members carry one. */
	protected function withPlotNote(array $ws, array $members): array {
		if (isset($members[0]['plot_note'])) { $ws['note'] = $members[0]['plot_note']; }
		return $ws;
	}

	public function lsJson(array $tombs): array {
		[$groups, $loose] = $this->groupTombstones($tombs);
		$workspaces = [];
		foreach ($groups as $gid => $members) {
			$workspaces[] = $this->withPlotNote([
				'group_id' => $gid,
				'title'    => $members[0]['group_title'] ?? '',
				'sessions' => array_map(fn($t) => $this->searchRowJson($t), $members),
			], $members);
		}
		return [
			'workspaces' => $workspaces,
			'sessions'   => array_map(fn($t) => $this->searchRowJson($t), $loose),
		];
	}

	public function printCandidates(bool $porcelain, bool $json = false, bool $withVerdict = true): void {
		$rows = $this->candidates($withVerdict);
		if ($json) { echo json_encode($this->candidatesJson($rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"; return; }
		if ($porcelain) {
			foreach ($rows as $r) { echo $this->formatCandidatePorcelain($r) . "\n"; }
			return;
		}
		if (!$rows) { $this->cli->msg('No buryable sessions.', 'yellow'); return; }
		$w    = $this->termWidth();
		$home = getenv('HOME') ?: '';
		// Once for the whole list, not per row: the column has to be the same width on
		// every line to line the descriptions up, and 0 means don't reserve it at all.
		$kindW    = $this->candidateKindWidth($rows);
		$verdictW = $this->verdictBadgeWidth($rows);
		foreach ($rows as $r) {
			$targetable = $r['targetable'] ?? true;
			$this->cli->msg($this->candidateLine($r, $w, $home, $kindW, $verdictW), $targetable ? '' : 'yellow');
			if (!$targetable) {
				$this->cli->msg($this->ellipsizeText('          ⚠ ' . $r['reason'], $w), 'yellow');
			}
			if (!($r['buryable'] ?? true)) {
				$this->cli->msg($this->ellipsizeText(
					'          ⚠ ' . ($r['agent'] ?? '?') . ' has no bury gates — it will be refused', $w
				), 'yellow');
			}
		}
	}

	/**
	 * PURE. What kind of session this row is, as a single label, or '' for the default.
	 *
	 * Agent and transport are TWO AXES: `codex` says which agent runs, `herdr` says
	 * which multiplexer hosts it, and any combination is possible. One label carries
	 * both and names only what departs from the default, because Claude-under-cmux is
	 * the overwhelming majority and marking it would be noise on every row.
	 *
	 * Why it is worth showing at all: a codex row is real and idle but bury refuses it
	 * (dotfiles-nvf), and a herdr row lives somewhere else entirely — so where you go
	 * to look at it, and whether bury will touch it, both read off this.
	 */
	public function candidateKindLabel(array $r): string {
		$parts = [];
		$agent = (string) ($r['agent'] ?? 'claude');
		if ($agent !== '' && $agent !== 'claude') { $parts[] = $agent; }
		$transport = (string) ($r['transport'] ?? 'cmux');
		if ($transport !== '' && $transport !== 'cmux') { $parts[] = $transport; }

		return implode('/', $parts);
	}

	/**
	 * PURE. Column width the kind labels need across these rows — 0 when every row is
	 * the default pairing.
	 *
	 * Zero means the column is not reserved at all, which is what keeps a cmux-only,
	 * Claude-only install's `candidates` output byte-identical to what it was before
	 * graveyard learned a second transport existed.
	 */
	public function candidateKindWidth(array $rows): int {
		$w = 0;
		foreach ($rows as $r) { $w = max($w, mb_strlen($this->candidateKindLabel($r))); }
		return $w;
	}

	/** PURE. Right-pad to a column width by DISPLAY length — sprintf's %-Ns counts bytes. */
	private function padTo(string $text, int $width): string {
		return $text . str_repeat(' ', max(0, $width - mb_strlen($text)));
	}

	/** PURE. One width-bounded candidate line: id · idle · state · [verdict ·] [kind ·] title · cwd (· ⚠ if untargetable). */
	public function candidateLine(array $r, int $width, string $home, int $kindWidth = 0, int $verdictWidth = 0): string {
		$id    = substr((string) $r['session_id'], 0, 8);
		$idle  = $this->idleHuman((int) $r['idle_seconds']);
		$state = ($r['busy'] ?? false) ? 'busy' : 'idle';
		$flag  = ($r['targetable'] ?? true) ? '' : ' ⚠';
		$title = $this->stripGlyph((string) ($r['tab_title'] ?? ''));
		if ($title === '' || $title === 'Terminal') { $title = (string) ($r['workspace_title'] ?? ''); }
		if ($title === '') { $title = '(untitled)'; }
		$left = sprintf('%s  %-4s %-4s', $id, $idle, $state);
		if ($verdictWidth > 0) {
			$left .= ' ' . $this->padTo($this->verdictBadge($r), $verdictWidth);
		}
		// Padded even when this row's label is empty, so the descriptions line up down
		// the list instead of stepping in and out around the marked rows.
		if ($kindWidth > 0) {
			$left .= ' ' . $this->padTo($this->candidateKindLabel($r), $kindWidth);
		}

		$avail = $width - mb_strlen($left) - 2 - mb_strlen($flag);
		if ($avail < 24) {
			return $left . '  ' . $this->ellipsizeText($title, max(0, $avail)) . $flag;
		}
		$cwdMax   = min(40, intdiv($avail, 2));
		$shortCwd = $this->shortenCwd((string) ($r['cwd'] ?? ''), $home, $cwdMax);
		$titleTxt = $this->ellipsizeText($title, $avail - 2 - mb_strlen($shortCwd));
		return $left . '  ' . $titleTxt . '  ' . $shortCwd . $flag;
	}

	public function buryIds(array $sessionIds, bool $autoConfirm, bool $force = false): array {
		$ids = array_values(array_unique(array_filter($sessionIds, fn($s) => $s !== '')));
		if (!$ids) { $this->cli->msg('No session ids given.', 'yellow'); return self::NO_NOTE_TARGET; }

		// Only when BOTH identifications came up empty is the guard actually off — a
		// herdr caller has no CMUX_SURFACE_ID and never did, and naming that variable
		// here told it self-protection was gone when the ancestry path had it covered.
		if ($this->selfSurfaceId() === null && $this->selfSessionId() === null) {
			$this->cli->msg('Warning: cannot identify the calling session (no surface handle, no claude ancestor) — self-protection is disabled; verify your targets.', 'yellow');
		}

		$selfSessionId = $this->selfSessionId();
		$resolved = [];
		$missing  = [];
		foreach ($ids as $sid) {
			$fresh = $this->resolveLiveBySessionId($sid);
			if (!$fresh) { $missing[] = $sid; continue; }
			$resolved[] = $fresh;
		}
		if ($missing) {
			foreach ($missing as $sid) {
				$this->cli->msg("  Session {$sid} is not currently live — skipping.", 'yellow');
			}
		}
		if ($selfSessionId && in_array($selfSessionId, $ids, true)) {
			$this->cli->exitErr('Refusing to bury the caller\'s own session.');
		}
		if (!$resolved) { $this->cli->msg('No live sessions to bury.', 'yellow'); return self::NO_NOTE_TARGET; }

		$this->cli->msg('Sessions to bury:', 'yellow');
		foreach ($resolved as $s) {
			$this->cli->msg(sprintf('  %s  idle=%ds  %-20.20s  %.40s',
				substr($s['session_id'], 0, 8), $s['idle_seconds'], $s['workspace_title'], $s['tab_title']));
		}
		if (!$autoConfirm && !$this->cli->confirm('Bury these ' . count($resolved) . ' session(s)?')) {
			$this->cli->msg('Aborted.', 'yellow'); return self::NO_NOTE_TARGET;
		}

		$n = 0;
		foreach (array_map(fn($s) => $s['session_id'], $resolved) as $sid) {
			$fresh = $this->resolveLiveBySessionId($sid);
			if (!$fresh) { $this->cli->msg("  Session {$sid} is gone — skipping.", 'yellow'); continue; }
			if ($this->buryOne($fresh, $force, true)) { $n++; }
		}
		$this->cli->successMsg("Buried {$n} of " . count($resolved) . ' session(s).');

		// One id asked for and one session buried is the ONE case with a single note
		// target — the plain `bury <ref>` and a picker that chose one row both land here.
		// Asking for several is the bulk case: no single target, and a prompt per session
		// would be noise.
		return (count($ids) === 1 && $n === 1)
			? ['note_target' => ['kind' => 'session', 'id' => (string) $resolved[0]['session_id']]]
			: self::NO_NOTE_TARGET;
	}

	public function buryIdle(int $thresholdSecs, bool $autoConfirm): void {
		$sessions = $this->filterSelf($this->liveSessions(), $this->selfSurfaceId(), $this->selfSessionId());

		$unknown = array_values(array_filter($sessions, fn($s) => $s['idle_seconds'] === PHP_INT_MAX));
		if ($unknown) {
			$this->cli->msg('  Skipping ' . count($unknown) . ' session(s) with unmeasurable idle time (no transcript found).', 'yellow');
		}
		$sessions = array_values(array_filter($sessions, fn($s) => $s['idle_seconds'] !== PHP_INT_MAX));

		$stale = array_values(array_filter($sessions, fn($s) => $s['idle_seconds'] >= $thresholdSecs));
		if (!$stale) { $this->cli->msg('No sessions idle past the threshold.', 'yellow'); return; }

		$this->cli->msg('Sessions to bury (idle >= ' . $thresholdSecs . 's):', 'yellow');
		foreach ($stale as $s) {
			$this->cli->msg(sprintf('  %s  idle=%ds  %-20.20s  %.40s',
				substr($s['session_id'], 0, 8), $s['idle_seconds'], $s['workspace_title'], $s['tab_title']));
		}
		if (!$autoConfirm && !$this->cli->confirm('Bury these ' . count($stale) . ' session(s)?')) {
			$this->cli->msg('Aborted.', 'yellow'); return;
		}
		$ids = array_map(fn($s) => $s['session_id'], $stale);
		$n = 0;
		foreach ($ids as $sid) {
			$fresh = $this->resolveLiveBySessionId($sid);
			if (!$fresh) { $this->cli->msg("  Session {$sid} is gone — skipping.", 'yellow'); continue; }
			if ($this->buryOne($fresh, false, true)) { $n++; }
		}
		$this->cli->successMsg("Buried {$n} of " . count($ids) . ' session(s).');
	}

	public function pickAndBury(bool $autoConfirm, bool $withVerdict = true): array {
		$cands = $this->candidates($withVerdict);
		if (!$cands) { $this->cli->msg('No buryable sessions.', 'yellow'); return self::NO_NOTE_TARGET; }

		if (trim((string) shell_exec('command -v fzf 2>/dev/null')) !== '') {
			$ids = $this->pickWithFzf($cands);
		} else {
			$ids = $this->pickWithRepl($cands);
		}

		if (!$ids) { $this->cli->msg('Nothing selected.', 'yellow'); return self::NO_NOTE_TARGET; }
		// Picking exactly one row is a single-session bury like any other, so buryIds
		// reports its note target and the picker path gets the offer for free.
		return $this->buryIds($ids, $autoConfirm);
	}

	public function pickWithFzf(array $cands): array {
		$selfBin = $_SERVER['argv'][0];
		$resolved = realpath($selfBin);
		if ($resolved !== false) { $selfBin = $resolved; }

		$lines = [];
		foreach ($cands as $r) {
			$badge = $this->verdictBadge($r);
			$label = sprintf(
				'%s  %s  %s%s  %s',
				$this->idleHuman((int) $r['idle_seconds']),
				($r['busy'] ? 'busy' : 'idle') . ($badge !== '' ? "  {$badge}" : ''),
				$r['workspace_title'] ?: '',
				$r['tab_title'] ? ' / ' . $r['tab_title'] : '',
				$r['cwd']
			);
			$lines[] = $r['session_id'] . "\t" . $label;
		}

		$tmp = tempnam(sys_get_temp_dir(), 'gy-pick-');
		file_put_contents($tmp, implode("\n", $lines));

		$preview = escapeshellarg('php ' . $selfBin . ' _preview {1}');
		$cmd = 'fzf --multi --with-nth=2.. --delimiter="\t" --preview ' . $preview . ' --preview-window=right:60%:wrap';
		$out = shell_exec('cat ' . escapeshellarg($tmp) . ' | ' . $cmd . ' 2>/dev/null');
		@unlink($tmp);

		$ids = [];
		foreach (explode("\n", (string) $out) as $line) {
			$line = rtrim($line, "\r");
			if ($line === '') { continue; }
			$parts = explode("\t", $line, 2);
			$ids[] = $parts[0];
		}
		return $ids;
	}

	public function pickWithRepl(array $cands): array {
		$verdictW = $this->verdictBadgeWidth($cands);
		foreach ($cands as $i => $r) {
			$this->cli->msg(sprintf(
				'%2d) %s  idle=%-5.5s  %-5.5s %s %-20.20s  %s',
				$i + 1,
				substr($r['session_id'], 0, 8),
				$this->idleHuman((int) $r['idle_seconds']),
				$r['busy'] ? 'busy' : 'idle',
				$this->padTo($this->verdictBadge($r), $verdictW),
				($r['workspace_title'] ?: '') . ($r['tab_title'] ? ' / ' . $r['tab_title'] : ''),
				$r['cwd']
			));
		}

		while (true) {
			$line = (string) $this->cli->ask('Select (e.g. 1 3 5, 2-4, a=all, p<n>=preview, q=quit): ');
			$line = trim($line);
			if ($line === '' || strtolower($line) === 'q') { return []; }
			if (strtolower($line) === 'a') {
				return array_map(fn($r) => $r['session_id'], $cands);
			}
			if (preg_match('/^p(\d+)$/i', $line, $m)) {
				$idx = (int) $m[1] - 1;
				if (!isset($cands[$idx])) {
					$this->cli->msg('No such candidate.', 'yellow');
					continue;
				}
				$r = $cands[$idx];
				$this->cli->msg($this->driveRow($r, fn() => $this->readLastScreen($r['surface_ref'], $r['workspace_ref'], 40)) ?? '(could not read the screen)');
				continue;
			}
			$indices = $this->parseReplSelection($line, count($cands));
			if (!$indices) {
				$this->cli->msg('No valid selections.', 'yellow');
				continue;
			}
			$ids = [];
			foreach ($indices as $idx) {
				$ids[] = $cands[$idx]['session_id'];
			}
			return array_values(array_unique($ids));
		}
	}

	/** PURE: parse a REPL selection line ("1 3 5", "2-4") into 0-based indices within [0, count). Out-of-range tokens are warned and skipped. */
	public function parseReplSelection(string $line, int $count): array {
		$indices = [];
		foreach (preg_split('/\s+/', trim($line)) as $token) {
			if ($token === '') { continue; }
			if (preg_match('/^(\d+)-(\d+)$/', $token, $m)) {
				$start = (int) $m[1];
				$end   = (int) $m[2];
				if ($start > $end) { [$start, $end] = [$end, $start]; }
				for ($n = $start; $n <= $end; $n++) {
					$idx = $n - 1;
					if ($idx >= 0 && $idx < $count) { $indices[] = $idx; }
					else { $this->cli->msg("  Ignoring out-of-range selection: {$n}", 'yellow'); }
				}
			} elseif (preg_match('/^(\d+)$/', $token, $m)) {
				$n   = (int) $m[1];
				$idx = $n - 1;
				if ($idx >= 0 && $idx < $count) { $indices[] = $idx; }
				else { $this->cli->msg("  Ignoring out-of-range selection: {$n}", 'yellow'); }
			} else {
				$this->cli->msg("  Ignoring unrecognized token: {$token}", 'yellow');
			}
		}
		return array_values(array_unique($indices));
	}

	public function printPreview(string $sessionId): void {
		$s = $this->resolveLiveBySessionId($sessionId);
		if (!$s) { echo "(session no longer live)\n"; return; }
		echo sprintf(
			"cwd: %s\nmodel: %s\nidle: %s\n\n",
			$s['cwd'],
			$s['model'] ?: '(unknown)',
			$this->idleHuman((int) $s['idle_seconds'])
		);
		echo $this->driveRow($s, fn() => $this->readLastScreen($s['surface_ref'], $s['workspace_ref'], 40)) ?? "(could not read the screen)\n";
	}

	/**
	 * peek <id>: one-shot rendered preview of a LIVE session's recent genuine turns,
	 * read from its JSONL (not the terminal screen, not /export) so JT can inspect what
	 * a session was doing before approving a bury — without the interactive picker.
	 */
	public function peekSession(string $id, int $turns = 6): void {
		$matches = $this->resolveLiveByIdentifier($id);
		if (!$matches) {
			$this->cli->exitErr("No live session matches '{$id}'.");
		}
		if (count($matches) > 1) {
			$this->cli->msg("'{$id}' is ambiguous — matches " . count($matches) . ' live session(s):', 'yellow');
			foreach ($matches as $m) {
				$this->cli->msg(sprintf('  %s  %-20.20s  %s', substr($m['session_id'], 0, 8), $m['workspace_title'] ?? '', $m['cwd'] ?? ''));
			}
			$this->cli->exitErr("Narrow it or pass a full session-id.");
		}
		$s = $matches[0];

		$w = $this->termWidth();
		$home = getenv('HOME') ?: '';
		$this->cli->msg($this->ellipsizeText(substr($s['session_id'], 0, 8) . '  ' . $this->stripGlyph((string) ($s['tab_title'] ?: $s['workspace_title'])), $w), 'cyan');
		$this->cli->msg($this->ellipsizeText(sprintf('%s   %s   idle %s', $this->shortenCwd((string) $s['cwd'], $home, max(20, $w - 30)), $s['model'] ?: '(unknown)', $this->idleHuman((int) $s['idle_seconds'])), $w), 'cyan');
		if (!($s['targetable'] ?? true)) {
			$this->cli->msg('⚠ untargetable: ' . $s['reason'], 'yellow');
		}
		$this->cli->msg('');

		// Codex keeps its turns in a rollout, so reading a Claude jsonl found nothing and
		// `peek <codex-id>` printed a header followed by "(no genuine conversation turns
		// found)" for every codex session. Both agents normalise to the same turn shape, so
		// they share the renderer.
		if ($this->rowAgent($s) === 'codex') {
			$rollout  = $this->codexRolloutReadPath((string) $s['session_id']);
			$rendered = $rollout === ''
				? ''
				: $this->renderNormalizedTurns($this->codexRollout()->genuineTurns($rollout), $turns);
			echo $rendered !== '' ? $rendered : "(no genuine conversation turns found)\n";
			return;
		}

		$jsonl = $this->artifacts->jsonlPathFor($s['session_id'], $s['cwd']);
		$entries = [];
		if (is_file($jsonl)) {
			$fh = fopen($jsonl, 'r');
			while (($line = fgets($fh)) !== false) {
				$e = json_decode($line, true);
				if ($e) { $entries[] = $e; }
			}
			fclose($fh);
		}
		$rendered = $this->renderTurns($entries, $turns);
		echo $rendered !== '' ? $rendered : "(no genuine conversation turns found)\n";
	}

	/**
	 * PURE-ish: render the last $limit genuine user/assistant turns from decoded JSONL
	 * entries as readable lines. Skips synthetic resume turns AND slash-command noise
	 * (both classified by Cmux::isSyntheticEntry) and tool-only turns with no text.
	 * Remaining text is tag-stripped, whitespace-collapsed, and truncated.
	 */
	/**
	 * PURE. Genuine conversation turns from decoded JSONL entries: user/assistant turns
	 * that are not synthetic/command noise (Cmux::isSyntheticEntry) and carry text.
	 * Returns [['role'=>'user'|'assistant','text'=>string], ...] with text tag-stripped
	 * and whitespace-collapsed. Shared by renderTurns (peek) and gate 2.
	 */
	public function genuineTurns(array $entries): array {
		$out = [];
		foreach ($entries as $e) {
			$type = $e['type'] ?? '';
			if ($type !== 'user' && $type !== 'assistant') { continue; }
			if ($this->artifacts->isSyntheticEntry($e)) { continue; }

			$content = $e['message']['content'] ?? '';
			$text = '';
			if (is_string($content)) {
				$text = $content;
			} elseif (is_array($content)) {
				foreach ($content as $c) {
					if (is_array($c) && ($c['type'] ?? '') === 'text') { $text .= ($text === '' ? '' : ' ') . ($c['text'] ?? ''); }
				}
			}
			$text = trim(preg_replace('/\s+/', ' ', preg_replace('/<[^>]+>/', ' ', $text)));
			if ($text === '') { continue; } // tool-only / empty turn
			$out[] = ['role' => $type, 'text' => $text];
		}
		return $out;
	}

	public function renderTurns(array $entries, int $limit = 6, int $width = 160): string {
		return $this->renderNormalizedTurns($this->genuineTurns($entries), $limit, $width);
	}

	/**
	 * PURE. Render ALREADY-NORMALIZED turns ([['role'=>..,'text'=>..], ...]).
	 *
	 * Split out from renderTurns() so codex can share it: CodexRollout produces this exact
	 * shape from a rollout, and the alternative was a second copy of the glyph-and-truncate
	 * logic that would drift from this one.
	 */
	public function renderNormalizedTurns(array $normalized, int $limit = 6, int $width = 160): string {
		$turns = [];
		foreach ($normalized as $t) {
			// Collapsed here, not by the callers: one turn is one line. Claude's turns arrive
			// pre-collapsed by genuineTurns(), but a codex turn keeps its newlines because
			// the markdown archive needs them, and a multi-line peek row breaks the glyph
			// alignment that makes the output scannable.
			$flat = trim(preg_replace('/\s+/', ' ', (string) $t['text']));
			$text = mb_strlen($flat) > $width ? mb_substr($flat, 0, $width - 1) . '…' : $flat;
			$turns[] = ($t['role'] === 'user' ? '❯ ' : '⏺ ') . $text;
		}
		$turns = array_slice($turns, -$limit);
		return $turns ? implode("\n", $turns) . "\n" : '';
	}

	/**
	 * Needles for GATE 2 (dotfiles-c8a fix): the text of the LAST $count genuine turns
	 * from a session's JSONL. Matching on the tail (not the first turn) survives
	 * compaction, session bridging, and machine-caveat/skill-preamble opening turns —
	 * all of which mean the first turn may be absent from the rendered /export, while
	 * recent turns are always present.
	 */
	public function recentTurnNeedles(string $sessionId, string $cwd, int $count = 6): array {
		$jsonl = $this->artifacts->jsonlPathFor($sessionId, $cwd);
		if (!is_file($jsonl)) { return []; }
		$tail = [];
		foreach (new \SplFileObject($jsonl) as $line) {
			$entry = json_decode($line, true);
			if (!is_array($entry)) { continue; }
			foreach ($this->genuineTurns([$entry]) as $turn) {
				$tail[] = $turn['text'];
				if ($count > 0 && count($tail) > $count) { array_shift($tail); }
			}
		}
		return array_slice($tail, -$count);
	}

	/**
	 * PURE. GATE 2: does the exported transcript belong to the target? Passes if ANY of
	 * the session's recent genuine turns appears in the rendered transcript. Returns
	 * true when there are no usable needles (cannot assert → do not block).
	 */
	public function transcriptBelongsToSession(string $transcriptText, array $needles): bool {
		$hasNeedle = false;
		foreach ($needles as $n) {
			if (trim((string) $n) === '') { continue; }
			$hasNeedle = true;
			if ($this->transcriptMatchesSession($transcriptText, (string) $n)) { return true; }
		}
		return !$hasNeedle;
	}
}
