<?php
// Isolated SSH doubles: no network or host command can run from this test.
if (extension_loaded('ssh2')) throw new RuntimeException('Run this test with php -n (SSH doubles required)');
class ApiException extends Exception { public $message; }
class CoreLogic {
    public static $loggedIn = true;
    public static $level = 1;
    public static function VerifyPerson() { if (!self::$loggedIn) throw new ApiException('Login required'); }
    public static function VerifyPermission() { return self::$level; }
    public static function CheckCSRF($token) { if ($token !== 'valid') throw new ApiException('Invalid CSRF'); }
    public static function GenerateErrorResponse($message) { return (object) array('result' => false, 'message' => $message); }
    public static function GenerateResponse($result, $data) { return (object) array('result' => $result, 'data' => $data); }
}
class UpdateRequest {
    private $data;
    public function __construct($data) { $this->data = $data; }
    public function get($key) { return $this->data[$key] ?? null; }
}
$ssh = array('connect' => true, 'auth' => true, 'exec' => true, 'calls' => 0,
    'output' => "updated\n__ORMA_GIT_EXIT__=0\n", 'command' => '');
function ssh2_connect($host, $port) { global $ssh; $ssh['calls']++; return $ssh['connect']; }
function ssh2_auth_pubkey_file($session, $user, $public, $private, $password) { global $ssh; return $ssh['auth']; }
function ssh2_exec($session, $command) {
    global $ssh;
    $ssh['command'] = $command;
    if (!$ssh['exec']) return false;
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $ssh['output']);
    rewind($stream);
    return $stream;
}
define('_DOCKER_IP_', 'test.invalid');
define('_DOCKER_PORT_', 22);
define('_DOCKER_SSH_PUB_', 'test.pub');
define('_DOCKER_SSH_PRI_', 'test.key');
require_once __DIR__ . '/../lib/manutenzione/V2/logic/api/ManutenzioneApiLogic.php';
function verifyUpdateApi($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function requestUpdate($changes = array()) {
    return ManutenzioneApiLogic::UpdateSource(new UpdateRequest(array_merge(array('token' => 'valid', 'confirmed' => true), $changes)));
}
CoreLogic::$loggedIn = false;
verifyUpdateApi(!requestUpdate()->result, 'Anonymous rejected');
CoreLogic::$loggedIn = true;
CoreLogic::$level = 0;
verifyUpdateApi(!requestUpdate()->result, 'Non-admin rejected');
CoreLogic::$level = 1;
verifyUpdateApi(!requestUpdate(array('token' => 'wrong'))->result, 'CSRF rejected');
foreach (array(false, null, 'true', 1) as $confirmation) {
    verifyUpdateApi(!requestUpdate(array('confirmed' => $confirmation))->result, 'Explicit boolean confirmation required');
}
verifyUpdateApi($ssh['calls'] === 0, 'No SSH before authorization and confirmation');
$ssh['connect'] = false;
verifyUpdateApi(!requestUpdate()->result, 'SSH connection failure');
$ssh['connect'] = true;
$ssh['auth'] = false;
verifyUpdateApi(!requestUpdate()->result, 'SSH authentication failure');
$ssh['auth'] = true;
$ssh['exec'] = false;
verifyUpdateApi(!requestUpdate()->result, 'SSH execution failure');
$ssh['exec'] = true;
$ssh['output'] = 'connection lost';
verifyUpdateApi(!requestUpdate()->result, 'Interrupted stream is an error');
foreach (array(1, 124, 127) as $code) {
    $ssh['output'] = "failure details\n__ORMA_GIT_EXIT__=$code\n";
    $reply = requestUpdate();
    verifyUpdateApi(!$reply->result && $reply->data['exitCode'] === $code && $reply->data['output'] === 'failure details', 'Remote error preserved: ' . json_encode($reply));
}
$ssh['output'] = "updated\n__ORMA_GIT_EXIT__=0\n";
$reply = requestUpdate(array('path' => '/tmp/attacker', 'command' => 'malicious'));
verifyUpdateApi($reply->result && $reply->data['path'] === '/prismadata/orma-src', 'Success and fixed host path');
verifyUpdateApi(strpos($ssh['command'], 'attacker') === false && strpos($ssh['command'], 'malicious') === false, 'HTTP cannot supply shell commands');
echo "PASS: login, admin, CSRF, confirmation, SSH errors, timeout, stream interruption and successful update\n";
