# Agent Instructions

JT's personal dotfiles: shell config, CLI utilities (`bin/`, mostly PHP) and agent tooling, symlinked into `$HOME` by `php symdotfiles` (`testrun` previews, `hard` overwrites existing files, `--dirsonly` links only directories).

**This repo is public.** Never commit secrets, tokens, keys, internal hostnames or URLs, or machine names and roles. Think twice about detailed security notes too (threat models, key locations, auth workarounds), because they help someone who is casing the owner. Private material goes in `private/`, which is gitignored; reference it from the public file. When in doubt, use `private/`.

**It runs on macOS and Linux.** Shared files must work on both or be gated by a platform check, with no hardcoded `/Users/JT/` or `/opt/homebrew/`. Platform-only settings have their own files:

| | macOS | Linux | Shared |
|---|---|---|---|
| Zsh | `.macoszshrc` | `.linuxzshrc` | `.zshrc` |
| Git | `.gitconfig-macos` | `.gitconfig-linux` | `.gitconfig` |

`symdotfiles` links the right git file to `~/.gitconfig-local`.

**Machines:** read `private/machines.md` before you send background work, long-running agents or CI to a remote box, and update it when a machine's role, alias or specs change.

## CLI commands

Before any work on a PHP command, read `.claude/skills/author-cli-commands/SKILL.md`. It covers attributed handlers, dispatch, help, completion and testing. New authoring guidance goes there, not here.

- Commands that build help with `$cli->getHelp()` are the older procedural style. They still work; `.cursorrules` has examples and `src/CLI/Helpers.php` has the `$cli` methods. Write new and migrated commands the attributed way.
- Keep `bin/<tool>` thin and put the logic in a class under `src/`, because PHPUnit can't test entry scripts. Classes autoload by PSR-4, so if you need a `require_once` for one, the file is in the wrong place. File and directory case must match the namespace, or it breaks on Linux.
- Indent with tabs. Exit 0 for success and 1 for an error.

**A command's interface changes in one piece.** When behavior, flags, arguments, subcommands or output change, update these in the same change: `--help`, the Zsh completion, and every skill or doc that teaches the command. Search `agent-skills/` and `.claude/skills/` for its name. Agents decide how to use a command from its skill, so a stale one sends them the wrong way without any error.

**Several views of the same records read one accessor.** `graveyard ls`, `search`, `page` and `--json` all read `Graveyard::tombstones()`, never `readIndex()['tombstones']`. Sharing only the renderer isn't enough: `ls` and `search` once shared one and still diverged, because each read the index itself and only `ls` added the `live` flag. Memoize anything expensive in the accessor, and test that the views' sources agree (`tests/Graveyard/GraveyardLaunchSafetyTest.php`).

**Mechanisms that sync the same tree load one exclusion list.** This covers git, rsync, a watcher's ignore pattern and any script that copies. With separate lists, a file excluded from one and not the other looks "present here, absent there" on every run, so the same wrong fix repeats forever and the logs look normal. Test that the lists come from one source. Put `.beads`, `.git` and live databases in it, because a database copied mid-write is corrupt.

## Testing

Write the failing test first for any behavior change under `src/`, and commit it with the change. The exception is the `bin/` entry seam (`passthru`, editor launches, `exit()`, prompts). If you want to skip a test because the logic is in a bin script, move the logic.

- **Shelling seams:** when a class calls another program, inject a stub binary, as `Godo::resolvePath` does with `GODO_DIRMAP_BIN` (`tests/Godo/GodoTest.php`).
- **Tests that need `bd` behavior** use [bd-fake](https://github.com/jtsternberg/bd-fake) (`npm install -g github:jtsternberg/bd-fake#v0.1.0`, symlinked as `bd` first on the test PATH), not a hand-written stub.
- **What to run:** Run a test only when your change could make it fail, and be able to say how. Comments, docs, deletions nothing calls and a test that already passed on this exact code need no run. Name the file (`vendor/bin/phpunit <file>`), and run `composer test` only when the change reaches shared code whose callers you can't list.
- **A slow test is a defect,** because a slow suite gets run less. Put real sleeps, servers, model or network calls and wide file walks behind an injected seam. If one has to be slow, say why in the test.

Tests extend `JT\Tests\TestCase`. To try a command for real, follow `.claude/skills/verify/SKILL.md`.

## Agent skills

- **For every project:** `agent-skills/<name>/SKILL.md`. `symdotfiles` links it for both Claude Code and Codex. Keep it portable: everything it needs sits in its own directory, with no `${CLAUDE_PLUGIN_ROOT}`, and with a Codex fallback for `$ARGUMENTS`, inline `!` context and Claude tool names. If it uses `${CLAUDE_SKILL_DIR}`, assign it in each code block and tell Codex next to it to substitute the skill's directory. A skill for only one of the two needs an explicit install map.
- **For this repo only:** `.claude/skills/<name>/SKILL.md`.
- Any other `.md` in `agent-skills/<name>/` becomes a Claude slash command. Prefer a skill.

A skill anywhere else is never loaded. Read the `agent-skills` block in `symdotfiles` before you add another location.

## Tracking work

Use `bd` (beads) for all task tracking here, with no markdown TODO lists or other trackers. `bd ready` shows open work, `bd update <id> --claim` takes it, and `bd close <id> --reason "…"` finishes it. File what you find along the way with `--deps discovered-from:<id>`. `bd prime` prints the full workflow.

## Finishing

Work here is done when it is pushed, because unpushed work gets stranded on one machine. Commit straight to `master` and push without asking:

1. File beads for anything left over, and close what you finished.
2. If code changed, `composer test` passes.
3. `git pull --rebase`, then read what you're about to publish: `git log -p --no-color origin/master..HEAD`. Look for anything private. Also run `gitleaks git --log-opts="--no-color origin/master..HEAD"` where it's installed. Without `--no-color`, the gitconfig's forced color makes it scan 0 commits and still report "no leaks found", so check the commit count. It finds keys, but not hostnames or security notes.
4. `bd dolt push` and `git push`, then check that `git status` says you're up to date with origin.

Clean up only the branches and stashes you created. Other agents work in this repo too.
