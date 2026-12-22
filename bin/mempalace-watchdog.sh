#!/bin/bash
# =============================================================================
# mempalace-watchdog.sh -- daily health watchdog for the local mempalace palace.
# By Justin Sternberg <me@jtsternberg.com>
#
# WHY THIS EXISTS
#   On 2026-07-08 mempalace's quarantine_stale_hnsw renamed the palace's HNSW
#   vector segment away as "corrupt"; ChromaDB's auto-purged WAL could not
#   replay, permanently losing ~47k vectors (the palace's entire first month).
#   The palace was fully re-embedded 2026-08-28 (347k+ drawers, divergence 0).
#   The guard that did it, quarantine_stale_hnsw, still renames segments away
#   as of mempalace 3.10.0, which added a third trigger to it (impossible
#   header.bin counts, #2146) -- upstream
#   https://github.com/MemPalace/mempalace/issues/2510 (open). Its sibling
#   quarantine_invalid_hnsw_metadata (#1710, closed 2026-09-15) is NOT safe
#   either: on 2026-11-23, under 3.12.0, it renamed the segment to *.corrupt-*
#   over a torn index_metadata.pickle and ~641k vectors went unsearchable until
#   a 2026-12-10 `repair --mode from-sqlite`. This watchdog guards against a
#   repeat until both paths are fixed, then removes itself (see SELF-RETIREMENT).
#
# WHAT IT WATCHES (each check independent; one failure never stops the rest;
# read-only toward the palace except outward rsync copies):
#   1. drawers sqlite/HNSW divergence            (MemPalace/mempalace#1710)
#   2. quarantine event: *.drift-* / *.corrupt-* dirs, or new hook.log quarantine lines
#   3. the filtered-search fallback missing from the installed build (#2373 --
#      hand-applied through 3.9.0, upstream since 3.10.0)
#   4. a stale palace backup to the Secondary volume
#   5. a newer mempalace release / movement on #1710 / #2373 / #2510 (network; quiet on
#      network failure -- never false-alerts over flaky wifi)
#   6. SELF-RETIREMENT once the durable fix is demonstrably installed
#
# INSTALL / SCHEDULE
#   This script + its LaunchAgent plist (com.jt.mempalace-watchdog.plist, beside
#   this file) live in the dotfiles repo and are git-tracked. Install with:
#       mempalace-watchdog.sh install
#   which symlinks the tracked plist into ~/Library/LaunchAgents and bootstraps
#   it. Scheduled daily at 9:23am (StartCalendarInterval). Uninstall with
#   'mempalace-watchdog.sh uninstall'; 'status' prints launchd + log state.
#
# SELF-RETIREMENT
#   When BOTH #1710 (quarantine_invalid_hnsw_metadata) and #2510
#   (quarantine_stale_hnsw -- the guard that actually destroyed this palace) are
#   closed AND the installed build postdates both closures, the
#   watchdog writes a persistent "retired" marker in the state dir, boots out
#   and removes its LaunchAgent *symlink*, and exits. Every later run sees the
#   marker and exits immediately. It never deletes the tracked script or plist
#   out of the git repo -- the marker, log, and state dir are the record.
#
# LOG:   ~/.local/state/mempalace-watchdog/watchdog.log
# STATE: ~/.local/state/mempalace-watchdog/   (offsets, raw check output, marker)
#
# Env overrides (testing):
#   WATCHDOG_MEMPALACE_ROOT   default ~/.mempalace
#   WATCHDOG_STATE_DIR        default ~/.local/state/mempalace-watchdog
#   WATCHDOG_SECONDARY        default /Volumes/Secondary
#   WATCHDOG_NO_NOTIFY=1      log notifications, don't post them
#   WATCHDOG_NO_RETIRE=1      report retirement eligibility, don't actually retire
#   WATCHDOG_STEP_LIMIT       seconds allowed per backup step, default 3600
#   WATCHDOG_BIN_PREFIX       dir searched before everything else on PATH (stubs)
#   WATCHDOG_PY               default /usr/bin/python3
#   WATCHDOG_ASSUME_MOUNTED=1 treat WATCHDOG_SECONDARY as a mounted volume
#   WATCHDOG_SKIP_DIVERGENCE / _PATCH / _BACKUP / _NETWORK = 1
# =============================================================================

# launchd hands us a bare environment; everything below needs a real PATH.
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:/usr/sbin:/sbin"
[[ -n "${WATCHDOG_BIN_PREFIX:-}" ]] && PATH="$WATCHDOG_BIN_PREFIX:$PATH"

set -uo pipefail

# Resolve our own directory so the tracked plist beside us is found regardless
# of clone path or how launchd invoked us.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly SCRIPT_DIR
readonly LABEL="com.jt.mempalace-watchdog"
readonly REPO_PLIST="$SCRIPT_DIR/${LABEL}.plist"
readonly PLIST="$HOME/Library/LaunchAgents/${LABEL}.plist"

MP_ROOT="${WATCHDOG_MEMPALACE_ROOT:-$HOME/.mempalace}"
STATE_DIR="${WATCHDOG_STATE_DIR:-$HOME/.local/state/mempalace-watchdog}"
SECONDARY="${WATCHDOG_SECONDARY:-/Volumes/Secondary}"

PALACE="$MP_ROOT/palace"
HOOK_LOG="$MP_ROOT/hook_state/hook.log"
LOG="$STATE_DIR/watchdog.log"
LOCK_DIR="$STATE_DIR/run.lock"
OFFSET_FILE="$STATE_DIR/hook.offset"
RETIRED_MARKER="$STATE_DIR/retired"
BACKUP_ROOT="$SECONDARY/mempalace-palace-backup"
PRESERVE_ROOT="$SECONDARY/mempalace-drift-preserve"
STAGING="$STATE_DIR/staging"          # internal disk; holds the DB copy being checked

