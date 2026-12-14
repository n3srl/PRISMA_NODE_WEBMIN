<?php

/** Global preview options share the existing media settings JSON file. */
class MediaOverlayLogic {
    public static function keys() {
        return array('previewCompass', 'previewEquatorialGrid', 'previewStarNames',
            'previewDeepSkyNames', 'previewConstellations', 'previewMeteorRadiants', 'previewSolarSystem');
    }

    private static function preferences(array $data) {
        $preferences = array();
        foreach (self::keys() as $key) $preferences[$key] = isset($data[$key]) && $data[$key] === true;
        return $preferences;
    }

    public static function read($path) {
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new RuntimeException('Impossibile leggere le impostazioni media.');
        try {
            if (!flock($handle, LOCK_SH)) throw new RuntimeException('Impostazioni media occupate.');
            $contents = stream_get_contents($handle);
            $data = $contents === false ? null : json_decode($contents, true);
            if (!is_array($data)) throw new RuntimeException('Impossibile leggere le impostazioni media.');
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        return self::preferences($data);
    }

    public static function save($path, $options) {
        foreach (array('previewCompass', 'previewEquatorialGrid') as $key) {
            if (!is_array($options) || !isset($options[$key]) || !is_bool($options[$key])) {
                throw new InvalidArgumentException('Impostazione non valida: ' . $key);
            }
        }
        foreach (self::keys() as $key) {
            if (array_key_exists($key, $options) && !is_bool($options[$key])) {
                throw new InvalidArgumentException('Impostazione non valida: ' . $key);
            }
        }
        $handle = @fopen($path, 'r+b');
        if ($handle === false) throw new RuntimeException('Impossibile scrivere le impostazioni media.');
        try {
            if (!flock($handle, LOCK_EX)) throw new RuntimeException('Impostazioni media occupate.');
            $data = json_decode(stream_get_contents($handle), true);
            if (!is_array($data)) throw new RuntimeException('File impostazioni media non valido.');
            foreach (self::keys() as $key) {
                if (array_key_exists($key, $options)) $data[$key] = $options[$key];
            }
            $json = json_encode($data);
            rewind($handle);
            if (fwrite($handle, $json) !== strlen($json) || !ftruncate($handle, strlen($json)) || !fflush($handle)) {
                throw new RuntimeException('Salvataggio delle impostazioni media non riuscito.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        return self::preferences($data);
    }
}
