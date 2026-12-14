"""A Codex statusline provider using newline-delimited MCP over stdio."""

import json
from pathlib import Path
import subprocess
import sys
import time


URI = "ui://workspace-statusline/footer"
TOOL = {
    "name": "statusline",
    "title": "Workspace Status",
    "description": "Show workspace, Git, and thread usage in the Codex footer.",
    "inputSchema": {"type": "object", "properties": {}},
    "_meta": {
        "openai/ui": {"entrypoints": [{"type": "statusline", "resourceUri": URI}]}
    },
}


def text(value, color):
    return {"type": "text", "props": {"color": color}, "children": [value]}


def row(children):
    return {"type": "row", "props": {"gap": 2, "rowGap": 0, "wrap": "wrap"}, "children": children}


def workspace_path(cwd):
    home = Path.home()
    try:
        aliases = json.loads((home / ".dirmap.json").read_text())
    except (OSError, ValueError):
        aliases = {}
    matches = [
        name for name, path in aliases.items()
        if name and isinstance(path, str)
        and path.replace("~", str(home), 1).rstrip("/") == cwd.rstrip("/")
    ] if isinstance(aliases, dict) else []
    if matches:
        return [min(matches, key=len), Path(cwd).name or cwd]
    if cwd == str(home) or cwd.startswith(f"{home}/"):
        cwd = "~" + cwd[len(str(home)):]
    parts = cwd.split("/")
    if len(cwd) > 50 and len(parts) > 5:
        cwd = "/".join([*parts[:3], f"‹‹{len(parts) - 5}››", *parts[-2:]])
    return [cwd]


def git_branch(cwd):
    try:
        result = subprocess.run(
            ["git", "--no-optional-locks", "-C", cwd,
             "status", "--porcelain=v2", "--branch", "-z"],
            capture_output=True, text=True, errors="replace", timeout=0.5, check=True,
        )
    except (OSError, subprocess.SubprocessError):
        return None
    entries = iter(result.stdout.split("\0"))
    branch = commit = ""
    staged = unstaged = False
    for entry in entries:
        if entry.startswith("# branch.head "):
            branch = entry.removeprefix("# branch.head ")
        elif entry.startswith("# branch.oid "):
            commit = entry.removeprefix("# branch.oid ")
        elif entry.startswith("? "):
            unstaged = True
        elif entry.startswith(("1 ", "2 ", "u ")):
            staged |= entry[2] != "."
            unstaged |= entry[3] != "."
            if entry.startswith("2 "):
                next(entries, None)  # The old rename path is a separate NUL record.
    if not branch:
        return None
    if branch == "(detached)":
        branch = commit[:8]
    markers = ("●" if unstaged else "") + ("✚" if staged else "")
    return text(f"⎇ {branch}" + (f" {markers}" if markers else ""), "yellow" if markers else "green")


METER_WIDTH = 12


def meter(percent):
    blocks = round(max(0, min(100, percent)) * METER_WIDTH / 100)
    return f"{'█' * blocks}{'░' * (METER_WIDTH - blocks)} {percent:.0f}%"


def rate_limit_meter(label, window):
    bar = meter(window["used_percent"])
    segment = text(f"{label} {bar}", "status-limit")
    minutes = window.get("window_minutes")
    reset = window.get("resets_at")
    if minutes and minutes > 0 and reset is not None:
        duration = minutes * 60
        elapsed = duration - (reset - int(time.time()))
        if 0 <= elapsed <= duration:
            cell = min(METER_WIDTH - 1, elapsed * METER_WIDTH // duration)
            segment["children"] = [f"{label} {bar[:cell]}", text("│", "yellow"), bar[cell + 1:]]
    return segment


def render(state):
    thread = state.get("thread", {})
    model = thread.get("model", {})
    model_label = model.get("display_name") or "Codex"
    if effort := model.get("reasoning_level"):
        model_label += f" ({effort})"
    top = [text(model_label, "status-model")]
    if cwd := thread.get("workspace", {}).get("cwd"):
        top.extend(text(part, "status-path") for part in workspace_path(cwd))
        if branch := git_branch(cwd):
            top.append(branch)

    usage = thread.get("usage", {})
    cost = (usage.get("cost") or {}).get("total_cost_usd")
    if cost is not None:
        top.append(text(f"${cost:.2f}", "status-metadata"))

    bottom = []
    context = usage.get("context", {})
    used = context.get("used_tokens")
    size = context.get("context_window_size")
    percent = context.get("used_percentage")
    if percent is None and used is not None and size:
        percent = used / size * 100
    if percent is not None:
        label = f"ctx {meter(percent)}"
        if used is not None and size:
            label += f" ({used / 1000:.0f}k/{size / 1000:.0f}k)"
        bottom.append(text(label, "status-usage"))

    limits = state.get("account", {}).get("rate_limits", [])
    limit = next((entry for entry in limits if entry["limit_id"] == "codex"), None)
    if limit is None and len(limits) == 1:
        limit = limits[0]
    if limit:
        for key, fallback in (("primary_limit", "limit"), ("secondary_limit", "2nd limit")):
            if window := limit.get(key):
                minutes = window.get("window_minutes")
                labels = {300: "5h", 10080: "7d"}
                label = labels.get(minutes, f"{minutes}m" if minutes else fallback)
                bottom.append(rate_limit_meter(label, window))
    if thread_id := thread.get("id"):
        bottom.append(text(thread_id, "status-thread"))
    return {"type": "col", "props": {"gap": 0}, "children": [row(top), *([row(bottom)] if bottom else [])]}


def respond(method, params):
    if method == "initialize":
        return {
            "protocolVersion": "2025-06-18",
            "capabilities": {"tools": {}, "resources": {}},
            "serverInfo": {"name": "workspace-statusline", "version": "1.0"},
        }
    if method == "ping":
        return {}
    if method == "tools/list":
        return {"tools": [TOOL]}
    if method == "tools/call":
        if params.get("name") != TOOL["name"]:
            raise ValueError("Unknown tool name")
        return {
            "content": [{"type": "text", "text": f"The statusline resource is {URI}."}]
        }
    if method == "resources/list":
        return {
            "resources": [
                {"name": "footer", "uri": URI, "mimeType": "application/json"}
            ]
        }
    if method == "resources/templates/list":
        return {"resourceTemplates": []}
    if method == "resources/read":
        if params.get("uri") != URI:
            raise ValueError("Unknown resource URI")
        state = params.get("_meta", {}).get("com.openai/codex-statusline-state", {})
        return {
            "contents": [
                {
                    "uri": URI,
                    "mimeType": "application/json",
                    "text": json.dumps(render(state), ensure_ascii=False),
                }
            ]
        }
    raise KeyError(method)


def main():
    for line in sys.stdin.buffer:
        reply = {"jsonrpc": "2.0", "id": None}
        try:
            request = json.loads(line)
            if not isinstance(request, dict) or not isinstance(
                request.get("method"), str
            ):
                reply["error"] = {"code": -32600, "message": "Invalid request"}
            elif "id" not in request:
                continue
            else:
                reply["id"] = request["id"]
                reply["result"] = respond(request["method"], request.get("params", {}))
        except json.JSONDecodeError:
            reply["error"] = {"code": -32700, "message": "Parse error"}
        except KeyError:
            reply["error"] = {"code": -32601, "message": "Method not found"}
        except (TypeError, ValueError, AttributeError):
            reply["error"] = {"code": -32602, "message": "Invalid parameters"}
        print(json.dumps(reply), flush=True)


if __name__ == "__main__":
    main()