readonly DIVERGENCE_THRESHOLD=2000
# chroma purges embeddings_queue as it flushes, so a rebuilt index replays only
# the WAL tail -- 1,223 of 401,254 vectors when measured on 2026-09-16. This
# backup is the only full copy of the palace's vectors, and its age is the
# re-mine window after any quarantine or rebuild, so the window is two days
# rather than the week it used to be. The daily 9:23 run backs up only when the
# newest copy has reached this age. Seven kept spans about two weeks at this
# cadence, so corruption already in the newest copy is still recoverable from an
# earlier one.
readonly BACKUP_MAX_AGE_DAYS=2
readonly BACKUP_KEEP=7
readonly MINE_WAIT_SECONDS=1200
# Each backup step gets this long before it is killed and reported.
readonly STEP_LIMIT="${WATCHDOG_STEP_LIMIT:-3600}"
# Left free on the internal disk after staging the database.
readonly STAGING_RESERVE_KB=$((5 * 1024 * 1024))
readonly PY="${WATCHDOG_PY:-/usr/bin/python3}"   # stdlib only -- no third-party imports below

mkdir -p "$STATE_DIR" 2>/dev/null

log() { printf '%s  %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >>"$LOG"; }

# Notification = osascript popup AND a log line. Healthy runs never call this.
notify() {
    local msg="$1"
    log "NOTIFY: $msg"
    if [[ -n "${WATCHDOG_NO_NOTIFY:-}" ]]; then
        log "  (notification suppressed: WATCHDOG_NO_NOTIFY)"
        return 0
    fi
    local esc="${msg//\\/\\\\}"; esc="${esc//\"/\\\"}"
    osascript -e "display notification \"$esc\" with title \"mempalace watchdog\"" \
        >/dev/null 2>&1 || log "  WARN: osascript notification failed"
}

# Upstream state changes once and then stays changed: an issue stays closed, a
# release stays the latest. Alerting on the state rather than on the change
# meant "#1710 is CLOSED and 3.10.0 shipped after it" fired every morning from
# 2026-09-16 on, including after the upgrade it was asking for. notify_once
# fires when <token> differs from what a key last alerted on -- so a given
# (condition, release) pair is announced exactly once, and a genuinely new
# release re-arms it.
notify_once() {
    local key="$1" token="$2" msg="$3"
    local stamp="$STATE_DIR/notified-$key"
    if [[ -f "$stamp" && "$(cat "$stamp" 2>/dev/null)" == "$token" ]]; then
        log "  (already notified for $key=$token, staying quiet)"
        return 0
    fi
    notify "$msg"
    # The redirect itself is what fails on an unwritable state dir, and the
    # shell reports that to its own stderr, so the subshell carries the mute.
    ( printf '%s\n' "$token" >"$stamp" ) 2>/dev/null \
        || log "  WARN: could not record notify stamp $stamp"
}

# Volume-mounted test that a leftover /Volumes/<name> directory cannot fake.
# A stale empty /Volumes/Secondary dir shares the root filesystem's device, so
# `df` reports the root fs and falsely looks "mounted". A real mount has its own
# device number, distinct from its parent /Volumes.
volume_mounted() {
    local target="$1" dev parent
    [[ -d "$target" ]] || return 1
    [[ -n "${WATCHDOG_ASSUME_MOUNTED:-}" ]] && return 0
    dev="$(stat -f %d "$target" 2>/dev/null)"   || return 1
    parent="$(stat -f %d "$(dirname "$target")" 2>/dev/null)" || return 1
    [[ -n "$dev" && "$dev" != "$parent" ]]
}

# ---------------------------------------------------------------------------
# INSTALL / UNINSTALL / STATUS
# ---------------------------------------------------------------------------
cmd_install() {
    local uid; uid="$(id -u)"
    if [[ ! -f "$REPO_PLIST" ]]; then
        echo "error: tracked plist not found at $REPO_PLIST" >&2; exit 1
    fi
    if ! plutil -lint "$REPO_PLIST" >/dev/null; then
        echo "error: $REPO_PLIST failed plutil -lint" >&2; exit 1
    fi
    if [[ -f "$RETIRED_MARKER" ]]; then
        echo "note: clearing prior retirement marker ($RETIRED_MARKER) -- reactivating."
        rm -f "$RETIRED_MARKER"
        log "INSTALL: cleared retirement marker; watchdog reactivated."
    fi
    mkdir -p "$HOME/Library/LaunchAgents"
    launchctl bootout "gui/$uid/$LABEL" >/dev/null 2>&1   # ignore "not loaded"
    rm -f "$PLIST"
    ln -s "$REPO_PLIST" "$PLIST"
    launchctl bootstrap "gui/$uid" "$PLIST"
    launchctl enable "gui/$uid/$LABEL" >/dev/null 2>&1
    log "INSTALL: symlinked $PLIST -> $REPO_PLIST and bootstrapped gui/$uid/$LABEL."
    echo "installed: $PLIST -> $REPO_PLIST"
    echo "scheduled daily 9:23am. It does not run at load; run manually to test:"
    echo "    $SCRIPT_DIR/$(basename "${BASH_SOURCE[0]}")"
    launchctl print "gui/$uid/$LABEL" 2>/dev/null | grep -E "state|program|arguments" | head -8
}

cmd_uninstall() {
    local uid; uid="$(id -u)"
    launchctl bootout "gui/$uid/$LABEL" >/dev/null 2>&1
    rm -f "$PLIST"
    log "UNINSTALL: booted out and removed $PLIST (log and state dir kept)."
    echo "uninstalled: removed $PLIST and booted out gui/$uid/$LABEL (log/state kept)."
}

cmd_status() {
    local uid; uid="$(id -u)"
    echo "== launchd =="
    launchctl print "gui/$uid/$LABEL" 2>/dev/null | grep -E "state|program|arguments|runs|last exit" | head -12 \
        || echo "  not loaded"
    echo "== plist =="
    if [[ -L "$PLIST" ]]; then echo "  $PLIST -> $(readlink "$PLIST")"
    elif [[ -e "$PLIST" ]]; then echo "  $PLIST (not a symlink)"
    else echo "  not installed"; fi
    echo "== retirement =="
    if [[ -f "$RETIRED_MARKER" ]]; then cat "$RETIRED_MARKER"; else echo "  active (not retired)"; fi
    echo "== log tail =="
    tail -n 15 "$LOG" 2>/dev/null || echo "  no log yet"
}

# ---------------------------------------------------------------------------
# Retirement lives in a function so its body is parsed and resident before we
# tear down the LaunchAgent. It writes a persistent marker (checked first on
# every future run), removes only the LaunchAgent *symlink*, and boots out --
# it never deletes the git-tracked script or plist.
# ---------------------------------------------------------------------------
retire() {
    local ver="$1"
    notify "mempalace watchdog retiring -- durable fix installed (v${ver})"
    log "RETIRE: #1710 and #2510 closed, installed v${ver} postdates both closures."
    printf 'retired %s installed=v%s (#1710 + #2510 durable fixes landed)\n' \
        "$(date '+%Y-%m-%d %H:%M:%S')" "$ver" >"$RETIRED_MARKER"
    log "RETIRE: wrote marker $RETIRED_MARKER; future runs will exit immediately."
    log "RETIRE: removing LaunchAgent symlink ($PLIST) and booting out gui/$(id -u)/${LABEL}."
    rm -f "$PLIST"                       # symlink only; tracked repo plist untouched
    launchctl bootout "gui/$(id -u)/${LABEL}" >/dev/null 2>&1
    exit 0
}

# ===========================================================================
# CHECK 1 -- drawers sqlite vs HNSW divergence
# repair-status' own "OK / within flush-lag tolerance" verdict is NOT trusted
# (that tolerance hid the original loss); we read the two counts and apply our
# own threshold.
# ===========================================================================
check_divergence() {
    if [[ -n "${WATCHDOG_SKIP_DIVERGENCE:-}" ]]; then log "[1/6] divergence: skipped"; return; fi
    local raw="$STATE_DIR/repair-status.txt"
    if ! command -v mempalace >/dev/null 2>&1; then
        notify "CHECK FAILED: mempalace CLI not on PATH -- divergence unchecked"
        return
    fi
    if ! mempalace repair-status >"$raw" 2>&1; then
        log "[1/6] divergence: repair-status exited nonzero; raw output in $raw"
    fi
    local parsed
    parsed="$("$PY" - "$raw" <<'PYEOF'
import re, sys
try:
    text = open(sys.argv[1], errors="replace").read()
except OSError as e:
    print(f"STATUS=ERROR MSG={e!r}"); raise SystemExit(0)
m = re.search(r"\[drawers\](.*?)(?=\n\s*\[|\Z)", text, re.S)
if not m:
    print("STATUS=NOPARSE"); raise SystemExit(0)
block = m.group(1)
def num(label):
    g = re.search(rf"{label}\s*:\s*([\d,]+)\s*$", block, re.M)
    return int(g.group(1).replace(",", "")) if g else None
sq, hn = num("sqlite count"), num("hnsw count")
if sq is None or hn is None:
    print(f"STATUS=INCOMPLETE SQLITE={sq} HNSW={hn}"); raise SystemExit(0)
print(f"STATUS=OK SQLITE={sq} HNSW={hn} DIFF={abs(sq - hn)}")
PYEOF
)"
    log "[1/6] divergence: $parsed  (raw: $raw)"
    case "$parsed" in
        STATUS=OK*)
            local diff; diff="${parsed##*DIFF=}"
            if (( diff > DIVERGENCE_THRESHOLD )); then
                notify "DIVERGENCE ALERT: drawers sqlite/HNSW differ by ${diff} (>${DIVERGENCE_THRESHOLD}). Do not run repair blindly -- see #1710."
            fi ;;
        STATUS=INCOMPLETE*)
            log "[1/6] hnsw count not numeric (unflushed metadata?) -- treating as inconclusive, no alert" ;;
        *)
            notify "CHECK FAILED: could not parse repair-status drawers counts ($parsed)" ;;
    esac
}

