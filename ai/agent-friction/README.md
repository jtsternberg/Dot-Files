# agent-friction

Finds the moments JT corrected, rejected, or had to repeat himself to a Claude Code or Codex agent in a date window, so tooling and instructions can be fixed. Stdlib Python, local only, no network.

## Steps

1. **Extract a period** (US Eastern dates, `--end` exclusive):
   `python3 ai/agent-friction/extract.py --start 2026-12-15 --end 2026-12-20`
   Writes `private/agent-friction/<start>_<end>/` with `messages.jsonl`, `bundles/`, `redactions.txt`, `extract-report.md`. Re-running a period rebuilds only that directory. The report compares against every other period directory under the output root. `--out` changes the root.
2. **Classify**: have a model read `bundles/human-NN.numbered.txt` per `classify-spec.md`, writing incidents and a report alongside the period.
3. **Check a sample** of incidents, and of records the model skipped, against the raw transcripts (`transcript_path` and `line` in `messages.jsonl`).

## Data

Everything lives under `private/agent-friction/`, which is gitignored (`git check-ignore private/agent-friction/x`).

**Bundles hold private text**: the user's messages and surrounding agent output, secret-scrubbed on a best-effort basis only (`redactions.txt` lists counts). Keep them, incidents, and reports under `private/`. This repo is public: never commit them, quote them in commits or docs, or paste them to outside services.

## Notes

- `speaker` is inferred from transcript fields and text shapes; `human` means likely, not certain. The report's last section lists known gaps.
- Files are picked by mtime, messages by their own timestamp, so a session spanning two periods contributes to both.
