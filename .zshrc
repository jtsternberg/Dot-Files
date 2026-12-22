# Path to your oh-my-zsh configuration.
# ZSH_DISABLE_COMPFIX=true
ZSH=$HOME/.oh-my-zsh
ZSH_CUSTOM=$HOME/.dotfiles/zsh-custom

# Set name of the theme to load.
# Look in ~/.oh-my-zsh/themes/
# Optionally, if you set this to "random", it'll load a random theme each
# time that oh-my-zsh is loaded.
ZSH_THEME="jt"
dwlog="$HOME/Sites/dsgnwrks.pro/wp-content/debug.log"

# Iterm commands
source ~/.dotfiles/.iterm-commands

test -f "$HOME/.dotfiles/private/additional_aliases.sh" && source "$HOME/.dotfiles/private/additional_aliases.sh"
# alias subl="/Applications/Sublime\ Text.app/Contents/SharedSupport/bin/subl"
alias zshconfig="subl ~/.dotfiles/.zshrc"
alias ohmyzsh="subl ~/.dotfiles/.oh-my-zsh"
alias cmb="cd ~/Sites/dsgnwrks.pro/wp-content/mu-plugins/cmb2/"
alias dw="cd ~/Sites/dsgnwrks.pro/"
alias dwplugins="cd ~/Sites/dsgnwrks.pro/wp-content/plugins"
alias dwthemes="cd ~/Sites/dsgnwrks.pro/wp-content/themes"
alias dwsites="cd ~/Sites"
alias dwdebug="tail -f $dwlog"
alias cmbdebug="echo 'hello :)' > /tmp/wordpress/wp-content/debug.log && clear && tail -f /tmp/wordpress/wp-content/debug.log"
alias testsdebug="echo 'hello :)' > /tmp/wordpress/wp-content/debug.log && clear && tail -f /tmp/wordpress/wp-content/debug.log"
#alias mmv() { vimdiff -R <(svn cat "$1") "$1"; }
autoload -U zmv
alias mmv='noglob zmv -W'
alias mmvn='noglob zmv -W -n'
alias ql='qlmanage -p'
alias gifs='~/Sites/wpengine/gifs'
alias mergeall='git mergetool -t Kaleidoscope'
alias pubkey='more ~/.ssh/id_rsa.pub | pbcopy | printf '\''=> Public key copied to pasteboard.\n'\'
alias hidedotfiles='defaults write com.apple.finder AppleShowAllFiles -bool false &amp;&amp; killall Finder'
alias showdotfiles='defaults write com.apple.finder AppleShowAllFiles -bool true &amp;&amp; killall Finder'
# Random commit message
alias mysqlstart="sudo /usr/local/mysql/support-files/mysql.server start"
alias mysqlstop="sudo /usr/local/mysql/support-files/mysql.server stop"
alias groot='cd `git rev-parse --show-cdup`'
alias grep='grep -in'
alias bell='echo "\a"'
alias alldone='flash && say "all done"'
alias threebell='bell; sleep 0.25; bell; sleep 0.25; bell'
alias rmbrokensymlinks='find -L . -type l -delete'
# List files in long format, show all files and sort by modification time, reverse order
alias lsn='ls -latr'
alias structure='tree -I "node_modules" -L 3'
alias pls='sudo $(fc -ln -1)'
alias xdebuglog='sudo chmod 666 /tmp/xdebug-remote.log'
alias brewupdate="brew update && brew upgrade && brew cleanup && brew cask cleanup && npm update -g && gem update"
alias vlc="/Applications/VLC.app/Contents/MacOS/VLC"

# Show your basic terminal text colors for terminal preferences change.
alias showcolors="printf \"\e[%dm%d dark\e[0m  \e[%d;1m%d bold\e[0m\n\" {30..37}{,,,}"
alias wpbackup='date="`date +%m%d%Y`" && wp db export backup-"$date".sql'
alias gethooks="$HOME/.dotfiles/bin/gethooks/gethooks"
alias newtab="open -a iTerm ."
alias nt="open -a iTerm ."
# alias code="cursor"
# alias cursor="code"
alias lg="lazygit"
alias ghv="gh repo view --web"
alias sail='sh $([ -f sail ] && echo sail || echo vendor/bin/sail)'
alias vinedaily="cd ~/Code/vine-daily-log && npm run daily && say 'vine daily opened'"