# ===========================================================================
# CHECK 2 -- quarantine events
# (a) any quarantined segment dir under the palace root  (b) new hook.log quarantine lines
# quarantine_stale_hnsw renames a segment to *.drift-*, quarantine_invalid_hnsw_metadata to
# *.corrupt-*. A palace.pre-rebuild-* archive from `repair --archive-existing` is already a
# preserved copy, so segments inside one are not re-alerted every morning.
# ===========================================================================
check_drift_dirs() {
    local found=0 d base
    while IFS= read -r d; do
        [[ -z "$d" ]] && continue
        found=1
        base="$(basename "$d")"
        notify "QUARANTINE EVENT: HNSW segment quarantined -- found $d . Drawers may be unsearchable. DO NOT let the WAL purge."
        log "[2a] quarantined segment dir: $d"
        if volume_mounted "$SECONDARY"; then
            if mkdir -p "$PRESERVE_ROOT/$base" 2>/dev/null &&
               rsync -a "$d/" "$PRESERVE_ROOT/$base/" >>"$LOG" 2>&1; then
                log "[2a] preserved -> $PRESERVE_ROOT/$base/ (original left in place)"
            else
                notify "QUARANTINE: failed to preserve $base to $PRESERVE_ROOT -- original left in place, copy it by hand"
            fi
        else
            notify "QUARANTINE: $SECONDARY not mounted -- cannot preserve $base. Mount it and preserve by hand; original left in place."
        fi
    done < <(find "$MP_ROOT" -maxdepth 8 -name '*.pre-rebuild-*' -prune -o \
        -type d \( -name '*.drift-*' -o -name '*.corrupt-*' \) -print 2>/dev/null)
    (( found == 0 )) && log "[2a] quarantined segment dirs: none under $MP_ROOT"
}

