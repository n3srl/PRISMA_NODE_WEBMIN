<?php
// Run with php -n: deterministic transport doubles, no network requests.
if (extension_loaded('curl')) throw new RuntimeException('Run with php -n');
$optionNames = array('CURLOPT_POST', 'CURLOPT_POSTFIELDS', 'CURLOPT_HTTPHEADER', 'CURLOPT_HTTPAUTH',
    'CURLOPT_USERPWD', 'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_TIMEOUT', 'CURLOPT_FOLLOWLOCATION',
    'CURLOPT_WRITEFUNCTION', 'CURLOPT_RESOLVE', 'CURLAUTH_BASIC', 'CURLINFO_HTTP_CODE');
foreach ($optionNames as $index => $name) define($name, 100 + $index);
foreach (array('CURLE_COULDNT_RESOLVE_HOST' => 6, 'CURLE_COULDNT_RESOLVE_PROXY' => 5,
    'CURLE_COULDNT_CONNECT' => 7, 'CURLE_OPERATION_TIMEDOUT' => 28,
    'CURLE_SSL_CONNECT_ERROR' => 35, 'CURLE_SSL_CACERT' => 60, 'CURLE_WRITE_ERROR' => 23) as $name => $value) define($name, $value);
$responses = array();
$lastHandle = null;
function curl_init($url) {
    global $lastHandle;
    $lastHandle = (object) array('url' => $url, 'options' => array(), 'calls' => 0, 'error' => 0, 'status' => 0);
    return $lastHandle;
}
function curl_setopt_array($handle, $options) { $handle->options = array_replace($handle->options, $options); return true; }
function curl_setopt($handle, $option, $value) { $handle->options[$option] = $value; return true; }
function curl_exec($handle) {
    global $responses;
    if (!$responses) throw new LogicException('Unexpected transport retry');
    $handle->calls++;
    $response = array_shift($responses);
    $handle->error = $response['error'];
    $handle->status = $response['status'] ?? 0;
    if (isset($response['body'])) {
        $written = call_user_func($handle->options[CURLOPT_WRITEFUNCTION], $handle, $response['body']);
        if ($written === 0) { $handle->error = CURLE_WRITE_ERROR; return false; }
    }
    return $handle->error === 0;
}
function curl_errno($handle) { return $handle->error; }
function curl_getinfo($handle, $option) { return $handle->status; }
function curl_close($handle) {}
require_once __DIR__ . '/../lib/ft/V2/logic/GrafanaCalibrationLogic.php';
function verifyTransport($condition, $message) { if (!$condition) throw new RuntimeException($message); }
putenv('WEBMIN_GRAFANA_URL');
putenv('WEBMIN_GRAFANA_IP');
$responses = array(array('error' => CURLE_COULDNT_RESOLVE_HOST, 'body' => 'discarded'),
    array('error' => 0, 'status' => 200, 'body' => '{"results":{"A":{"status":200}}}'));
$response = GrafanaCalibrationLogic::fetch(array('queries' => array()));
verifyTransport($response['results']['A']['status'] === 200 && $lastHandle->calls === 2, 'DNS failure retries successfully');
verifyTransport($lastHandle->url === 'http://monitoring.prisma.inaf:3000/api/ds/query', 'Original URL and Host retained');
verifyTransport($lastHandle->options[CURLOPT_RESOLVE] === array('monitoring.prisma.inaf:3000:10.8.0.3'), 'Approved VPN address used');
verifyTransport($lastHandle->options[CURLOPT_FOLLOWLOCATION] === false, 'Credentials never forwarded to redirects');
$responses = array(array('error' => CURLE_COULDNT_RESOLVE_HOST), array('error' => CURLE_COULDNT_CONNECT));
try { GrafanaCalibrationLogic::fetch(array()); throw new LogicException('Connection failure accepted'); }
catch (RuntimeException $error) { verifyTransport(strpos($error->getMessage(), '10.8.0.3') !== false, 'VPN failure identifies address'); }
foreach (array(CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CACERT) as $code) {
    $responses = array(array('error' => $code));
    try { GrafanaCalibrationLogic::fetch(array()); throw new LogicException('Transport failure accepted'); }
    catch (RuntimeException $expected) {}
    verifyTransport($lastHandle->calls === 1 && !isset($lastHandle->options[CURLOPT_RESOLVE]), 'Non-DNS failures never retry');
}
$responses = array(array('error' => 0, 'status' => 401, 'body' => '{}'));
try { GrafanaCalibrationLogic::fetch(array()); throw new LogicException('Authentication failure accepted'); }
catch (RuntimeException $expected) {}
verifyTransport($lastHandle->calls === 1, 'No fallback after rejected credentials');
putenv('WEBMIN_GRAFANA_URL=http://custom.example:3000');
$responses = array(array('error' => CURLE_COULDNT_RESOLVE_HOST));
try { GrafanaCalibrationLogic::fetch(array()); throw new LogicException('Custom DNS failure accepted'); }
catch (RuntimeException $expected) {}
verifyTransport($lastHandle->calls === 1, 'Custom host never uses implicit station VPN address');
echo "PASS: DNS retry to VPN IP, original host, bounded attempts, diagnostics, authentication and custom hosts\n";
