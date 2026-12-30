<?php
require_once __DIR__ . '/../service/WebminSourceUpdate.php';

function verifyUpdate($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function runUpdateCommand(array $argv, $cwd = null, $expected = 0) {
    $process = proc_open($argv, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'),
        2 => array('file', 'php://stderr', 'a')), $pipes, $cwd);
    if (!is_resource($process)) throw new RuntimeException('Cannot start test process');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($expected !== null) verifyUpdate($status === $expected, implode(' ', $argv) . " exited $status: $output");
    return array($status, trim($output));
}
function gitUpdateTest($cwd, array $args) {
    return runUpdateCommand(array_merge(array('git', '-c', 'user.name=Update Test',
        '-c', 'user.email=update@example.invalid', '-c', 'commit.gpgsign=false'), $args), $cwd)[1];
}
function removeUpdateFixtures($path, $root) {
    $resolved = realpath($path);
    verifyUpdate($resolved !== false && ($resolved === $root || strpos($resolved, $root . DIRECTORY_SEPARATOR) === 0), 'Cleanup escaped test root');
    foreach (new DirectoryIterator($path) as $entry) {
        if ($entry->isDot()) continue;
        if ($entry->isDir() && !$entry->isLink()) removeUpdateFixtures($entry->getPathname(), $root);
        else { @chmod($entry->getPathname(), 0666); unlink($entry->getPathname()); }
    }
    rmdir($path);
}

verifyUpdate(WebminSourceUpdate::result(false) === null, 'Read failure');
verifyUpdate(WebminSourceUpdate::result("partial output\n") === null, 'Interrupted stream');
verifyUpdate(WebminSourceUpdate::result("\n__ORMA_GIT_EXIT__=0\ntruncated") === null, 'Marker must be last');
foreach (array(0, 1, 124, 127) as $code) {
    verifyUpdate(WebminSourceUpdate::result("output\n__ORMA_GIT_EXIT__=$code\n") === array('output' => 'output', 'exitCode' => $code), 'Exit code parsing');
}
$command = WebminSourceUpdate::command('/prismadata/orma-src');
verifyUpdate(strpos($command, 'timeout 300s flock -n /tmp/prisma-orma-source-update.lock') !== false, 'Bounded update with external lock');