check_hook_log() {
    local marker='Quarantined (corrupt HNSW segment|invalid HNSW metadata)'
    if [[ ! -f "$HOOK_LOG" ]]; then
        log "[2b] hook.log: $HOOK_LOG not present -- nothing to scan"
        return
    fi
    local size offset hits=0
    size="$(stat -f %z "$HOOK_LOG" 2>/dev/null)" || { log "[2b] hook.log: stat failed"; return; }
    offset="$(cat "$OFFSET_FILE" 2>/dev/null)"
    [[ "$offset" =~ ^[0-9]+$ ]] || offset=""

    if [[ -z "$offset" ]]; then
        # First ever run: baseline at current size. Historical events are noted
        # but not alerted -- an alert on day one is noise about known history.
        local historical
        historical="$(grep -Ec "$marker" "$HOOK_LOG" 2>/dev/null)" || historical=0
        printf '%s\n' "$size" >"$OFFSET_FILE"
        log "[2b] hook.log: first run, baselined offset=$size (${historical} historical quarantine line(s) noted, not alerted)"
        return
    fi

    if (( size < offset )); then
        log "[2b] hook.log shrank ($size < $offset) -- rotated; rescanning from 0"
        offset=0
    fi

    if (( size == offset )); then
        log "[2b] hook.log: no new bytes since offset $offset"
        return
    fi

    local newbytes="$STATE_DIR/hook.new"
    if tail -c "+$((offset + 1))" "$HOOK_LOG" >"$newbytes" 2>/dev/null; then
        hits="$(grep -Ec "$marker" "$newbytes" 2>/dev/null)" || hits=0
        if (( hits > 0 )); then
            notify "QUARANTINE EVENT: ${hits} new HNSW quarantine line(s) in hook.log -- palace index may be destroyed (#1710)"
            grep -E "$marker" "$newbytes" >>"$LOG" 2>&1
        fi
        log "[2b] hook.log: scanned $((size - offset)) new byte(s), $hits quarantine line(s); offset -> $size"
    else
        log "[2b] hook.log: could not read new bytes; offset left at $offset"
        rm -f "$newbytes"
        return
    fi
    rm -f "$newbytes"
    printf '%s\n' "$size" >"$OFFSET_FILE"
}

# ===========================================================================
# CHECK 3 -- does the installed build still carry the filtered-search fallback?
# Resolved dynamically: the python3.X component moves on interpreter bumps.
# ===========================================================================
# mempalace 3.10.0 split searcher.py into a package, so the CLI's search()
# lives in searcher/cli_search.py there and in searcher.py at 3.9.0 and below.
# Both layouts must resolve: a resolver that knows only one reports a build it
# cannot find as a build whose fallback is missing.
resolve_searcher() {
    local p base
    for base in "$HOME"/.local/share/uv/tools/mempalace/lib/python*/site-packages/mempalace; do
        for p in "$base/searcher/cli_search.py" "$base/searcher.py"; do
            [[ -f "$p" ]] && { printf '%s\n' "$p"; return 0; }
        done
    done
    for p in cli_search.py searcher.py; do
        p="$(find "$HOME/.local/share/uv/tools/mempalace" -name "$p" -path '*/mempalace/*' -print -quit 2>/dev/null)"
        [[ -n "$p" ]] && { printf '%s\n' "$p"; return 0; }
    done
    return 1
}

check_patch() {
    if [[ -n "${WATCHDOG_SKIP_PATCH:-}" ]]; then log "[3/6] patch: skipped"; return; fi
    local searcher
    if ! searcher="$(resolve_searcher)"; then
        notify "CHECK FAILED: cannot locate the installed mempalace CLI search module -- filtered-search fallback unverified"
        return
    fi
    local verdict
    verdict="$("$PY" - "$searcher" <<'PYEOF'
import re, sys
src = open(sys.argv[1], errors="replace").read().split("\n")

def body_of(name):
    start = next((i for i, l in enumerate(src) if re.match(rf"^def {name}\(", l)), None)
    if start is None:
        return None
    end = next((j for j in range(start + 1, len(src))
                if re.match(r"^(def |class |@)", src[j])), len(src))
    return "\n".join(src[start:end])

body = body_of("search")
if body is None:
    print("NOSEARCH"); raise SystemExit(0)
# 3.12 moved the query into _cli_ranked_hits(), which search() calls; follow
# that one hop so the shipped fallback is not reported as unverifiable.
# No apostrophes in this heredoc: launchd runs /bin/bash 3.2, which misparses
# a quote inside a heredoc nested in $(...) and fails the whole script.
ranked = body_of("_cli_ranked_hits") if "_cli_ranked_hits(" in body else None
if "_query_drawers_with_filter_fallback(" in body or (
        ranked and "_query_drawers_with_filter_fallback(" in ranked):
    print("PATCHED")
elif re.search(r"=\s*col\.query\(", body):
    print("REVERTED")
else:
    print("UNKNOWN")
PYEOF
)"
    log "[3/6] patch: $verdict ($searcher)"
    case "$verdict" in
        PATCHED)  ;;
        REVERTED) notify "filtered-search fallback missing from the installed build -- upgrade mempalace (fixed upstream in 3.10.0, #2373) or re-apply the hand patch" ;;
        *)        notify "filtered-search fallback UNVERIFIABLE ($verdict) -- search() no longer matches either shape; inspect $(basename "$searcher") by hand (#2373)" ;;
    esac
}

# ===========================================================================
# CHECK 4 -- backup of the palace to the Secondary volume
# ===========================================================================
mine_running() { pgrep -f "mempalace (mine|repair)" >/dev/null 2>&1; }

# Agent hooks start a mine on most turns, so with several agents running there
# is rarely a quiet moment: waiting alone deferred every run, and a mine that
# starts after the wait tears the HNSW copy and makes .backup fail with
# "database is locked" (chroma.sqlite3 is in rollback-journal mode). So the
# backup pauses hook auto-save through MemPalace config (hooks.auto_save),
# waits only for mines already in flight, and resumes as soon as the copy is
# taken. The marker records that the watchdog paused it, so a run killed
# mid-backup is resumed by the next run, and a pause JT set himself is left alone.
HOOKS_PAUSED_MARKER="$STATE_DIR/hooks-paused"
MP_CONFIG="$MP_ROOT/config.json"

set_auto_save() {
    "$PY" - "$MP_CONFIG" "$1" <<'PYEOF'
import json, os, sys
path, mode = sys.argv[1], sys.argv[2]
with open(path) as f:
    cfg = json.load(f)
hooks = cfg.setdefault("hooks", {})
if mode == "pause":
    if hooks.get("auto_save", True) is False:
        print("already-paused")
        raise SystemExit(0)
    hooks["auto_save"] = False
else:
    hooks.pop("auto_save", None)
    if not hooks:
        cfg.pop("hooks")
tmp = path + ".watchdog-tmp"
with open(tmp, "w") as f:
    json.dump(cfg, f, indent=2)
os.replace(tmp, path)
print("ok")
PYEOF
}

