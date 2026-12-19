---
name: lunaroute-delegate
description: "Delegate authorized work to GLM or DeepSeek through Lunaroute using pi-glm, pi-deepseek, luna-glm or luna-deepseek. Use for explicit delegation requests, including Herdr workers, pi-inbox steering and Hotline replies."
---

# Delegate to GLM or DeepSeek

Prefer Pi for a new worker. Herdr starts it by name and tracks readiness.
Use the Claude wrapper when requested or when the worker needs Claude plugins.
Both use Lunaroute. Send only material authorized for that provider.

| Request | Pi model | Claude wrapper command |
|---|---|---|
| pi-glm / luna-glm | lunaroute/glm-5.3 | `npx @lunaroute/cli@0.14.8 run claude --model glm-5.3` |
| pi-deepseek / luna-deepseek | lunaroute/deepseek-4.1-flash | `npx @lunaroute/cli@0.14.8 run claude --model deepseek-4.1-flash` |

Check `pi --list-models lunaroute` and the local shell aliases for drift.
In an interactive shell, pass Claude flags directly to `luna-glm` and
`luna-deepseek`, for example `luna-deepseek --resume <session-id>`.
The aliases supply the `--` separator. Add it yourself before Claude flags
when using the expanded commands.
Use expanded commands because noninteractive shells may skip aliases.
Pass Claude's own flags after `--`: `lunaroute run` reads `-p` as its
`--profile`, so `... run claude --model X -p "hi"` fails with "Not logged
in" even when `lunaroute whoami` is signed in. Headless: `... -- -p "hi"`.
Keep the requested model. If unspecified, ask which one.

## New worker

Verify Herdr membership before controlling panes. With HERDR_ENV=1 use the
inherited HERDR_PANE_ID. Otherwise run `herdr agent list` and require exactly
one result.agents entry with agent_session.kind=id, matching harness and
agent_session.value equal to the caller's trusted session ID. Use its pane_id.
Never guess from focus. Without a verified pane, use an explicitly identified
live worker below or report the blocker.

Set parent to that pane ID and cwd to the authorized working directory.
Give the worker a unique name, task, file ownership, constraints, checks and
report destination. Avoid concurrent edits to the same files.

```sh
herdr pane split --pane "$parent" --direction right --cwd "$cwd" --no-focus
```

Set pane to result.pane.pane_id. For Pi, set model from the table and task to
the full work order. Record the name and session ID for follow-ups.

```sh
sid=$(python3 -c 'import uuid; print(uuid.uuid4())')
name="pi-$sid"
herdr agent start "$name" --kind pi --pane "$pane" -- --model "$model" --session-id "$sid"
```

Check success and readiness before submitting once. For asynchronous work
omit --wait and include the Hotline instructions below in the task.

```sh
herdr agent prompt "$name" "$task" --wait
herdr agent read "$name" --lines 80
```

A fresh Pi can drop the first prompt (or send-text) while it is still
drawing its startup screen, even after `agent start` reports ready. After
sending, read the pane: no `Working` line and 0.0% context means the task
never arrived, so send it once more. That is not a retry of submitted work.

If blocked or timed out, inspect the same worker before retrying.
Use `herdr agent wait "$name"` to resume waiting. Verify results and changes.

For Claude, put the exact wrapper command from the table in wrapper and run
`herdr pane run "$pane" "$wrapper"` in the fresh shell. Confirm readiness,
model and the new pane's Claude session ID via Herdr before using Hotline
Send with that ID. A generic Hotline dial may start a different model.

## Existing workers and replies

For a live Pi outside Herdr, verify the model and full session ID against the
intended worker and its live pi-inbox registry entry. Use one delivery route.
A busy Pi receives a steer. An idle Pi starts a turn.

```sh
pi-inbox-send --to "$sid" --from "$caller_kind" "$task"
```

For Claude or Codex callers, omit pi-inbox's --reply-to since it generates a
Pi-only reply. For asynchronous replies, resolve the installed Hotline Send
script (skills/send/scripts/send.py) on the same host. Include its absolute
path, the trusted caller ID, and the worker ID in the work order. Instruct
the worker to substitute those values and send its report as one argument.

```sh
python3 "$send_script" "$caller_id" "$report" --sender-id "$sid" --sender-name "$name" --reply-line ""
```

For Claude workers use their Claude session ID as sid. If Hotline is unavailable,
use Herdr read for a managed worker. Queued or sent means submission only.
Check actual output, test results and the diff before reporting completion.
