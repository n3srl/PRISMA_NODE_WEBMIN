<?php

/** Local textfile collector output. No network calls or Freeture restart. */
class FreeturePrometheusMetrics {
    const CONFIG_FILE = 'freeture_config.prom';
    const MASK_FILE = 'freeture_mask.prom';

    public static function refreshAfterSave($configurationPath) {
        // A monitoring failure must not undo an otherwise successful config save.
        if (!defined('_WEBROOTDIR_')) return;
        try {
            self::generate($configurationPath, _WEBROOTDIR_);
        } catch (RuntimeException $e) {
            error_log('[Freeture metrics] ' . $e->getMessage());
        }
    }

    public static function generate($configurationPath, $outputDirectory) {
        $directory = rtrim($outputDirectory, '/\\') . DIRECTORY_SEPARATOR;
        $lock = @fopen($directory . '.freeture_metrics.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Impossibile scrivere le metriche nella web root. Verificare i permessi.');
        }
        $temporary = array();
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Impossibile bloccare la generazione delle metriche.');
            $handle = @fopen($configurationPath, 'rb');
            if ($handle === false) throw new RuntimeException('Impossibile leggere la configurazione Freeture.');
            try {
                if (!flock($handle, LOCK_SH)) throw new RuntimeException('Impossibile leggere la configurazione Freeture.');
                $contents = stream_get_contents($handle);
                $stat = fstat($handle);
                if ($contents === false || $stat === false) throw new RuntimeException('Lettura della configurazione Freeture non riuscita.');
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            $settings = self::parse($contents);
            $files = array(
                self::CONFIG_FILE => self::configurationMetrics($settings, $stat['mtime']),
                self::MASK_FILE => self::maskMetrics($settings, dirname($configurationPath))
            );
            // Prepare both before publishing. Temporary files never match *.prom.
            foreach ($files as $name => $body) {
                $path = tempnam($directory, '.freeture_metrics_');
                if ($path === false) throw new RuntimeException('Impossibile creare il file temporaneo delle metriche.');
                $temporary[$name] = $path;
                if (@file_put_contents($path, $body) !== strlen($body) || !@chmod($path, 0644)) {
                    throw new RuntimeException('Scrittura delle metriche non riuscita.');
                }
            }
            foreach ($temporary as $name => $path) {
                if (!@rename($path, $directory . $name)) throw new RuntimeException('Pubblicazione delle metriche non riuscita.');
                unset($temporary[$name]);
            }
            return array('files' => array_keys($files), 'configurationModified' => $stat['mtime']);
        } finally {
            foreach ($temporary as $path) @unlink($path);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function parse($contents) {
        $settings = array();
        foreach (preg_split('/\r\n|\n|\r/', $contents) as $line) {
            if (!preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $match)) continue;
            $raw = $match[2];
            $quote = null;
            for ($i = 0; $i < strlen($raw); $i++) {
                if ($raw[$i] === '\\' && $quote !== null) { $i++; continue; }
                if ($quote !== null) {
                    if ($raw[$i] === $quote) $quote = null;
                } elseif ($raw[$i] === '"' || $raw[$i] === "'") {
                    $quote = $raw[$i];
                } elseif ($raw[$i] === '#') {
                    $raw = substr($raw, 0, $i);
                    break;
                }
            }
            $value = trim($raw);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
                $value = substr($value, 1, -1);
            }
            $settings[$match[1]] = $value;
        }
        ksort($settings);
        return $settings;
    }

    private static function label($value) {
        return str_replace(array('\\', '"', "\r", "\n"), array('\\\\', '\\"', '\\n', '\\n'), $value);
    }

    private static function configurationMetrics(array $settings, $mtime) {
        $body = "# HELP freeture_config_modified_timestamp_seconds Last modification of configuration.cfg (Unix seconds).\n" .
            "# TYPE freeture_config_modified_timestamp_seconds gauge\n" .
            'freeture_config_modified_timestamp_seconds ' . $mtime . "\n" .
            "# HELP freeture_config_value Numeric and boolean Freeture settings (true=1, false=0).\n" .
            "# TYPE freeture_config_value gauge\n";
        $info = "# HELP freeture_config_info Text Freeture settings, excluding mail and credentials.\n" .
            "# TYPE freeture_config_info gauge\n";
        foreach ($settings as $key => $value) {
            // SMTP settings contain credentials/addresses; never publish them.
            if (preg_match('/(?:^MAIL_|PASSWORD|PASSWD|SECRET|TOKEN|CREDENTIAL|LOGIN|USER|PRIVATE|COMMUNITY|(?:^|_)KEY(?:_|$))/', $key)) continue;
            $number = null;
            if (strcasecmp($value, 'true') === 0) $number = '1';
            elseif (strcasecmp($value, 'false') === 0) $number = '0';
            elseif (preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $value) && is_finite((float) $value)) {
                $number = json_encode((float) $value, JSON_PRESERVE_ZERO_FRACTION);
            }
            if ($number !== null) {
                $body .= 'freeture_config_value{key="' . $key . '"} ' . $number . "\n";
            } else {
                // Omit credential-bearing URLs even in otherwise public fields.
                if (preg_match('~[a-z][a-z0-9+.-]*://[^/\s]*@~i', $value)) continue;
                $info .= 'freeture_config_info{key="' . $key . '",value="' . self::label($value) . '"} 1' . "\n";
            }
        }
        return $body . $info;
    }

    private static function maskMetrics(array $settings, $configurationDirectory) {
        $path = isset($settings['ACQ_MASK_PATH']) ? $settings['ACQ_MASK_PATH'] : '';
        if ($path !== '' && !preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $path)) {
            $path = $configurationDirectory . DIRECTORY_SEPARATOR . $path;
        }
        clearstatcache(true, $path);
        $present = $path !== '' && is_file($path);
        $handle = $present ? @fopen($path, 'rb') : false;
        $body = "# HELP freeture_mask_enabled Whether ACQ_MASK_ENABLED is true.\n# TYPE freeture_mask_enabled gauge\n" .
            'freeture_mask_enabled ' . (isset($settings['ACQ_MASK_ENABLED']) && strcasecmp($settings['ACQ_MASK_ENABLED'], 'true') === 0 ? '1' : '0') . "\n" .
            "# HELP freeture_mask_present Whether the configured mask file exists.\n# TYPE freeture_mask_present gauge\n" .
            'freeture_mask_present ' . ($present ? '1' : '0') . "\n" .
            "# HELP freeture_mask_readable Whether the mask file can be read.\n# TYPE freeture_mask_readable gauge\n" .
            'freeture_mask_readable ' . ($handle !== false ? '1' : '0') . "\n";
        if ($handle === false) return $body;
        try {
            $before = fstat($handle);
            $hash = hash_init('sha256');
            $read = hash_update_stream($hash, $handle);
            $after = fstat($handle);
            if ($before === false || $after === false || $read !== $before['size'] ||
                    $before['size'] !== $after['size'] || $before['mtime'] !== $after['mtime']) {
                throw new RuntimeException('La maschera e cambiata durante la lettura. Riprovare.');
            }
            $digest = hash_final($hash);
            // Reads image headers without GD or conversion of the binary image.
            $size = @getimagesize($path);
        } finally {
            fclose($handle);
        }
        $body .= "# HELP freeture_mask_info SHA-256 identity of the configured mask.\n# TYPE freeture_mask_info gauge\n" .
            'freeture_mask_info{sha256="' . $digest . '"} 1' . "\n" .
            "# HELP freeture_mask_size_bytes Mask file size in bytes.\n# TYPE freeture_mask_size_bytes gauge\n" .
            'freeture_mask_size_bytes ' . $before['size'] . "\n" .
            "# HELP freeture_mask_modified_timestamp_seconds Last modification of the mask (Unix seconds).\n" .
            "# TYPE freeture_mask_modified_timestamp_seconds gauge\n" .
            'freeture_mask_modified_timestamp_seconds ' . $before['mtime'] . "\n";
        if ($size !== false) {
            $body .= "# HELP freeture_mask_width_pixels BMP width in pixels.\n# TYPE freeture_mask_width_pixels gauge\n" .
                'freeture_mask_width_pixels ' . $size[0] . "\n" .
                "# HELP freeture_mask_height_pixels BMP height in pixels.\n# TYPE freeture_mask_height_pixels gauge\n" .
                'freeture_mask_height_pixels ' . $size[1] . "\n";
        }
        return $body;
    }
}
