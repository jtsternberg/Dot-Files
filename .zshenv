# Set path as only allowing unique values
typeset -U path
# Keep fpath deduped like path, so repeated prepends can't grow it.
typeset -U fpath

# Set architecture flags
export ARCHFLAGS="-arch x86_64"
# Set the path
# export PATH=$PATH:/usr/local/bin
# PATH=$PATH
# Ensure user-installed binaries take precedence
PATH=$PATH:/usr/local/bin
PATH=$PATH:/usr/bin
PATH=$PATH:/bin
PATH=$PATH:/usr/sbin
PATH=$PATH:/sbin
PATH=$PATH:/Developer/usr/bin
PATH=$PATH:/usr/local/MacGPG2/bin
PATH=$PATH:/usr/local/lib
PATH=$PATH:/usr/local/git/bin
PATH=/opt/homebrew/opt/mysql-client/bin:$PATH
PATH=$PATH:~/.rvm/bin
PATH=$PATH:~/android/sdk/platform-tools
PATH=$PATH:~/android/sdk/tools
PATH=$PATH:~/phpcs/scripts
PATH=$PATH:~/wpcs/vendor/bin
PATH=$PATH:~/.dotfiles/bin
PATH=$PATH:~/.composer/vendor/bin
PATH=$PATH:~/.local/bin
PATH=$PATH:~/.node/bin
PATH=$PATH:~/.npm-global/bin
PATH=$PATH:~/.cargo/bin
PATH=$PATH:./node_modules/.bin
PATH=$PATH:/usr/local/sbin
PATH=$PATH:~/.dotfiles/git
PATH=$PATH:~/.config/iterm2/AppSupport/uv/venvs/3.12/bin
PATH=$PATH:/Applications/Sublime\ Text.app/Contents/SharedSupport/bin
# GNU coreutils (Linux-flavored ls, cp, date, sort, etc.) — can cause subtle issues with macOS-native scripts
# PATH=$PATH:/opt/homebrew/opt/coreutils/libexec/gnubin
PATH=$PATH:/opt/homebrew/share/zsh/site-functions
PATH=$PATH:/opt/homebrew/libexec/gnubin:/usr/local/bin:
export PATH=$PATH

# export EDITOR='cursor -w'
# # Override on machines without cursor
# command -v cursor &>/dev/null || export EDITOR='vim'
export EDITOR='code -w'
# Override on machines without code
command -v code &>/dev/null || export EDITOR='vim'
# Non-blocking editor for tools that just want to open a file (no --wait).
# A backgrounded `code -w` leaves a live "ghost" instance in the app switcher;
# plain `code` opens in the existing window and returns. Falls back to $EDITOR.
command -v code &>/dev/null && export OPEN_IN_EDITOR_COMMAND='code'
export SVN_EDITOR='/Applications/Sublime\ Text.app/Contents/SharedSupport/bin/subl -w'

export WP_TESTS_DIR=/tmp/wordpress/tests
export CLAUDE_CATCHUP_YOLO=1
# hotline and session-tools search these Claude config dirs too, so sessions on either
# account (claude-alt sets CLAUDE_CONFIG_DIR=~/.claude-alt) can reach the other.
export AGENT_CLAUDE_CONFIG_DIRS="$HOME/.claude:$HOME/.claude-alt"

# Loaded here, not only in .zshrc, so non-interactive agent shells get the keys too (AGENTMAIL_API_KEY etc.).
test -f "$HOME/.dotfiles/private/.secrets" && source "$HOME/.dotfiles/private/.secrets"

export NVM_DIR="$HOME/.nvm"
# [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh" # This loads nvm
# Run this command to configure your shell:
# eval $(docker-machine env)
export PATH="$HOME/.docker/bin:$PATH"
export PATH="$HOME/go/bin:$PATH"
