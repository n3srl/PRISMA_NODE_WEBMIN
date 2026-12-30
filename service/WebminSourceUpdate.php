<?php

/** Fixed-purpose host update; no command or path is accepted from an HTTP request. */
class WebminSourceUpdate {
    // Commands always run in the node's POSIX shell, including tests on Windows.
    private static function shellQuote($value) {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /** Run as root inside prisma-orma, where Apache's user/group are defined. */
    public static function mediaPermissionsScript() {
        return <<<'SH'
set -eu
file=/var/www/html/info-media/info_media.json
test ! -L /var/www/html/info-media && test ! -L "$file" && test -f "$file" || {
    echo 'File impostazioni media mancante o percorso non valido: permessi non modificati.'
    exit 1
}
web_user=www-data
web_group=www-data
if test -r /etc/apache2/envvars; then
    # Distribution environment scripts are not guaranteed to support nounset.
    set +u
    . /etc/apache2/envvars
    set -u
    web_user=${APACHE_RUN_USER:-www-data}
    web_group=${APACHE_RUN_GROUP:-www-data}
fi
chown "$web_user:$web_group" "$file"
chmod 0644 "$file"
su -s /bin/sh "$web_user" -c 'test -r /var/www/html/info-media/info_media.json && test -w /var/www/html/info-media/info_media.json'
printf 'Impostazioni media: proprietario %s:%s, permessi 0644, lettura/scrittura verificate.\n' "$web_user" "$web_group"
SH;
    }

    public static function script($path) {
        $script = 'set -eu' . "\n" . 'cd ' . self::shellQuote($path) . "\n" . <<<'SH'
repo=$(pwd -P)
top=$(git rev-parse --show-toplevel)
top=$(cd "$top" && pwd -P)
test "$repo" = "$top" || { echo 'Il percorso non e la radice del repository: operazione annullata.'; exit 1; }
git rev-parse --abbrev-ref --symbolic-full-name '@{upstream}' >/dev/null
export GIT_TERMINAL_PROMPT=0
export GIT_SSH_COMMAND='ssh -o BatchMode=yes -o ConnectTimeout=15'
printf '%s\n' '>>> git fetch'
git fetch
git merge-base --is-ancestor HEAD '@{upstream}' || { echo 'Aggiornamento non fast-forward: operazione annullata.'; exit 1; }
printf '%s\n' '>>> git reset --hard HEAD'
git reset --hard HEAD
printf '%s\n' '>>> git clean -fdx'
git clean -fdx -e freeture_config.prom -e freeture_mask.prom -e .freeture_metrics.lock -e '.freeture_metrics_*'
printf '%s\n' '>>> git merge --ff-only @{upstream}'
git merge --ff-only '@{upstream}'
SH;
        $script .= "\n" . "printf '%s\\n' '>>> Ripristino permessi impostazioni media'\n";
        $script .= 'docker exec --user 0 prisma-orma sh -c ' . self::shellQuote(self::mediaPermissionsScript()) . "\n";
        $script .= <<<'SH'
printf '%s\n' '>>> Versione installata'
git log -1 --format='%h %s'
SH;
        return $script;
    }

    public static function command($path) {
        // The lock is outside the checkout; clean cannot delete it. timeout also
        // bounds the host process if the browser or SSH connection disappears.
        $command = 'timeout 300s flock -n /tmp/prisma-orma-source-update.lock sh -c ' . self::shellQuote(self::script($path));
        $wrapper = $command . '; result=$?; printf "\n__ORMA_GIT_EXIT__=%s\n" "$result"';
        return 'sh -c ' . self::shellQuote($wrapper) . ' 2>&1';
    }

    /** A truncated connection must never be reported as a successful update. */
    public static function result($output) {
        if (!is_string($output) || !preg_match('/\n__ORMA_GIT_EXIT__=(\d+)\s*$/', $output, $match)) return null;
        return array('output' => preg_replace('/\n__ORMA_GIT_EXIT__=\d+\s*$/', '', $output),
            'exitCode' => (int) $match[1]);
    }
}