pause_hooks() {
    local r
    r="$(set_auto_save pause 2>&1)"
    case "$r" in
        ok) : >"$HOOKS_PAUSED_MARKER"; log "[4/6] backup: paused hook auto-save for the copy" ;;
        already-paused) log "[4/6] backup: hook auto-save already off (not set by the watchdog); leaving it" ;;
        *) log "[4/6] backup: could not pause hook auto-save ($r); copying without the pause" ;;
    esac
}

resume_hooks() {
    [[ -f "$HOOKS_PAUSED_MARKER" ]] || return 0
    local r
    r="$(set_auto_save resume 2>&1)"
    if [[ "$r" == "ok" ]]; then
        rm -f "$HOOKS_PAUSED_MARKER"
        log "${1:-[4/6] backup}: resumed hook auto-save"
    else
        notify "MEMPALACE HOOK AUTO-SAVE STILL PAUSED: resume failed ($r) -- remove hooks.auto_save from $MP_CONFIG"
    fi
}

# Run a command under STEP_LIMIT; exits 124 when it is killed for running over.
# The command gets its own process group so helpers (rsync forks) die with it.
# A process stuck in uninterruptible disk I/O ignores even SIGKILL, so the wait
# after the kill is bounded too.
readonly LIMIT_PY='
import os, signal, subprocess, sys
def stop(*_): sys.exit(143)
signal.signal(signal.SIGTERM, stop)
p = subprocess.Popen(sys.argv[2:], start_new_session=True)
code = None
try:
    code = p.wait(timeout=float(sys.argv[1]))
except subprocess.TimeoutExpired:
    pass
finally:
    if code is None:
        try: os.killpg(p.pid, signal.SIGKILL)
        except OSError: pass
        try: p.wait(timeout=5)
        except subprocess.TimeoutExpired: pass
sys.exit(124 if code is None else code if code >= 0 else 128 - code)
'
run_limited() { "$PY" -c "$LIMIT_PY" "$STEP_LIMIT" "$@"; }

# "copy SRC DST" writes DST; "verify SRC DST" fails unless their SHA-256 match.
# F_NOCACHE keeps DST out of the page cache, so verify reads what the drive
# stored rather than what was just handed to it.
readonly COPY_PY='
import fcntl, hashlib, os, sys
mode, src, dst = sys.argv[1:4]
CHUNK = 8 * 1024 * 1024
def digest(path):
    h = hashlib.sha256()
    with open(path, "rb", buffering=0) as f:
        fcntl.fcntl(f, fcntl.F_NOCACHE, 1)
        while True:
            b = f.read(CHUNK)
            if not b: return h.hexdigest()
            h.update(b)
if mode == "copy":
    with open(src, "rb", buffering=0) as i, open(dst, "wb") as o:
        fcntl.fcntl(o, fcntl.F_NOCACHE, 1)
        while True:
            b = i.read(CHUNK)
            if not b: break
            o.write(b)
        o.flush()
        fcntl.fcntl(o, fcntl.F_FULLFSYNC)
else:
    a, b = digest(src), digest(dst)
    print("sha256 source=%s copy=%s" % (a, b))
    sys.exit(0 if a == b else 1)
'

drop_staging() { rm -rf "${STAGING:?}"; }

# backup_failed <exit code> <what failed>
backup_failed() {
    local why="$2 errored"
    [[ "$1" == 124 ]] && why="$2 hit the ${STEP_LIMIT}s time limit and was stopped"
    notify "BACKUP FAILED: $why -- see watchdog.log"
    drop_staging
    resume_hooks
}

