<?php

class SshConnection {

    public static function connect() {
        static $modern = null;
        if ($modern === null) {
            $modern = false;
            if (extension_loaded('ssh2')) {
                // Read libssh2's version, not the PHP extension's version.
                ob_start();
                $extension = new ReflectionExtension('ssh2');
                $extension->info();
                $info = preg_replace('/<[^>]*>/', ' ', ob_get_clean());
                $modern = preg_match('/libssh2 version\s*(?:=>\s*)?(\d+\.\d+\.\d+)/i', $info, $match)
                    && version_compare($match[1], '1.11.0', '>=');
            }
        }
        if (!$modern) {
            return ssh2_connect(_DOCKER_IP_, _DOCKER_PORT_);
        }
        return ssh2_connect(_DOCKER_IP_, _DOCKER_PORT_, array(
            'kex' => 'curve25519-sha256,curve25519-sha256@libssh.org,ecdh-sha2-nistp256,ecdh-sha2-nistp384,ecdh-sha2-nistp521',
            'hostkey' => 'ssh-ed25519,ecdsa-sha2-nistp256,ecdsa-sha2-nistp384,ecdsa-sha2-nistp521,rsa-sha2-512,rsa-sha2-256'
        ));
    }
}
