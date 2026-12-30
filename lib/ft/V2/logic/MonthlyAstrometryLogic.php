<?php
require_once __DIR__ . '/../../../../service/FreeturePrometheusMetrics.php';

/** Webmin metadata in configuration.cfg; commented so Freeture ignores it. */
class MonthlyAstrometryLogic {
    const MARKER = '# WEBMIN_MONTHLY_ASTROMETRY = ';
    const PATTERN = '/^# WEBMIN_MONTHLY_ASTROMETRY = ([^\r\n]*)(?:\r?\n|$)/m';

    public static function validate($data) {
        if (!is_array($data)) {
            throw new InvalidArgumentException('Dati della calibrazione mancanti.');
        }
        $result = array();
        foreach (array('camera_code', 'month_start', 'model') as $key) {
            if (!isset($data[$key]) || !is_string($data[$key])) {
                throw new InvalidArgumentException('Campo obbligatorio: ' . $key);
            }
            $result[$key] = trim($data[$key]);
        }
        $result['camera_code'] = strtoupper($result['camera_code']);
        if (!preg_match('/^[A-Z0-9_-]{1,128}$/D', $result['camera_code'])) {
            throw new InvalidArgumentException('Codice camera non valido.');
        }
        if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])-01$/D', $result['month_start']) ||
                substr($result['month_start'], 0, 4) === '0000') {
            throw new InvalidArgumentException('Indicare il mese della calibrazione (AAAA-MM).');
        }
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $result['model'])) {
            throw new InvalidArgumentException('Nome del modello non valido.');
        }
        foreach (array('star_count', 'residual_az', 'residual_zd') as $key) {
            $value = isset($data[$key]) ? $data[$key] : '';
            if ($value === '' || $value === null) {
                $result[$key] = null;
            } elseif ((!is_string($value) && !is_int($value) && !is_float($value)) ||
                    !is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 ||
                    ($key === 'star_count' && ((float) $value != floor((float) $value) || (float) $value > 2147483647))) {
                throw new InvalidArgumentException('Valore non valido: ' . $key);
            } else {
                $result[$key] = $key === 'star_count' ? (int) $value : (float) $value;
            }
        }
        $result['parameters'] = array();
        if (!isset($data['parameters']) || !is_array($data['parameters'])) {
            throw new InvalidArgumentException('Coefficienti del modello mancanti.');
        }
        foreach (array('a0', 'xo', 'yo', 'xz', 'yz', 'v', 's', 'd', 'j', 'phi') as $key) {
            $value = isset($data['parameters'][$key]) ? $data['parameters'][$key] : null;
            if ((!is_string($value) && !is_int($value) && !is_float($value)) ||
                    !is_numeric($value) || !is_finite((float) $value)) {
                throw new InvalidArgumentException('Coefficiente numerico obbligatorio: ' . $key);
            }
            $result['parameters'][$key] = (float) $value;
        }
        // Standard PRISMA/PASCAL configurations use IDL ROTATE(..., 1).
        // Persist the convention explicitly so installations can select their own.
        $rotation = $data['fits_rotate'] ?? 1;
        if ((!is_int($rotation) && !is_string($rotation)) || !preg_match('/^[0-7]$/D', (string) $rotation)) {
            throw new InvalidArgumentException('Rotazione FITS IDL non valida (0-7).');
        }
        $result['fits_rotate'] = (int) $rotation;
        if (isset($data['fallback_from_reference'])) {
            self::referenceDate($result['camera_code'], $data['fallback_from_reference']);
            $result['fallback_from_reference'] = $data['fallback_from_reference'];
        }
        if (isset($data['solution_reference']) || isset($data['solution_date'])) {
            $reference = $data['solution_reference'] ?? '';
            $date = $data['solution_date'] ?? '';
            if ($date !== self::referenceDate($result['camera_code'], $reference)
                || substr($date, 0, 7) !== substr($result['month_start'], 0, 7) || isset($data['fallback_from_reference'])) {
                throw new InvalidArgumentException('Riferimento della soluzione importata non valido.');
            }
            $result['solution_reference'] = $reference;
            $result['solution_date'] = $date;
        }
        if (array_key_exists('history', $data)) {
            if (!is_array($data['history']) || count($data['history']) < 1 || count($data['history']) > 512) {
                throw new InvalidArgumentException('Storico astrometrico non valido (1-512 soluzioni).');
            }
            $history = array(); $dates = array();
            foreach ($data['history'] as $entry) {
                if (!is_array($entry) || array_key_exists('history', $entry) || !isset($entry['solution_reference'], $entry['solution_date'])) {
                    throw new InvalidArgumentException('Riferimento mancante nello storico astrometrico.');
                }
                $entry = self::validate($entry);
                if ($entry['camera_code'] !== $result['camera_code'] || isset($dates[$entry['solution_date']])) {
                    throw new InvalidArgumentException('Camera diversa o data ambigua nello storico astrometrico.');
                }
                $dates[$entry['solution_date']] = true;
                $history[] = $entry;
            }
            usort($history, function ($a, $b) { return strcmp($a['solution_date'], $b['solution_date']); });
            if ($result !== $history[count($history) - 1]) throw new InvalidArgumentException('La soluzione principale non coincide con l ultima dello storico.');
            $result['history'] = $history;
        }
        return $result;
    }

    /** Intervals run from each UTC solution date up to the next date, excluded. */
    public static function forObservation(array $calibration, $time) {
        if (empty($calibration['history'])) return $calibration;
        $history = $calibration['history'];
        if ($time === null) return $history[count($history) - 1]; // Compass can work without UTC.
        $date = gmdate('Y-m-d', (int) $time);
        // Match the IDL fallback before the first archived solution: use the earliest.
        $selected = $history[0];
        foreach ($history as $entry) {
            if (strcmp($entry['solution_date'], $date) > 0) break;
            $selected = $entry;
        }
        return $selected;
    }

    public static function referenceDate($cameraCode, $reference) {
        if (!is_string($reference) || !preg_match('/^' . preg_quote($cameraCode, '/') . '_([0-9]{6}(?:[0-9]{2})?)$/D', $reference, $match)) {
            throw new InvalidArgumentException('Riferimento soluzione non valido per questa stazione.');
        }
        $year = (int) substr($match[1], 0, 4); $month = (int) substr($match[1], 4, 2);
        $day = strlen($match[1]) === 8 ? (int) substr($match[1], 6, 2) : 1;
        if ($year < 1900 || $year > 2199 || !checkdate($month, max(1, $day), $year)) throw new InvalidArgumentException('Data soluzione non valida.');
        $date = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, max(1, $day)), new DateTimeZone('UTC'));
        return ($day === 0 ? $date->modify('-1 day') : $date)->format('Y-m-d');
    }

    public static function read($path) {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Impossibile leggere il file di configurazione Freeture.');
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                throw new RuntimeException('Impossibile bloccare il file di configurazione.');
            }
            $contents = stream_get_contents($handle);
            if ($contents === false) {
                throw new RuntimeException('Lettura della configurazione non riuscita.');
            }
            if (!preg_match(self::PATTERN, $contents, $matches)) {
                return null;
            }
            $data = json_decode($matches[1], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RuntimeException('La calibrazione salvata contiene JSON non valido.');
            }
            return self::validate($data);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Read the station identity, never the editable calibration camera field. */
    public static function stationCode($path) {
        $contents = @file_get_contents($path);
        if ($contents === false) throw new RuntimeException('Impossibile leggere la configurazione Freeture.');
        return self::stationCodeFromContents($contents);
    }

    private static function stationCodeFromContents($contents) {
        $settings = array();
        foreach (preg_split('/\r?\n/', $contents) as $line) {
            if (preg_match('/^\s*(STATION_CODE|DATA_PATH)\s*=\s*([^#]*)/', $line, $match)) {
                $settings[$match[1]] = trim($match[2]);
            }
        }
        $code = isset($settings['STATION_CODE']) ? $settings['STATION_CODE'] : '';
        if ($code === '' && !empty($settings['DATA_PATH'])) {
            $code = basename(rtrim($settings['DATA_PATH'], '/'));
        }
        $code = strtoupper($code);
        if (!preg_match('/^[A-Z0-9_-]{1,128}$/D', $code) || in_array($code, array('DEFAULT', 'NO_NAME'))) {
            throw new RuntimeException('Impostare e salvare il codice stazione nella configurazione Freeture prima di importare la calibrazione.');
        }
        return $code;
    }

    public static function save($path, $data, $expectedStationCode = null) {
        $data = self::validate($data);
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new RuntimeException('Impossibile codificare la calibrazione.');
        }
        // r+b never creates a missing configuration or truncates before locking.
        $handle = @fopen($path, 'r+b');
        if ($handle === false) {
            throw new RuntimeException('Impossibile scrivere il file di configurazione Freeture.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Impossibile bloccare il file di configurazione.');
            }
            $contents = stream_get_contents($handle);
            if ($contents === false) {
                throw new RuntimeException('Lettura della configurazione non riuscita.');
            }
            if ($expectedStationCode !== null && self::stationCodeFromContents($contents) !== $expectedStationCode) {
                throw new RuntimeException('Il codice stazione e cambiato durante l importazione. Riprovare.');
            }
            $newline = strpos($contents, "\r\n") !== false ? "\r\n" : "\n";
            $updated = preg_replace(self::PATTERN, '', $contents);
            if ($updated !== '' && substr($updated, -1) !== "\n") {
                $updated .= $newline;
            }
            $updated .= self::MARKER . $json . $newline;
            rewind($handle);
            $offset = 0;
            while ($offset < strlen($updated)) {
                $written = fwrite($handle, substr($updated, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Scrittura della configurazione non riuscita.');
                }
                $offset += $written;
            }
            if (!ftruncate($handle, strlen($updated)) || !fflush($handle)) {
                throw new RuntimeException('Salvataggio della configurazione non riuscito.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        FreeturePrometheusMetrics::refreshAfterSave($path);
        return $data;
    }
}
