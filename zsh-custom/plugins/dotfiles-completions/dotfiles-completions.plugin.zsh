# Completions for CLI commands maintained in this dotfiles repository.

_linux_catchup_lazy() {
	local generated

	generated="$(command linux-catchup completion zsh 2>/dev/null)" || {
		_message 'unable to generate linux-catchup completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load linux-catchup completion'
		return 1
	}

	if (( ! $+functions[_linux_catchup] )); then
		_message 'linux-catchup completion did not define _linux_catchup'
		return 1
	fi

	_linux_catchup "$@"
}

_graveyard_bury_targets() {
	local output name
	local -a targets options
	[[ $1 == workspaces ]] && options=(--workspace)
	output="$(command graveyard completion-targets "${options[@]}" 2>/dev/null)" || return 1
	[[ -n $output ]] || return 1
	for name in "${(@f)output}"; do
		# _describe uses a colon to separate a value from its description.
		targets+=("${name//:/\\:}")
	done
	_describe -t "graveyard-$1" "live $1" targets
}

_graveyard() {
	local context state state_descr line
	local -a commands

	commands=(
		'bury:Bury one or more live sessions'
		'candidates:List live agent sessions'
		'peek:Preview a live session'
		'ls:List buried sessions'
		'search:Search buried sessions'
		'page:Open or manage the graveyard overview server'
		'serve:Start or manage the overview server without opening it'
		'show:Open a buried transcript in the editor'
		'note:Attach a human NOTES.md to a buried session or workspace'
		'rename:Rename a buried session or workspace'
		'delete:Permanently delete a buried session or workspace'
		'resurrect:Resume a buried session or workspace'
		'repair:Repair stored session configuration'
	)

	_arguments -C \
		'(-h --help)'{-h,--help}'[display help]' \
		'1:command:->command' \
		'*::argument:->arguments'

	case $state in
		command)
			_describe -t commands 'graveyard command' commands
			;;
		arguments)
			# *:: above already makes the subcommand words[1] and adjusts CURRENT.
			local subcommand=$words[1]

			case $subcommand in
				bury)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--idle[bury sessions idle longer than a duration]:duration (e.g. 2d, 48h, 90m):' \
						'(-ws --workspace)-ws[bury every session in a workspace]:workspace name, ref, or group id:{_graveyard_bury_targets workspaces}' \
						'(-ws --workspace)--workspace=[bury every session in a workspace]:workspace name, ref, or group id:{_graveyard_bury_targets workspaces}' \
						'--group[add one session to an existing buried group]:group id:' \
						'--force[bury even when a session looks busy or is untargetable]' \
						'-y[skip confirmations]' \
						'--no-verdict[picker: skip the done/waiting/working classification]' \
						'*:session id, surface ref, or title:{_graveyard_bury_targets tabs}'
					;;
				candidates)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--porcelain[emit tab-separated output]' \
						'--json[emit structured JSON]' \
						'--no-verdict[skip the done/waiting/working classification]'
					;;
				peek)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--turns=[number of recent turns to show]:turn count:' \
						'1:live session id:'
					;;
				ls)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--json[emit structured JSON]'
					;;
				search)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--full-text[also search rendered transcripts]' \
						'--json[emit structured JSON]' \
						'1:search term:'
					;;
				page)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--no-open[start the server without opening a browser]' \
						'--port=[server port]:port:(8787)' \
						'--host=[loopback hostname]:hostname:(graveyard.localhost)' \
						'--stop[stop the running server]'
					;;
				serve)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--port=[server port]:port:(8787)' \
						'--host=[loopback hostname]:hostname:(graveyard.localhost)' \
						'--stop[stop the running server]'
					;;
				show)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'1:buried session id or name:'
					;;
				note)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'(-ws --workspace)'{-ws,--workspace}'[attach a note to a buried workspace]:workspace group:' \
						'1:buried session id or workspace group:'
					;;
				rename)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'(-ws --workspace)'{-ws,--workspace}'[rename a buried workspace]:workspace group:' \
						'1:buried session id or workspace group:' \
						'2:new name:'
					;;
				delete)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'(-ws --workspace)'{-ws,--workspace}'[delete a buried workspace]:workspace group:' \
						'-y[skip confirmation]' \
						'1:buried session id or workspace group:'
					;;
				resurrect)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'(-ws --workspace)'{-ws,--workspace}'[resurrect a buried workspace]:workspace group:' \
						'--from-transcript[restart from the archived transcript instead of resuming]' \
						'--transport=[multiplexer to recreate into]:transport:(cmux herdr)' \
						'1:buried session id or name:'
					;;
				repair)
					_arguments \
						'(-h --help)'{-h,--help}'[display help]' \
						'--apply[write repairs instead of showing a dry run]'
					;;
			esac
			;;
	esac
}

