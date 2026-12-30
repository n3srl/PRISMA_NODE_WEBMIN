<?php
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
class MetricsRequest {
    private $token;
    public function __construct($token) { $this->token = $token; }
    public function get($key) { return $key === 'token' ? $this->token : '/untrusted-path'; }
}
require_once __DIR__ . '/../lib/manutenzione/V2/logic/api/ManutenzioneApiLogic.php';
function verifyMetricApi($condition, $message) { if (!$condition) throw new RuntimeException($message); }

$root = sys_get_temp_dir() . '/freeture metric api ' . bin2hex(random_bytes(6));
mkdir($root);
define('_WEBROOTDIR_', $root . '/');
define('_FREETURE_', $root . '/configuration.cfg');
try {
    file_put_contents(_FREETURE_, "ACQ_FPS = 30\n");
    CoreLogic::$loggedIn = false;
    verifyMetricApi(!ManutenzioneApiLogic::GenerateFreetureMetrics(new MetricsRequest('valid'))->result, 'Anonymous rejected');
    CoreLogic::$loggedIn = true;
    CoreLogic::$level = 0;
    verifyMetricApi(!ManutenzioneApiLogic::GenerateFreetureMetrics(new MetricsRequest('valid'))->result, 'Non-admin rejected');
    CoreLogic::$level = 1;
    verifyMetricApi(!ManutenzioneApiLogic::GenerateFreetureMetrics(new MetricsRequest('wrong'))->result, 'CSRF rejected');
    verifyMetricApi(!file_exists($root . '/freeture_config.prom'), 'Unauthorized requests never generate metrics');
    $before = file_get_contents(_FREETURE_);
    $reply = ManutenzioneApiLogic::GenerateFreetureMetrics(new MetricsRequest('valid'));
    verifyMetricApi($reply->result && $reply->data['files'] === array('freeture_config.prom', 'freeture_mask.prom'), 'Admin generation succeeds');
    verifyMetricApi(file_get_contents(_FREETURE_) === $before, 'Manual generation leaves configuration untouched');
    unlink(_FREETURE_);
    $reply = ManutenzioneApiLogic::GenerateFreetureMetrics(new MetricsRequest('valid'));
    verifyMetricApi(!$reply->result && !empty($reply->message), 'Read failure returns a visible error');
    echo "PASS: admin access, CSRF, fixed output paths, manual generation and visible errors\n";
} finally {
    foreach (glob($root . '/*') as $path) unlink($path);
    if (file_exists($root . '/.freeture_metrics.lock')) unlink($root . '/.freeture_metrics.lock');
    rmdir($root);
}
