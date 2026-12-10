<?php
require_once __DIR__ . '/../lib/core/v1/SshConnection.php';

class SshkeysController extends Controller {

    const AUTHORIZED_KEYS_PATH = '/keys/authorized_keys';
    const SSH_CONTAINER_NAME   = 'prisma-ssh';

    public function editOperation() {
        if (!parent::securityCheck(1)) {
            @include "./view/user/login.php";
            exit;
        }
        echo '<script>var ObjID = 0; var sshContainerRunning = ' . (self::isSshContainerRunning() ? 'true' : 'false') . ';</script>';
    }

    public function addOperation() {
        $resp = new Response();
        if (!parent::securityCheck(1)) {
            $resp->success = false;
            $resp->content = _('Autorizzazione negata');
            return $resp;
        }

        $key = isset($_POST['pubkey']) ? trim($_POST['pubkey']) : '';
        $comment = isset($_POST['comment']) ? trim($_POST['comment']) : '';

        if (empty($key)) {
            $resp->success = false;
            $resp->content = _('Chiave pubblica non valida');
            return $resp;
        }

        // Validazione formato base chiave SSH pubblica
        if (!preg_match('/^(ssh-rsa|ssh-ed25519|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521)\s+[A-Za-z0-9+\/]+=*(\s+.*)?$/', $key)) {
            $resp->success = false;
            $resp->content = _('Formato chiave non riconosciuto. Usare ssh-rsa, ssh-ed25519 o ecdsa-sha2-*');
            return $resp;
        }

        // Aggiunge il commento alla chiave se fornito separatamente
        $keyLine = $key;
        if (!empty($comment) && substr_count($key, ' ') < 2) {
            $keyLine = $key . ' ' . $comment;
        }

        $keys = $this->readKeys();
        // Controlla duplicati (confronto sul blob base64)
        $newBlob = explode(' ', $keyLine)[1] ?? '';
        foreach ($keys as $existing) {
            $existingBlob = explode(' ', $existing)[1] ?? '';
            if ($newBlob && $newBlob === $existingBlob) {
                $resp->success = false;
                $resp->content = _('Chiave già presente');
                return $resp;
            }
        }

        $keys[] = $keyLine;
        $written = $this->writeKeys($keys);

        if (!$written) {
            $resp->success = false;
            $resp->content = _('Errore scrittura file authorized_keys');
            return $resp;
        }

        $resp->success = true;
        $resp->content = _('Chiave aggiunta');
        return $resp;
    }

    public function deleteOperation() {
        $resp = new Response();
        if (!parent::securityCheck(1)) {
            $resp->success = false;
            $resp->content = _('Autorizzazione negata');
            return $resp;
        }

        $blob = isset($_POST['blob']) ? trim($_POST['blob']) : '';
        if (empty($blob)) {
            $resp->success = false;
            $resp->content = _('Parametro mancante');
            return $resp;
        }

        $keys = $this->readKeys();
        $filtered = array_filter($keys, function($line) use ($blob) {
            $parts = explode(' ', $line);
            return ($parts[1] ?? '') !== $blob;
        });

        if (count($filtered) === count($keys)) {
            $resp->success = false;
            $resp->content = _('Chiave non trovata');
            return $resp;
        }

        $written = $this->writeKeys(array_values($filtered));
        if (!$written) {
            $resp->success = false;
            $resp->content = _('Errore scrittura file authorized_keys');
            return $resp;
        }

        $resp->success = true;
        $resp->content = _('Chiave rimossa');
        return $resp;
    }

    public static function isSshContainerRunning(): bool {
        try {
            $session = @SshConnection::connect();
            if (!$session) return false;
            @ssh2_fingerprint($session);
            if (!@ssh2_auth_pubkey_file($session, 'prisma', _DOCKER_SSH_PUB_, _DOCKER_SSH_PRI_, 'uu4KYDAk')) return false;
            $stream = ssh2_exec($session, 'docker container ls --filter name=' . self::SSH_CONTAINER_NAME . ' --format "{{.Names}}"');
            stream_set_blocking($stream, true);
            $out = ssh2_fetch_stream($stream, SSH2_STREAM_STDIO);
            $text = trim(stream_get_contents($out));
            unset($session);
            return $text === self::SSH_CONTAINER_NAME;
        } catch (Exception $e) {
            return false;
        }
    }

    public function listOperation() {
        if (!parent::securityCheck(1)) {
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode(array());
            exit;
        }
        $keys = $this->readKeys();
        $result = array_map(function($line) {
            $parts = explode(' ', $line, 3);
            return [
                'type'    => $parts[0] ?? '',
                'blob'    => $parts[1] ?? '',
                'comment' => $parts[2] ?? '',
            ];
        }, $keys);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    }

    // ---- helpers ----

    private function readKeys(): array {
        $path = self::AUTHORIZED_KEYS_PATH;
        if (!file_exists($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) return [];
        // Esclude righe commento
        return array_values(array_filter($lines, function($l) {
            return strpos(ltrim($l), '#') !== 0;
        }));
    }

    private function writeKeys(array $keys): bool {
        $path = self::AUTHORIZED_KEYS_PATH;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            return false;
        }
        $content = implode("\n", $keys);
        if (!empty($content)) {
            $content .= "\n";
        }
        return file_put_contents($path, $content, LOCK_EX) !== false;
    }
}
