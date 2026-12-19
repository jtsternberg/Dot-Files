# Alternate backends for coding agents

A launcher chooses both the coding tool you interact with and the provider
that receives its requests. Two shortcuts for the same model can run different
tools. For example, `luna-glm` starts Claude Code through Lunaroute's CLI,
while `pi-glm` selects a Lunaroute model inside Pi.

**Use alternate providers for personal or public work only.** Keep work code,
secrets and customer data out of prompts, files the agent can read and tool
output. Some launchers skip approval prompts. Some start without a warning
banner. Check both settings before starting a session.

## Check what a shortcut runs

In an interactive Zsh shell, substitute the shortcut you plan to use.
These commands inspect its definition without launching an agent.

```zsh
whence -v luna-glm
alias luna-glm       # for an alias
functions kimi-pi    # for a function
```

Follow the definition to find the model, provider and permission flags.
Check any separate model used for background tasks, too.

| Where to look | What to check |
| --- | --- |
| [Zsh aliases](../.zshrc) | The executable, wrapper and arguments the shell expands |
| [Shell functions](../.misc-functions) | Credential checks, endpoint overrides, model defaults and flags |
| [Pi models](../pi/agent/models.json) | Provider endpoints and model IDs configured by this repo |
| [Aider settings](../aider/) | Model metadata and request settings passed by a launcher |

For Pi, run `pi --list-models` to see what the local installation recognizes.
When automating a launch, use the underlying command because noninteractive
shells may skip aliases. Preserve any credential checks and warnings.

## SubQ Savant in Codex and Pi

`yolo-savant` launches Codex with approvals and sandboxing disabled; `pi-savant`
runs the same model in Pi (provider `subq` registered in
`pi/agent/models.json`, text-only input since SubQ rejects image tool
outputs, and the `off` thinking level hidden since SubQ rejects disabling
reasoning). Both use Savant 1.4 with a 4M-token context window and call the
SubQ Responses API. Create a [SubQ key](https://console.subq.ai/) and export it as
`SUBQ_API_KEY` in your shell or in `private/subq.env` (mode `600`). The
launcher loads the key and provider settings for that invocation. Pi's
`subq` provider resolves the key itself (env first, then
`private/subq.env`), so Savant also appears in Pi sessions started by
GUI apps such as T3 Code, which never source the shell files. It
defaults to low reasoning effort and disables Codex's built-in web search.
It also disables Codex's `view_image` tool. SubQ rejects image tool
outputs (`input/N/output: must be string`), and once a screenshot lands in
the history the session can't recover, even on resume.

SubQ extended the free offer a few days past December 13, 2026 (announced
December 15). Check the current
[SubQ price](https://docs.subq.ai/using-the-api/models/) before running it later.

## Adding a launcher

- Use an alias for a fixed command. Use a function for validation, warnings
  or configurable defaults. Forward arguments with `"$@"` in functions.
- Keep credentials in the provider's credential store or an untracked local
  file such as `private/additional_aliases.sh`. Fail clearly if a required
  key is missing.
- Scope endpoint and model overrides to one invocation with `VAR=value command`.
  Keep model IDs and provider-specific settings in the launcher or tool config.
- Warn when prompts leave the usual provider. Make any automatic approval
  behavior explicit and keep shared shell code portable across macOS and Linux.