_cmux_bak_lazy() {
	local generated

	generated="$(command cmux-bak completion zsh 2>/dev/null)" || {
		_message 'unable to generate cmux-bak completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load cmux-bak completion'
		return 1
	}

	if (( ! $+functions[_cmux_bak] )); then
		_message 'cmux-bak completion did not define _cmux_bak'
		return 1
	fi

	_cmux_bak "$@"
}

_md_atx_lazy() {
	local generated

	generated="$(command md-atx completion zsh 2>/dev/null)" || {
		_message 'unable to generate md-atx completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load md-atx completion'
		return 1
	}

	if (( ! $+functions[_md_atx] )); then
		_message 'md-atx completion did not define _md_atx'
		return 1
	fi

	_md_atx "$@"
}

_xname_lazy() {
	local generated

	generated="$(command xname completion zsh 2>/dev/null)" || {
		_message 'unable to generate xname completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load xname completion'
		return 1
	}

	if (( ! $+functions[_xname] )); then
		_message 'xname completion did not define _xname'
		return 1
	fi

	_xname "$@"
}

_claude_update_lazy() {
	local generated

	generated="$(command claude-update completion zsh 2>/dev/null)" || {
		_message 'unable to generate claude-update completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load claude-update completion'
		return 1
	}

	if (( ! $+functions[_claude_update] )); then
		_message 'claude-update completion did not define _claude_update'
		return 1
	fi

	_claude_update "$@"
}

_auto_commit_ollama_lazy() {
	local generated

	generated="$(command auto-commit-ollama completion zsh 2>/dev/null)" || {
		_message 'unable to generate auto-commit-ollama completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load auto-commit-ollama completion'
		return 1
	}

	if (( ! $+functions[_auto_commit_ollama] )); then
		_message 'auto-commit-ollama completion did not define _auto_commit_ollama'
		return 1
	fi

	_auto_commit_ollama "$@"
}

_from_qr_lazy() {
	local generated

	generated="$(command from-qr completion zsh 2>/dev/null)" || {
		_message 'unable to generate from-qr completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load from-qr completion'
		return 1
	}

	if (( ! $+functions[_from_qr] )); then
		_message 'from-qr completion did not define _from_qr'
		return 1
	fi

	_from_qr "$@"
}

_speak_lazy() {
	local generated

	generated="$(command speak completion zsh 2>/dev/null)" || {
		_message 'unable to generate speak completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load speak completion'
		return 1
	}

	if (( ! $+functions[_speak] )); then
		_message 'speak completion did not define _speak'
		return 1
	fi

	_speak "$@"
}

_to_text_lazy() {
	local generated

	generated="$(command to-text completion zsh 2>/dev/null)" || {
		_message 'unable to generate to-text completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load to-text completion'
		return 1
	}

	if (( ! $+functions[_to_text] )); then
		_message 'to-text completion did not define _to_text'
		return 1
	fi

	_to_text "$@"
}

_local_llm_summarize_lazy() {
	local generated

	generated="$(command local-llm-summarize completion zsh 2>/dev/null)" || {
		_message 'unable to generate local-llm-summarize completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load local-llm-summarize completion'
		return 1
	}

	if (( ! $+functions[_local_llm_summarize] )); then
		_message 'local-llm-summarize completion did not define _local_llm_summarize'
		return 1
	fi

	_local_llm_summarize "$@"
}

_local_review_lazy() {
	local generated

	generated="$(command local-review completion zsh 2>/dev/null)" || {
		_message 'unable to generate local-review completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load local-review completion'
		return 1
	}

	if (( ! $+functions[_local_review] )); then
		_message 'local-review completion did not define _local_review'
		return 1
	fi

	_local_review "$@"
}