# Claude Code...
# Refuse to launch from ~ or ~/Downloads, where a planted CLAUDE.md/AGENTS.md, hook,
# or .mcp.json would be auto-loaded. Checked in the shell because it must run before
# claude reads anything. Every launcher alias below expands to `claude`, so this one
# wrapper guards them all; exemptions call `command claude`. CLAUDE_ALLOW_UNSAFE_DIR=1 overrides.
# The check lives inside claude() rather than a helper: Claude Code's shell snapshot
# drops _-prefixed functions, so a helper call fails "command not found" in agent shells.
claude() {
	local here=$(pwd -P) home=${HOME:A} downloads=$HOME/Downloads
	downloads=${downloads:A}
	if [[ $CLAUDE_ALLOW_UNSAFE_DIR != 1 ]] && [[ $here == $home || $here == $downloads || $here == $downloads/* ]]; then
		print -u2 "claude: refusing to launch in $here (home/Downloads may hold planted agent config); cd elsewhere or set CLAUDE_ALLOW_UNSAFE_DIR=1"
		return 1
	fi
	command claude "$@"
}
alias ch='claude --chrome'
alias yolo='claude --dangerously-skip-permissions'
alias sonnet='claude --dangerously-skip-permissions --model sonnet'
alias opus='claude --dangerously-skip-permissions --model opus'
alias fable='claude --dangerously-skip-permissions --model fable'
alias opus5='claude --dangerously-skip-permissions --model claude-opus-5 --append-system-prompt-file ~/.dotfiles/ai/senior-opus-5-system-prompt.md'
alias opus48='claude --dangerously-skip-permissions --model "claude-opus-4-8[1m]"'
alias fablemode='claude --dangerously-skip-permissions --model "claude-opus" "/fable:fable-mode"'
alias luna-deepseek='npx @lunaroute/cli@0.14.8 run claude --model deepseek-4.1-flash --'
alias lunabg-deepseek='npx @lunaroute/cli@0.14.8 run claude --model deepseek-4.1-flash-background'
alias luna-glm='npx @lunaroute/cli@0.14.8 run claude --model glm-5.3 --'
alias lunabg-glm='npx @lunaroute/cli@0.14.8 run claude --model glm-5.3-background'
alias pi-deepseek='pi --model lunaroute/deepseek-4.1-flash'
alias pi-glm='pi --model lunaroute/glm-5.3'
# Chat only: with tools enabled, this model prints fake tool calls as text.
alias pi-qwen-chat='pi --provider ollama --model qwen2.5-coder:1.5b -nt -ns -ne -nc'
# Experimental; bypass mode lets long code run in the background. Resume these
# sessions with `codemode --continue/--resume` — `yc`/`yr` can't reopen them.
alias codemode='CLAUDE_CODE_EXPERIMENTAL_CODE_MODE=1 claude --dangerously-skip-permissions'
alias yr='claude --dangerously-skip-permissions --resume'
alias yc='claude --dangerously-skip-permissions --continue'
alias claudecatchup='claude "/catchup"'
alias claudecreatepr='claude "/create-pr"'
alias claudecreateissue='claude "/create-github-issue"'
alias claudecommitstaged='claude --model sonnet "/commit-staged"'
alias weeklylog='goto monorepo && command claude --dangerously-skip-permissions "/weeklylog"'
# Cheapest possible headless ping to start the 5hr usage-window clock (see cron: crontab -l).
alias claudeping='command claude -p "say '\''pong'\''" --model haiku --safe-mode --tools "" --no-session-persistence --dangerously-skip-permissions --max-budget-usd 0.01'
alias codexping='command codex exec --skip-git-repo-check --ephemeral -s read-only --ignore-user-config --ignore-rules --no-subagents -m gpt-5.6-luna -c model_reasoning_effort="\"low\"" "say '\''pong'\''" </dev/null'
alias agyolo='agy --dangerously-skip-permissions'
alias claudecommitsig='sed -n '\''s/^AUTO_COMMIT_CLAUDE_SIGNATURE="\(.*\)"$/\1/p'\'' ~/.config/ai-tooling/config 2>/dev/null || true'
# The board writes only to the log, never to this terminal: a pipe to `tee` here
# would die with the tab and take the board down on its next write (SIGPIPE).
csbstart() {
	local log=/tmp/claude-sessions-board/board.log
	if pgrep -xf "node /opt/homebrew/bin/csb start" >/dev/null; then
		echo "already running: http://sessions.localhost:7788  (log: $log)"
		return 0
	fi
	mkdir -p "${log:h}"
	PROJECT_NAMES=~/.dirmap.json SUMMARY_BACKEND=ollama SUMMARY_MODEL="qwen3.5:9b,gemma4:26b-nvfp4" nohup csb start >"$log" 2>&1 &!
	local i
	for i in {1..60}; do
		grep -q "sessions board" "$log" 2>/dev/null && break
		pgrep -xf "node /opt/homebrew/bin/csb start" >/dev/null || break
		sleep 0.5
	done
	cat "$log"
	pgrep -xf "node /opt/homebrew/bin/csb start" >/dev/null || { echo "csb exited; see $log" >&2; return 1; }
	echo "\nrunning: http://sessions.localhost:7788  (errors, if it dies: $log)"
}
alias csbstop='pkill -xf "node /opt/homebrew/bin/csb start"'

# For when the sidebar items disappear.
# https://apple.stackexchange.com/a/210469
alias restoreFinderSidebar="cd ~/Library/Preferences && sudo find com.apple.finder.plist* -exec rm {} \; && killall Finder"

# This alias because the HOWDOI_COLORIZE env variable isn't working.
# https://github.com/gleitz/howdoi/#notes
alias howdoi="howdoi -c"

# Find largest directories
alias top10="du -a | sort -n -r | head -n 10"

# Find largest files
alias top10files="find . -type f -exec du -Sh {} + | sort -rh | head -n 5"

# Speed up ZSH by not loading rvm/nvm by default.
# https://bennycwong.github.io/post/speeding-up-oh-my-zsh/
alias loadrvm='[[ -s "$HOME/.rvm/scripts/rvm" ]] && . "$HOME/.rvm/scripts/rvm"'
# NVM_DIR defined in .zshenv
# Potentially to try in the future:
# https://github.com/creationix/nvm/issues/539#issuecomment-245791291
# alias loadnvm='[ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"'

# Make sure composer uses the Brew version of PHP.
# alias composer="/usr/local/Cellar/php/7.3.11/bin/php  /usr/local/bin/composer"
# alias composer="php -f /usr/local/bin/composer"

# PHP CS help
alias phpcschanged='bin/phpcs --colors -s `git diff --name-only | grep .php`'
alias phpcbfchanged='bin/phpcbf --colors `git diff --name-only | grep .php`'

# Simulator
alias emptyioscache='xcrun simctl erase all'
# Go to brew completions
# https://docs.brew.sh/Shell-Completion#configuring-completions-in-zsh
alias brewcompletions="/opt/homebrew/share/zsh/site-functions"
# alias svn='/usr/local/bin/svn'

# Local shell
localshell() {
	# Subcommands operate on the tool itself (save config, edit, help) and must
	# not launch the shell. Everything else launches the LocalWP shell, passing
	# through one-off overrides like `localshell --cmd='bin/devwatch'`.
	case "$1" in
		config|edit|help|-h|--help)
			_localshell "$@"
			;;
		*)
			bash "$(_localshell "$@")"
			;;
	esac
}

## Git functions
source ~/.dotfiles/.git-functions

## Misc functions
source ~/.dotfiles/.misc-functions

# Set to this to use case-sensitive completion
# CASE_SENSITIVE="true"

# Comment this out to disable bi-weekly auto-update checks
# DISABLE_AUTO_UPDATE="true"

# Uncomment to change how often before auto-updates occur? (in days)
# export UPDATE_ZSH_DAYS=13

# Uncomment following line if you want to disable colors in ls
# DISABLE_LS_COLORS="true"

# Uncomment following line if you want to disable autosetting terminal title.
# DISABLE_AUTO_TITLE="true"

# Uncomment following line if you want to disable command autocorrection
# DISABLE_CORRECTION="true"

# Uncomment the following line to enable command auto-correction.
# ENABLE_CORRECTION="true"

# Uncomment following line if you want red dots to be displayed while waiting for completion
COMPLETION_WAITING_DOTS="true"

# Uncomment following line if you want to disable marking untracked files under
# VCS as dirty. This makes repository status check for large repositories much,
# much faster.
# DISABLE_UNTRACKED_FILES_DIRTY="true"

# Uncomment the following line if you want to change the command execution time
# stamp shown in the history command output.
# The optional three formats: "mm/dd/yyyy"|"dd.mm.yyyy"|"yyyy-mm-dd"
# HIST_STAMPS="mm/dd/yyyy"

# This will add a 10 second wait before you can confirm a wildcard deletion.
setopt RM_STAR_WAIT

# Path is in .zshenv


# Which plugins would you like to load? (plugins can be found in ~/.oh-my-zsh/plugins/*)
# Custom plugins may be added to ~/.oh-my-zsh/custom/plugins/
# Example format: plugins=(rails git textmate ruby lighthouse)
plugins=(
	goto-sites
	dirmap-completions
	dotfiles-completions
	pester
	goto-dirmap # https://github.com/jtsternberg/Dot-Files/blob/master/zsh-custom/plugins/goto-dirmap/goto-dirmap.plugin.zsh
	godo-completions # https://github.com/jtsternberg/Dot-Files/blob/master/zsh-custom/plugins/godo-completions/godo-completions.plugin.zsh
	git # https://github.com/ohmyzsh/ohmyzsh/tree/master/plugins/git
	git-extras # https://github.com/ohmyzsh/ohmyzsh/tree/master/plugins/git-extras
	gitfast # https://github.com/ohmyzsh/ohmyzsh/tree/master/plugins/gitfast
	npm
	zsh-syntax-highlighting
	colorize
	composer
	z
	zsh-autosuggestions
	colored-man-pages
	stripe-completions
	fzf
)
# Git plugin docs: https://github.com/robbyrussell/oh-my-zsh/wiki/Plugin:git

# From fzf tutorial.
# https://www.youtube.com/shorts/iGxpTdy6b-Y
HISTFILE=~/.zsh_history
HISTSIZE=10000
SAVEHIST=10000
setopt appendhistory
# Agent tooling (hotline, cmux-cli, herdr) types its launch commands and shell
# readiness probes into the shell. Returning 1 keeps them out of history entirely
# (file, memory, fzf). A literal --session-id UUID is always preset by a tool;
# people use --resume. Probes can have stray input stuck to the front.
zshaddhistory() {
  case $1 in
    (claude|pi)\ *--session-id\ ????????-????-????-????-????????????*) return 1 ;;
    codex\ -c\ check_for_update_on_startup=false*) return 1 ;;
    bash\ /tmp/hotline-launch-*) return 1 ;;
    *\ __(HOTLINE|CMUX)_PTYREADY_<->__*) return 1 ;;
  esac
  return 0
}
# https://github.com/ohmyzsh/ohmyzsh/tree/master/plugins/fzf
# export FZF_BASE=/opt/homebrew/opt/fzf

# Load platform-specific config (before omz so plugins can be added)
if [[ "$OSTYPE" == "darwin"* ]]; then
  test -f "$HOME/.dotfiles/.macoszshrc" && source "$HOME/.dotfiles/.macoszshrc"
else
  test -f "$HOME/.dotfiles/.linuxzshrc" && source "$HOME/.dotfiles/.linuxzshrc"
fi

### Fix slowness of pastes with zsh-syntax-highlighting.zsh
# https://gist.github.com/magicdude4eva/2d4748f8ef3e6bf7b1591964c201c1ab
pasteinit() {
  OLD_SELF_INSERT=${${(s.:.)widgets[self-insert]}[2,3]}
  zle -N self-insert url-quote-magic # I wonder if you'd need `.url-quote-magic`?
}
pastefinish() {
  zle -N self-insert $OLD_SELF_INSERT
}
zstyle :bracketed-paste-magic paste-init pasteinit
zstyle :bracketed-paste-magic paste-finish pastefinish
### Fix slowness of pastes
source ~/.dotfiles/zsh-custom/plugins/zsh-syntax-highlighting/zsh-syntax-highlighting.zsh

# Completion dirs go before oh-my-zsh so its single compinit sees them. A
# second compinit would keep its own dump that thrashes against OMZ's.
# https://docs.brew.sh/Shell-Completion#configuring-completions-in-zsh
if type brew &>/dev/null
then
  FPATH="$(brew --prefix)/share/zsh/site-functions:${FPATH}"
fi

# snip CLI (https://github.com/jtsternberg/snippets-cli) completions
fpath=(~/.zsh/completions $fpath)

# The next lines enables shell command completion for Stripe
fpath=(~/.stripe $fpath)

# The following lines have been added by Docker Desktop to enable Docker CLI completions.
fpath=(~/.docker/completions $fpath)
# autoload -Uz compinit
# compinit
# End of Docker CLI completions

# buddy-cli completions, https://github.com/jtsternberg/buddy-cli
fpath=(~/.buddy-cli/completions $fpath)

source $ZSH/oh-my-zsh.sh

# Override composer plugin's 'c' alias
alias c='claude --dangerously-skip-permissions'

# https://github.com/zsh-users/zsh-autosuggestions#disabling-suggestion-for-large-buffers
ZSH_AUTOSUGGEST_BUFFER_MAX_SIZE=20
ZSH_AUTOSUGGEST_HIGHLIGHT_STYLE='fg=black'

ZSH_HIGHLIGHT_HIGHLIGHTERS=(main brackets pattern cursor)
ZSH_HIGHLIGHT_PATTERNS+=('rm -rf *' 'fg=white,bold,bg=red')
function gi() { curl https://www.gitignore.io/api/$@  >> .gitignore;}

# re: https://github.com/bluzername/claude-code-terminal-title
# And .claude/skills/terminal-title
export CLAUDE_TITLE_PREFIX="🤖"

# Kill idle agent-browser sessions after 10 minutes
# re: https://awesomemotive.slack.com/archives/C05E7N3SKEZ/p1778509535656589
export AGENT_BROWSER_IDLE_TIMEOUT_MS=600000

# 1Password CLI completions load lazily from the dotfiles-completions plugin.

# https://pages.tobi.lutke.com/try/
(( $+commands[try] )) && eval "$(try init ~/src/tries)"

# drplr CLI (https://github.com/jtsternberg/drplr) completions
[[ -z $DOTFILES_SKIP_DRPLR ]] && whence -p drplr >/dev/null && eval "$(drplr completions zsh)"

# The next line updates PATH for the Google Cloud SDK.
if [ -f '/Users/JT/google-cloud-sdk/path.zsh.inc' ]; then . '/Users/JT/google-cloud-sdk/path.zsh.inc'; fi

# The next line enables shell command completion for gcloud.
if [ -f '/Users/JT/google-cloud-sdk/completion.zsh.inc' ]; then . '/Users/JT/google-cloud-sdk/completion.zsh.inc'; fi

# Created by `pipx` on 2025-07-23 14:21:40
export PATH="$PATH:/Users/JT/.local/bin"

test -e "${HOME}/.iterm2_shell_integration.zsh" && source "${HOME}/.iterm2_shell_integration.zsh"


# Added by Antigravity
export PATH="/Users/JT/.antigravity/antigravity/bin:$PATH"

# bun completions
[ -s "/Users/JT/.bun/_bun" ] && source "/Users/JT/.bun/_bun"

# bun
export BUN_INSTALL="$HOME/.bun"
export PATH="$BUN_INSTALL/bin:$PATH"

# Claude Code Upgrade: LSP
# https://karanbansal.in/blog/claude-code-lsp/
export ENABLE_LSP_TOOL=1

# Added by Antigravity CLI installer
export PATH="/Users/JT/.local/bin:$PATH"

# kimi-code
export PATH="$HOME/.kimi-code/bin:$PATH"

# See .zprofile; non-login shells skip it, so unexport here too.
typeset +x FPATH

# Pi
export PATH="$HOME/.local/bin:$PATH"