check_backup() {
    if [[ -n "${WATCHDOG_SKIP_BACKUP:-}" ]]; then log "[4/6] backup: skipped"; return; fi
    if ! volume_mounted "$SECONDARY"; then
        notify "BACKUP: $SECONDARY not mounted -- palace backup skipped"
        return
    fi

    local newest="" age="never"
    if [[ -d "$BACKUP_ROOT" ]]; then
        newest="$(find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -name '[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]' \
                  -exec basename {} \; 2>/dev/null | sort | tail -1)"
    fi
    if [[ -n "$newest" ]]; then
        age="$("$PY" -c 'import sys,datetime; d=datetime.date(int(sys.argv[1][:4]),int(sys.argv[1][4:6]),int(sys.argv[1][6:8])); print((datetime.date.today()-d).days)' "$newest" 2>/dev/null)"
        [[ "$age" =~ ^-?[0-9]+$ ]] || age=9999
    fi
    log "[4/6] backup: newest=${newest:-none} age_days=$age (threshold ${BACKUP_MAX_AGE_DAYS})"

    if [[ "$age" != "never" ]] && (( age < BACKUP_MAX_AGE_DAYS )); then
        log "[4/6] backup: current, nothing to do"
        return
    fi

    # A killed run can leave a stale copy behind; clear it before measuring space.
    drop_staging
    local db_kb free_kb
    db_kb="$(( $(stat -f %z "$PALACE/chroma.sqlite3" 2>/dev/null || echo 0) / 1024 ))"
    free_kb="$(df -Pk "$STATE_DIR" 2>/dev/null | awk 'NR==2 {print $4}')"
    [[ "$free_kb" =~ ^[0-9]+$ ]] || free_kb=0
    if (( free_kb < db_kb + STAGING_RESERVE_KB )); then
        notify "BACKUP FAILED: checking the palace copy needs $(( (db_kb + STAGING_RESERVE_KB) / 1048576 ))G free on the internal disk, only $(( free_kb / 1048576 ))G is"
        return
    fi

    # A mine writes to the palace; copying underneath it yields a torn backup.
    # With hooks paused no new mine starts, so this only drains the ones in
    # flight. A long transcript mine has run 15 minutes.
    pause_hooks
    local waited=0
    while mine_running; do
        if (( waited >= MINE_WAIT_SECONDS )); then
            log "[4/6] backup: DEFERRED -- a mempalace mine/repair is still running after ${waited}s; will retry tomorrow"
            resume_hooks
            return
        fi
        sleep 15; waited=$((waited + 15))
    done
    (( waited > 0 )) && log "[4/6] backup: waited ${waited}s for a mine to clear"

    local stamp dest partial
    stamp="$(date '+%Y%m%d')"
    dest="$BACKUP_ROOT/$stamp"
    partial="$dest.partial"

    if [[ -d "$dest" ]]; then
        log "[4/6] backup: $dest already exists -- refreshing in place"
        partial="$dest"
    fi
    if ! mkdir -p "$partial"; then
        notify "BACKUP FAILED: cannot create $partial"
        resume_hooks
        return
    fi
    # chroma.sqlite3 is a LIVE database: editor hooks write to it continuously, so
    # a file-level copy is both torn (a store copied mid-write is a corrupt store)
    # and unreliable -- macOS /usr/bin/rsync is openrsync, which aborts with
    # "unexpected end of file" when the source grows underneath it, and on
    # 2026-09-15 that silently produced a 2.7G backup containing all five HNSW
    # segments and no database at all. The DB goes through SQLite's online-backup
    # API instead, which yields a consistent snapshot. The DB is in rollback-journal
    # mode, so a writer holding its lock makes .backup fail at once unless a busy
    # timeout lets it wait; the hook pause above keeps such writers rare.
    local rc
    log "[4/6] backup: rsync $PALACE/ -> $partial/ (HNSW segments; started $(date '+%H:%M:%S'))"
    run_limited rsync -a --delete --exclude 'chroma.sqlite3' --exclude 'chroma.sqlite3-*' \
        "$PALACE/" "$partial/" >>"$LOG" 2>&1; rc=$?
    if (( rc != 0 )); then backup_failed "$rc" "rsync of palace segments to $SECONDARY"; return; fi

    # quick_check reads pages in b-tree order, which on a spinning disk is a seek
    # per page: 2-15 hours for 8G on the USB volume, 26 when something else was
    # reading it. So the copy is checked on the internal disk, and the external
    # volume only ever sees one sequential write and one sequential read.
    local staged="$STAGING/chroma.sqlite3"
    log "[4/6] backup: sqlite3 .backup chroma.sqlite3 -> $STAGING/ (started $(date '+%H:%M:%S'))"
    if ! mkdir -m 700 "$STAGING"; then backup_failed 1 "creating $STAGING"; return; fi
    run_limited sqlite3 -cmd '.timeout 120000' "$PALACE/chroma.sqlite3" ".backup '$staged'" >>"$LOG" 2>&1; rc=$?
    if (( rc != 0 )); then backup_failed "$rc" "sqlite3 .backup of chroma.sqlite3"; return; fi
    # The copy is taken and everything below reads only the copy, so mining can resume.
    resume_hooks

    # An unreadable DB copy is worse than none: it would look like a good backup.
    local qc
    log "[4/6] backup: quick_check of the staged copy (started $(date '+%H:%M:%S'))"
    run_limited sqlite3 "$staged" 'PRAGMA quick_check;' >"$STAGING/quick_check.txt" 2>&1; rc=$?
    if (( rc == 124 )); then backup_failed "$rc" "quick_check of chroma.sqlite3"; return; fi
    qc="$(head -1 "$STAGING/quick_check.txt")"
    if (( rc != 0 )) || [[ "$qc" != "ok" ]]; then
        notify "BACKUP FAILED: the copy of chroma.sqlite3 fails quick_check ($qc) -- check the live palace"
        head -20 "$STAGING/quick_check.txt" >>"$LOG"
        drop_staging
        return
    fi
    log "[4/6] backup: chroma.sqlite3 quick_check=ok"

    log "[4/6] backup: copying the checked database -> $partial/ (started $(date '+%H:%M:%S'))"
    run_limited "$PY" -c "$COPY_PY" copy "$staged" "$partial/chroma.sqlite3" >>"$LOG" 2>&1; rc=$?
    if (( rc != 0 )); then backup_failed "$rc" "copying chroma.sqlite3 to $SECONDARY"; return; fi
    log "[4/6] backup: comparing checksums (started $(date '+%H:%M:%S'))"
    run_limited "$PY" -c "$COPY_PY" verify "$staged" "$partial/chroma.sqlite3" >>"$LOG" 2>&1; rc=$?
    if (( rc != 0 )); then backup_failed "$rc" "checksum comparison of chroma.sqlite3 on $SECONDARY"; return; fi
    log "[4/6] backup: chroma.sqlite3 checksum=ok"
    drop_staging

    [[ "$partial" != "$dest" ]] && mv "$partial" "$dest"
    log "[4/6] backup: complete -> $dest ($(du -sh "$dest" 2>/dev/null | awk '{print $1}')) at $(date '+%H:%M:%S')"

    # Prune to the newest BACKUP_KEEP dated dirs.
    local -a all=()
    while IFS= read -r line; do [[ -n "$line" ]] && all+=("$line"); done < <(
        find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -name '[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]' \
             -exec basename {} \; 2>/dev/null | sort)
    local total=${#all[@]} i victim
    if (( total > BACKUP_KEEP )); then
        for (( i = 0; i < total - BACKUP_KEEP; i++ )); do
            # Belt-and-suspenders: both halves must be non-empty and the dir an
            # 8-digit stamp, so this can never expand toward / (shellcheck SC2115).
            [[ -n "$BACKUP_ROOT" && "${all[i]}" =~ ^[0-9]{8}$ ]] || continue
            victim="$BACKUP_ROOT/${all[i]}"
            log "[4/6] backup: pruning old backup ${all[i]}"
            rm -rf "${victim:?}"
        done
    fi
    log "[4/6] backup: retained $(( total > BACKUP_KEEP ? BACKUP_KEEP : total )) of $total dated backup(s)"
}

# ===========================================================================
# CHECKS 5 & 6 -- upstream release / issue state, and self-retirement.
# Network failures are logged and stay silent: no alert fatigue over wifi.
# ===========================================================================
check_upstream() {
    if [[ -n "${WATCHDOG_SKIP_NETWORK:-}" ]]; then log "[5/6] upstream: skipped"; return; fi
    local repo="MemPalace/mempalace"      # verified from dist-info METADATA Project-URL
    local pypi="$STATE_DIR/pypi.json" i1="$STATE_DIR/issue-1710.json" i2="$STATE_DIR/issue-2373.json"
    local i3="$STATE_DIR/issue-2510.json"
    local ok=1

    curl -sSfL --max-time 25 "https://pypi.org/pypi/mempalace/json" -o "$pypi" 2>>"$LOG" \
        || { log "[5/6] upstream: PyPI fetch failed (network) -- staying quiet"; ok=0; }
    curl -sSfL --max-time 25 -H "Accept: application/vnd.github+json" \
        "https://api.github.com/repos/$repo/issues/1710" -o "$i1" 2>>"$LOG" \
        || { log "[5/6] upstream: GitHub #1710 fetch failed -- staying quiet"; ok=0; }
    curl -sSfL --max-time 25 -H "Accept: application/vnd.github+json" \
        "https://api.github.com/repos/$repo/issues/2373" -o "$i2" 2>>"$LOG" \
        || { log "[5/6] upstream: GitHub #2373 fetch failed -- staying quiet"; ok=0; }
    curl -sSfL --max-time 25 -H "Accept: application/vnd.github+json" \
        "https://api.github.com/repos/$repo/issues/2510" -o "$i3" 2>>"$LOG" \
        || { log "[5/6] upstream: GitHub #2510 fetch failed -- staying quiet"; ok=0; }
    (( ok == 0 )) && return

    local summary
    summary="$("$PY" - "$pypi" "$i1" "$i2" "$i3" "$INSTALLED_VER" <<'PYEOF'
import json, re, sys

def load(p):
    try:
        return json.load(open(p))
    except Exception as e:
        print(f"ERROR=1 MSG={type(e).__name__}")
        raise SystemExit(0)

pypi, i1, i2, i3, installed = (load(sys.argv[1]), load(sys.argv[2]), load(sys.argv[3]),
                                load(sys.argv[4]), sys.argv[5])

def key(v):
    return tuple(int(x) for x in re.findall(r"\d+", v or "")) or (0,)

latest = pypi.get("info", {}).get("version", "")
# Release date of the *installed* version -- the retirement test needs it.
files = pypi.get("releases", {}).get(installed) or []
inst_date = files[0].get("upload_time_iso_8601", "") if files else ""
# An issue can be closed by a fix that only exists on a branch. Notifying on the
# close alone cried wolf daily on 2026-09-15: #1710 closed 04:32Z and #2373 on
# 09-12, while the newest release (3.9.0, published 08-31) contained neither --
# verified by reading searcher.py out of the 3.9.0 sdist. Only a release
# published AFTER the close can possibly carry it.
lfiles = pypi.get("releases", {}).get(latest) or []
latest_date = lfiles[0].get("upload_time_iso_8601", "") if lfiles else ""

print("ERROR=0")
print(f"LATEST={latest}")
print(f"NEWER={'1' if key(latest) > key(installed) else '0'}")
print(f"INST_DATE={inst_date}")
print(f"LATEST_DATE={latest_date}")
print(f"S1710={i1.get('state','?')}")
print(f"C1710={i1.get('closed_at') or ''}")
print(f"S2373={i2.get('state','?')}")
print(f"C2373={i2.get('closed_at') or ''}")
# Retirement needs BOTH quarantine paths fixed and shipped, not just #1710.
# #1710 covers quarantine_invalid_hnsw_metadata; the vectors this watchdog exists
# to protect were destroyed through the sibling guard quarantine_stale_hnsw,
# tracked separately in #2510. A date-only gate on #1710 would retire the guard
# on any release published after its close while the real path stayed broken.
c1 = i1.get("closed_at") or ""
c3 = i3.get("closed_at") or ""
both_closed = i1.get("state") == "closed" and i3.get("state") == "closed"
retire = bool(both_closed and c1 and c3 and inst_date
              and inst_date > c1 and inst_date > c3)
print(f"RETIRE={'1' if retire else '0'}")
print(f"S2510={i3.get('state','?')}")
print(f"C2510={c3}")
# Has ANY release shipped since each close? Gates the "fix landed" notifications.
print(f"REL1710={'1' if (c1 and latest_date and latest_date > c1) else '0'}")
c2 = i2.get("closed_at") or ""
print(f"REL2373={'1' if (c2 and latest_date and latest_date > c2) else '0'}")
PYEOF
)"
    local ERROR=1 LATEST="" NEWER=0 INST_DATE="" LATEST_DATE="" S1710="?" C1710="" S2373="?" C2373="" S2510="?" C2510="" RETIRE=0 REL1710=0 REL2373=0 MSG=""
    # shellcheck disable=SC2034  # v is consumed by the eval below; shellcheck can't see through it
    while IFS='=' read -r k v; do
        [[ -z "$k" ]] && continue
        case "$k" in
            ERROR|LATEST|NEWER|INST_DATE|LATEST_DATE|S1710|C1710|S2373|C2373|S2510|C2510|RETIRE|REL1710|REL2373|MSG) eval "$k=\$v" ;;
        esac
    done <<<"$summary"

    if [[ "$ERROR" != "0" ]]; then
        log "[5/6] upstream: could not parse fetched JSON ($MSG) -- staying quiet"
        return
    fi
    log "[5/6] upstream: installed=$INSTALLED_VER (released ${INST_DATE:-unknown}) latest=$LATEST newer=$NEWER | #1710=$S1710${C1710:+ closed_at=$C1710} | #2373=$S2373${C2373:+ closed_at=$C2373} | #2510=$S2510${C2510:+ closed_at=$C2510}"

    [[ "$NEWER" == "1" ]] && \
        notify_once "release" "$LATEST" "mempalace $LATEST is available (installed $INSTALLED_VER)."

    # #1710's own fix shipped in 3.9.0; what retirement still waits on is #2510,
    # the stale-HNSW path. So a #1710 release notice is only actionable while
    # #2510 is also closed -- otherwise it asks for an upgrade that cannot
    # retire the watchdog.
    if [[ "$S1710" == "closed" && "$REL1710" == "1" && "$S2510" == "closed" ]]; then
        notify_once "fix-1710" "$LATEST" "both quarantine paths are CLOSED and $LATEST shipped after them -- upgrade mempalace, then this watchdog can retire."
    elif [[ "$S1710" == "closed" && "$REL1710" == "1" ]]; then
        log "[5/6] upstream: #1710 closed $C1710 and shipped, but #2510 ($S2510) still guards the destructive path -- staying quiet"
    elif [[ "$S1710" == "closed" ]]; then
        log "[5/6] upstream: #1710 closed $C1710 but no release since (latest $LATEST published ${LATEST_DATE:-unknown}) -- fix is not shipped, staying quiet"
    fi
    # Announce #2373 only while the installed build still needs the hand patch;
    # once check 3 finds the fallback in a build that postdates the close, the
    # upgrade being asked for has already happened.
    if [[ "$S2373" == "closed" && "$REL2373" == "1" && "$NEWER" == "1" ]]; then
        notify_once "fix-2373" "$LATEST" "upstream #2373 (CLI search crash) is CLOSED and $LATEST shipped after it -- upgrading makes the hand patch unnecessary."
    elif [[ "$S2373" == "closed" && "$REL2373" == "1" ]]; then
        log "[5/6] upstream: #2373 closed $C2373 and shipped in $LATEST, which is installed -- hand patch no longer needed"
    elif [[ "$S2373" == "closed" ]]; then
        log "[5/6] upstream: #2373 closed $C2373 but no release since -- hand patch still required"
    fi

    # --- CHECK 6: self-retirement -----------------------------------------
    if [[ "$RETIRE" == "1" ]]; then
        if [[ -n "${WATCHDOG_NO_RETIRE:-}" ]]; then
            log "[6/6] RETIREMENT ELIGIBLE (suppressed by WATCHDOG_NO_RETIRE): #1710 closed $C1710, #2510 closed $C2510, installed $INSTALLED_VER released $INST_DATE"
            return
        fi
        retire "$INSTALLED_VER"
    fi
    log "[6/6] retirement: not eligible (#1710=$S1710, #2510=$S2510, installed $INSTALLED_VER released ${INST_DATE:-unknown})"
}