_aimodels_lazy() {
	local generated

	generated="$(command aimodels completion zsh 2>/dev/null)" || {
		_message 'unable to generate aimodels completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load aimodels completion'
		return 1
	}

	if (( ! $+functions[_aimodels] )); then
		_message 'aimodels completion did not define _aimodels'
		return 1
	fi

	_aimodels "$@"
}

# herdr (https://herdr.dev) is a third-party tool, not maintained in this repo,
# but its completion follows the same generate-on-first-use contract as our own
# commands, so its lazy loader lives here rather than in a new plugin. It is a
# no-op in shells where herdr isn't installed: the generator call fails quietly
# and _message explains on the rare occasion someone tabs `herdr ` without it.
_herdr_lazy() {
	local generated

	generated="$(command herdr completion zsh 2>/dev/null)" || {
		_message 'unable to generate herdr completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load herdr completion'
		return 1
	}

	if (( ! $+functions[_herdr] )); then
		_message 'herdr completion did not define _herdr'
		return 1
	fi

	_herdr "$@"
}

# The 1Password CLI (https://developer.1password.com/docs/cli) is third party,
# but its completion follows the same generate-on-first-use contract as our own
# commands. Generating it eagerly is expensive in a way that is easy to miss:
# `op completion zsh` probes every CLI it ships a shell plugin for by running
# `<cli> --version`, so a login-time eval spawns those probes in every shell —
# and a quarantined probe target (ngrok was one) raises a Gatekeeper dialog on
# each one. Deferring to the first `op ` completion keeps that off shell startup.
_op_lazy() {
	local generated

	generated="$(command op completion zsh 2>/dev/null)" || {
		_message 'unable to generate op completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load op completion'
		return 1
	}

	if (( ! $+functions[_op] )); then
		_message 'op completion did not define _op'
		return 1
	fi

	_op "$@"
}

_setup_obsidian_vault() {
	_arguments \
		'(-h --help)'{-h,--help}'[display help]' \
		'(-n --dry-run)'{-n,--dry-run}'[show what would be linked without changing anything]' \
		'--new[create DIR/.obsidian instead of searching for one]' \
		'1:directory to search for a .obsidian dir:_directories'
}

_obsidian_vault_chat() {
	_arguments \
		'(-h --help)'{-h,--help}'[display help]' \
		'1:vault directory:_directories' \
		'*::claude arguments:_default'
}

_init_obsidian_vault() {
	_arguments \
		'(-h --help)'{-h,--help}'[display help]' \
		'--name[name Obsidian shows instead of the folder name]:display name:' \
		'1:vault directory (defaults to the current dir):_directories'
}

