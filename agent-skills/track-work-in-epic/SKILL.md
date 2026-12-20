---
name: track-work-in-epic
description: "Keep every todo of a multi-step task in a beads epic labeled with this session's id, so the work survives compaction, resume and handoff. Use when you accept multi-step work, when a new todo, deferred item or 'circle back later' comes up mid-task, after a compaction (the post-compact hook lists your labeled beads), before ending a long turn or handing off, and whenever someone says 'track this', 'put it in the epic', 'don't lose this' or 'what's still open'."
---

# Track Work in an Epic

Compaction summaries drop queue items. The epic is the record of work in progress; the summary is not. Anything not in the epic should be treated as forgotten.

## Find or create the epic

1. Check for one already labeled for this session:
   `env -u BEADS_DIR bd -C <db> list --label session:$CLAUDE_CODE_SESSION_ID`
2. None? Create it in the right database:
   - The repo's own beads db when the working repo has one (`.beads/` at or above it; `bd where` confirms).
   - Otherwise the machine-wide db: `bd -C ~/.beads-global`.
   ```bash
   env -u BEADS_DIR bd -C <db> create "<goal in a few words>" -t epic --json
   env -u BEADS_DIR bd -C <db> label add <epic-id> session:$CLAUDE_CODE_SESSION_ID
   ```
   Work already has an epic (an existing issue, a run epic, an assigned bead)? Label that one instead of making a second.

Always run bd with `env -u BEADS_DIR` and an explicit `-C <db>`: some harnesses set `BEADS_DIR`, and plain `bd` then writes silently to the wrong database.

## Keep it current

- **One child per todo, the moment it exists**: steps you plan, items you defer, questions waiting on the user, follow-ups you promise. `bd create "<todo>" --parent <epic-id>`.
- **Close a child when it lands**, with the commit or result: `bd close <id> -r "landed in <sha>"`.
- **Record state and decisions** with `bd update <epic-id> --append-notes "..."`. Never `--notes`: it replaces everything already there.
- **Update before you stop.** Before ending a long turn, going idle or handing off, the open children should match what is really open.

## After a compaction

A post-compact hook prints the beads labeled with this session. Before acting:

1. `bd -C <db> show <epic-id>` and `bd -C <db> list --parent <epic-id>`.
2. Compare with the summary. Where they disagree, trust the epic and check the work itself (git log, files, PRs) to settle it.
3. Add anything the summary knows that the epic lacks, then continue.

No beads listed but you are mid-task? Find or create the epic now (above) before doing more work.

## Handoffs and new sessions

A session keeps its id across compaction and `/resume`. A fork or handoff starts a new id: the new session adds its own `session:` label to the same epic (keep the old label) and names the epic id in the handoff.

## Cleanup

Beads in `~/.beads-global` closed more than 60 days ago are deleted by a daily job. Repo databases are never cleaned automatically: their beads may be cited from GitHub. Close what is done; do not delete.
