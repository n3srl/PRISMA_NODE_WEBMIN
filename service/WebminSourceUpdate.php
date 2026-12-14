<?php

/** Fixed-purpose host update; no command or path is accepted from an HTTP request. */
class WebminSourceUpdate {
    public static function script($path) {
        return 'set -eu' . "\n" . 'cd ' . escapeshellarg($path) . "\n" . <<<'SH'
repo=$(pwd -P)
top=$(git rev-parse --show-toplevel)
top=$(cd "$top" && pwd -P)
test "$repo" = "$top" || { echo 'Il percorso non e la radice del repository: operazione annullata.'; exit 1; }
test -z "$(git status --porcelain --untracked-files=no)" || { echo 'Modifiche tracciate presenti: aggiornamento annullato.'; exit 1; }
git rev-parse --abbrev-ref --symbolic-full-name '@{upstream}' >/dev/null
export GIT_TERMINAL_PROMPT=0
export GIT_SSH_COMMAND='ssh -o BatchMode=yes -o ConnectTimeout=15'
printf '%s\n' '>>> git fetch'
git fetch
git merge-base --is-ancestor HEAD '@{upstream}' || { echo 'Aggiornamento non fast-forward: operazione annullata.'; exit 1; }
printf '%s\n' '>>> git clean -fdx'
git clean -fdx
printf '%s\n' '>>> git merge --ff-only @{upstream}'
git merge --ff-only '@{upstream}'
printf '%s\n' '>>> Versione installata'
git log -1 --format='%h %s'
SH;
    }

    public static function command($path) {
        // The lock is outside the checkout; clean cannot delete it. timeout also
        // bounds the host process if the browser or SSH connection disappears.
        $command = 'timeout 300s flock -n /tmp/prisma-orma-source-update.lock sh -c ' . escapeshellarg(self::script($path));
        $wrapper = $command . '; result=$?; printf "\n__ORMA_GIT_EXIT__=%s\n" "$result"';
        return 'sh -c ' . escapeshellarg($wrapper) . ' 2>&1';
    }

    /** A truncated connection must never be reported as a successful update. */
    public static function result($output) {
        if (!is_string($output) || !preg_match('/\n__ORMA_GIT_EXIT__=(\d+)\s*$/', $output, $match)) return null;
        return array('output' => preg_replace('/\n__ORMA_GIT_EXIT__=\d+\s*$/', '', $output),
            'exitCode' => (int) $match[1]);
    }
}