# Vaults Obsidian already knows, from its own registry, offered by the name its
# vault switcher shows (open-obsidian-vault accepts a name), with the path
# alongside. Names, not paths, so substring matchers match what JT types.
_obsidian_known_vaults() {
	local cfg="$HOME/Library/Application Support/obsidian/obsidian.json"
	[[ -r $cfg ]] || cfg="$HOME/.config/obsidian/obsidian.json"
	[[ -r $cfg ]] || return 1

	local -a paths names displays
	paths=( ${(f)"$(python3 -c 'import json, sys
for v in json.load(open(sys.argv[1])).get("vaults", {}).values():
    print(v.get("path", ""))' "$cfg" 2>/dev/null)"} )

	local p
	for p in $paths; do
		[[ -d $p ]] || continue
		names+=( "${p:t}" )
		displays+=( "${p:t}  (${p/#$HOME/~})" )
	done
	(( $#names )) || return 1
	compadd "$@" -d displays -a names
}

# An empty word offers only the known vaults; every folder under the cwd would
# bury them. Typing anything widens it to directories too.
_obsidian_vault_targets() {
	if [[ -z $PREFIX$SUFFIX ]]; then
		_wanted vaults expl 'known vault' _obsidian_known_vaults && return 0
	fi
	_alternative \
		'vaults:known vault:_obsidian_known_vaults' \
		'dirs:directory:_directories'
}

_open_obsidian_vault() {
	_arguments \
		'(-h --help)'{-h,--help}'[display help]' \
		'--name[name Obsidian shows instead of the folder name]:display name:' \
		'1: :_obsidian_vault_targets'
}

_claudeping_install_lazy() {
	local generated

	generated="$(command claudeping-install completion zsh 2>/dev/null)" || {
		_message 'unable to generate claudeping-install completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load claudeping-install completion'
		return 1
	}

	if (( ! $+functions[_claudeping_install] )); then
		_message 'claudeping-install completion did not define _claudeping_install'
		return 1
	fi

	_claudeping_install "$@"
}

_codex_lazy() {
	local generated

	generated="$(command codex completion zsh 2>/dev/null)" || {
		_message 'unable to generate codex completion'
		return 1
	}

	eval "$generated" || {
		_message 'unable to load codex completion'
		return 1
	}

	if (( ! $+functions[_codex] )); then
		_message 'codex completion did not define _codex'
		return 1
	fi

	_codex "$@"
}

_codex_alt() {
	if (( CURRENT == 2 )); then
		_values 'Codex account' 1 2 3 4 5
		return
	fi
	[[ $words[2] == [1-5] ]] || return 1
	local -a words=(codex "${words[@]:2}")
	local CURRENT=$(( CURRENT - 1 ))
	_normal
}

# Offers tab labels, since herdr's tab strip and sidebar show tab and workspace
# labels, never pane titles.
_attach_herdr_tabs() {
	local tabs_json workspaces_json output name
	local -a tabs
	tabs_json="$(command herdr tab list 2>/dev/null)" || return 1
	workspaces_json="$(command herdr workspace list 2>/dev/null)" || workspaces_json='{}'
	output="$(command jq -r --argjson ws "$workspaces_json" '
		([$ws.result.workspaces[]? | {key: .workspace_id, value: (.label // "")}] | from_entries) as $labels |
		.result.tabs[] | select(.label) | "\(.label)\t\($labels[.workspace_id] // "")"
	' <<< "$tabs_json" 2>/dev/null)" || return 1
	[[ -n $output ]] || return 1
	for name in "${(@f)output}"; do
		# _describe uses a colon to separate a value from its description.
		tabs+=("${${name%%$'\t'*}//:/\\:}:${name#*$'\t'}")
	done
	_describe -t herdr-tabs 'herdr tab' tabs
}

_attach_herdr() {
	_arguments \
		'(-h --help)'{-h,--help}'[display help]' \
		'--takeover[take over input on attach]' \
		'*:query (tab, session id, pane id, title or cwd):_attach_herdr_tabs'
}

compdef _graveyard graveyard
compdef _attach_herdr attach-herdr
compdef _cmux_bak_lazy cmux-bak
compdef _linux_catchup_lazy linux-catchup
compdef _claude_update_lazy claude-update
compdef _md_atx_lazy md-atx
compdef _xname_lazy xname
compdef _aimodels_lazy aimodels
compdef _auto_commit_ollama_lazy auto-commit-ollama
compdef _local_llm_summarize_lazy local-llm-summarize
compdef _local_review_lazy local-review
compdef _to_text_lazy to-text
compdef _speak_lazy speak
compdef _from_qr_lazy from-qr
compdef _herdr_lazy herdr
compdef _claudeping_install_lazy claudeping-install
compdef _op_lazy op
# Homebrew ships _codex; an npm install (the Linux boxes) has none, and the
# aliases below fail with "unknown command or service: codex" without one.
(( $+functions[_codex] )) || compdef _codex_lazy codex
compdef codex-personal=codex codex-work=codex yolo-savant=codex
compdef _codex_alt codex-alt
compdef _setup_obsidian_vault setup-obsidian-vault
compdef _obsidian_vault_chat obsidian-vault-chat
compdef _init_obsidian_vault init-obsidian-vault
compdef _open_obsidian_vault open-obsidian-vault
# Headers keep the known vaults apart from plain directories, scoped to this
# command so the shell's other completions keep their own look.
zstyle ':completion:*:*:open-obsidian-vault:*' group-name ''
zstyle ':completion:*:*:open-obsidian-vault:*:descriptions' format '%F{yellow}-- %d --%f'
