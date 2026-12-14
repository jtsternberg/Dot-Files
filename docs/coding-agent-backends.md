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
