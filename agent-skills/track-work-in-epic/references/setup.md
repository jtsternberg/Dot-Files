## Set up the epic

1. **Work already has an epic or issue bead** (an assigned bead, a run epic, a tracked issue)? Label that one; don't make a second:
   `env -u BEADS_DIR bd -C <db> label add <epic-id> <label>`
2. **Otherwise create one** in `<db>`: the repo's own beads db when the working repo has one, else the machine-wide `~/.beads-global`.
   ```bash
   env -u BEADS_DIR bd -C <db> create "<goal in a few words>" -t epic --json
   env -u BEADS_DIR bd -C <db> label add <epic-id> <label>
   ```
3. **Add a child for each todo you already know about**, including deferred items and questions waiting on the user:
   `env -u BEADS_DIR bd -C <db> create "<todo>" --parent <epic-id>`

Always run bd with `env -u BEADS_DIR` and an explicit `-C <db>`: some harnesses set `BEADS_DIR`, and plain `bd` then writes silently to the wrong database.