$root = sys_get_temp_dir() . '/webmin update ' . bin2hex(random_bytes(6));
mkdir($root);
$root = realpath($root);
$sh = getenv('SH_BINARY') ?: (PHP_OS_FAMILY === 'Windows' ? 'C:/Program Files/Git/bin/sh.exe' : '/bin/sh');
try {
    // Docker is isolated: these tests exercise real Git without touching any node.
    $bin = $root . '/bin';
    mkdir($bin);
    $dockerLog = $root . '/docker.log';
    $dockerFailure = $root . '/docker.fail';
    $dockerStub = "#!/bin/sh\n" .
        'printf \'%s\n\' "$*" >> ' . escapeshellarg(str_replace('\\', '/', $dockerLog)) . "\n" .
        'test ! -f ' . escapeshellarg(str_replace('\\', '/', $dockerFailure)) . " || { echo 'Docker permission repair failed'; exit 1; }\n";
    file_put_contents($bin . '/docker', $dockerStub);
    chmod($bin . '/docker', 0755);
    $originalPath = getenv('PATH');
    putenv('PATH=' . $bin . PATH_SEPARATOR . $originalPath);
    $remote = $root . '/remote.git';
    $publisher = $root . '/publisher';
    $checkout = $root . '/host source';
    gitUpdateTest($root, array('init', '--bare', $remote));
    gitUpdateTest($root, array('clone', $remote, $publisher));
    file_put_contents($publisher . '/version.txt', 'one');
    file_put_contents($publisher . '/.gitignore', "ignored/\n");
    gitUpdateTest($publisher, array('add', '.'));
    gitUpdateTest($publisher, array('commit', '-m', 'Initial'));
    gitUpdateTest($publisher, array('push', '-u', 'origin', 'HEAD'));
    gitUpdateTest($root, array('clone', $remote, $checkout));
    $initial = gitUpdateTest($checkout, array('rev-parse', 'HEAD'));
    file_put_contents($publisher . '/version.txt', 'two');
    gitUpdateTest($publisher, array('commit', '-am', 'New version'));
    gitUpdateTest($publisher, array('push'));
    $target = gitUpdateTest($publisher, array('rev-parse', 'HEAD'));
    $script = WebminSourceUpdate::script(str_replace('\\', '/', $checkout));
    $run = function () use ($sh, $script) { return runUpdateCommand(array($sh, '-c', $script), null, null); };

    file_put_contents($checkout . '/untracked.txt', 'local');
    $metricsFiles = array('freeture_config.prom', 'freeture_mask.prom', '.freeture_metrics.lock', '.freeture_metrics_test');
    foreach ($metricsFiles as $name) file_put_contents($checkout . '/' . $name, 'local metric');
    mkdir($checkout . '/ignored');
    file_put_contents($checkout . '/ignored/local.cfg', 'local');
    file_put_contents($checkout . '/version.txt', 'dirty tracked data');
    gitUpdateTest($checkout, array('remote', 'set-url', 'origin', $root . '/nonexistent.git'));
    verifyUpdate($run()[0] !== 0 && file_exists($checkout . '/untracked.txt'), 'Fetch failure preserves local files');
    verifyUpdate(!file_exists($dockerLog), 'No permission repair after failed fetch');
    verifyUpdate(file_get_contents($checkout . '/version.txt') === 'dirty tracked data', 'Fetch failure does not reset tracked changes');
    gitUpdateTest($checkout, array('remote', 'set-url', 'origin', $remote));
    mkdir($checkout . '/nested');
    $wrongRoot = WebminSourceUpdate::script(str_replace('\\', '/', $checkout . '/nested'));
    verifyUpdate(runUpdateCommand(array($sh, '-c', $wrongRoot), null, null)[0] !== 0, 'Subdirectory rejected');
    $notRepository = WebminSourceUpdate::script(str_replace('\\', '/', $root));
    verifyUpdate(runUpdateCommand(array($sh, '-c', $notRepository), null, null)[0] !== 0, 'Non-repository rejected');

    verifyUpdate($run()[0] === 0, 'Fast-forward update succeeds');
    foreach ($metricsFiles as $name) {
        verifyUpdate(file_get_contents($checkout . '/' . $name) === 'local metric', 'Generated metrics survive source update: ' . $name);
    }
    verifyUpdate(gitUpdateTest($checkout, array('rev-parse', 'HEAD')) === $target, 'Expected version installed');
    verifyUpdate(!file_exists($checkout . '/untracked.txt') && !file_exists($checkout . '/ignored'), 'Confirmed cleanup removes ignored and untracked files');
    verifyUpdate(file_get_contents($checkout . '/version.txt') === 'two', 'Tracked files updated');
    $dockerCall = file_get_contents($dockerLog);
    verifyUpdate(strpos($dockerCall, 'exec --user 0 prisma-orma sh -c') !== false, 'Repair runs as root in the web container');
    verifyUpdate(strpos($dockerCall, 'chown "$web_user:$web_group" "$file"') !== false &&
        strpos($dockerCall, 'chmod 0644 "$file"') !== false, 'Repair restores only media file ownership and mode');
    verifyUpdate(strpos($dockerCall, '/etc/apache2/envvars') !== false &&
        strpos($dockerCall, "su -s /bin/sh") !== false, 'Apache identity and actual writer access are checked');
    file_put_contents($checkout . '/version.txt', 'dirty tracked data');
    gitUpdateTest($checkout, array('add', 'version.txt'));
    $dirtyResult = $run();
    verifyUpdate($dirtyResult[0] === 0, 'Staged local edits are reset');
    verifyUpdate(file_get_contents($checkout . '/version.txt') === 'two', 'Reset restores tracked contents');
    verifyUpdate(strpos($dirtyResult[1], '>>> git reset --hard HEAD') !== false, 'Reset is visible in update output');
    verifyUpdate($run()[0] === 0, 'Already current succeeds');
    file_put_contents($dockerFailure, 'fail');
    $failedPermissions = $run();
    verifyUpdate($failedPermissions[0] !== 0 && strpos($failedPermissions[1], 'Docker permission repair failed') !== false,
        'Permission repair errors must fail the update and preserve diagnostic output');
    unlink($dockerFailure);
    $beforeDivergence = file_get_contents($dockerLog);

    // A local commit creates divergence; rejected before cleanup, without reset.
    gitUpdateTest($checkout, array('reset', '--hard', $initial));
    file_put_contents($checkout . '/version.txt', 'local version');
    gitUpdateTest($checkout, array('commit', '-am', 'Local commit'));
    $local = gitUpdateTest($checkout, array('rev-parse', 'HEAD'));
    file_put_contents($checkout . '/untracked.txt', 'must survive');
    verifyUpdate($run()[0] !== 0, 'Divergence rejected');
    verifyUpdate(gitUpdateTest($checkout, array('rev-parse', 'HEAD')) === $local && file_exists($checkout . '/untracked.txt'), 'Divergent branch and files preserved');
    gitUpdateTest($checkout, array('branch', '--unset-upstream'));
    verifyUpdate($run()[0] !== 0 && file_exists($checkout . '/untracked.txt'), 'Missing upstream rejected before cleanup');
    verifyUpdate(file_get_contents($dockerLog) === $beforeDivergence, 'No permission repair after divergent branch or missing upstream');
    echo "PASS: real Git update, reset, cleanup, permission repair, Docker failure, divergence, upstream and exit markers\n";
} finally {
    if (isset($originalPath)) putenv('PATH=' . $originalPath);
    removeUpdateFixtures($root, $root);
}