# ---------------------------------------------------------------------------
# Entry: subcommands, then the daily run.
# ---------------------------------------------------------------------------
case "${1:-run}" in
    install)   cmd_install;   exit 0 ;;
    uninstall) cmd_uninstall; exit 0 ;;
    status)    cmd_status;    exit 0 ;;
    run|"")    ;;
    *) echo "usage: $(basename "${BASH_SOURCE[0]}") [run|install|uninstall|status]" >&2; exit 2 ;;
esac

# Retired? A durable fix has landed and been installed; exit before doing
# anything. Reactivate by removing the marker or running 'install'.
if [[ -f "$RETIRED_MARKER" ]]; then
    log "SKIP: retired marker present ($RETIRED_MARKER) -- watchdog has retired, not running."
    exit 0
fi

# --- concurrency guard ------------------------------------------------------
# The EXIT trap below releases the lock on a normal end, an INT and a TERM, but
# nothing releases it on a SIGKILL -- a forced logout, a shutdown mid-run, or a
# launchd kill. The leftover directory would then turn every later run into a
# logged SKIP with no notification, so the daily backup would stop silently and
# look healthy. A recorded pid that is dead, or whose process is newer than the
# lock, is therefore treated as abandoned and taken over. A live holder still
# wins: a run can take a while on a multi-gigabyte palace, and STEP_LIMIT bounds it.
lock_holder_alive() {
    local pid
    pid="$(cat "$LOCK_DIR/pid" 2>/dev/null)"
    [[ "$pid" =~ ^[0-9]+$ ]] || return 1
    kill -0 "$pid" 2>/dev/null || return 1
    # A recycled pid belonging to some unrelated process is not a holder. The
    # real holder always started before the lock it wrote.
    local lock_start proc_start
    lock_start="$(stat -f %m "$LOCK_DIR" 2>/dev/null)" || return 0
    proc_start="$(ps -o lstart= -p "$pid" 2>/dev/null)" || return 0
    proc_start="$("$PY" -c 'import sys,time,datetime; print(int(datetime.datetime.strptime(sys.argv[1].strip(), "%a %b %d %H:%M:%S %Y").timestamp()))' "$proc_start" 2>/dev/null)" || return 0
    [[ "$proc_start" =~ ^[0-9]+$ ]] || return 0
    (( proc_start <= lock_start + 5 ))
}

if ! mkdir "$LOCK_DIR" 2>/dev/null; then
    if lock_holder_alive; then
        log "SKIP: another run holds $LOCK_DIR (pid $(cat "$LOCK_DIR/pid" 2>/dev/null || echo '?'))"
        exit 0
    fi
    log "lock: taking over abandoned $LOCK_DIR (pid $(cat "$LOCK_DIR/pid" 2>/dev/null || echo '?') is gone)"
    rm -rf "${LOCK_DIR:?}"
    if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        log "SKIP: could not take over $LOCK_DIR"
        exit 0
    fi
fi
printf '%s\n' "$$" >"$LOCK_DIR/pid"
trap 'resume_hooks "exit"; drop_staging; rm -rf "$LOCK_DIR"' EXIT INT TERM

log "=== run start (root=$MP_ROOT) ==="
# A run killed by SIGKILL mid-backup skips the trap and leaves hooks paused.
resume_hooks "startup"

INSTALLED_VER="$(mempalace --version 2>/dev/null | awk '{print $NF}')"
[[ -z "$INSTALLED_VER" ]] && INSTALLED_VER="unknown"
log "installed mempalace: $INSTALLED_VER"

# --- run every check, independently ----------------------------------------
check_divergence
check_drift_dirs
check_hook_log
check_patch
check_backup
check_upstream

log "=== run end ==="
exit 0
