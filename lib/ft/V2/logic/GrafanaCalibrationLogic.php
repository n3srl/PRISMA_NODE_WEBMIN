<?php

/** Fixed read-only query; connection credentials stay on the PHP server. */
class GrafanaCalibrationLogic {
    public static function query($cameraCode) {
        if (!is_string($cameraCode) || !preg_match('/^[A-Z0-9_-]{1,128}$/D', $cameraCode)) {
            throw new InvalidArgumentException('Codice stazione non valido.');
        }
        return array('queries' => array(array(
            'refId' => 'A',
            'datasource' => array('type' => 'grafana-postgresql-datasource',
                'uid' => getenv('WEBMIN_GRAFANA_DATASOURCE_UID') ?: 'bfjxqlxosub5sb'),
            'rawSql' => "SELECT camera_code, to_char(month_start, 'YYYY-MM-DD') AS month_start, " .
                'star_count, residual_az, residual_zd, model, parameters::text AS parameters_json ' .
                "FROM public.monthly_astrometric_calibration WHERE camera_code = '" . $cameraCode .
                "' ORDER BY month_start DESC LIMIT 1",
            'format' => 'table', 'intervalMs' => 0
        )), 'from' => '0', 'to' => (string) (time() * 1000));
    }

    public static function fetch($payload) {
        if (!function_exists('curl_init')) throw new RuntimeException('Estensione PHP cURL non disponibile.');
        $url = rtrim(getenv('WEBMIN_GRAFANA_URL') ?: 'http://monitoring.prisma.inaf:3000', '/');
        if (!preg_match('~^https?://~i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Indirizzo Grafana non valido nella configurazione del server.');
        }
        $handle = curl_init($url . '/api/ds/query');
        $body = '';
        curl_setopt_array($handle, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'Accept: application/json'),
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => (getenv('WEBMIN_GRAFANA_USER') ?: 'prisma') . ':' . (getenv('WEBMIN_GRAFANA_PASSWORD') ?: 'prisma'),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > 1048576) return 0;
                $body .= $chunk;
                return strlen($chunk);
            }
        ));
        try {
            $ok = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_HTTP_CODE);
            if ($ok === false) throw new RuntimeException('Connessione a Grafana non riuscita o scaduta. La calibrazione non e stata modificata.');
            if ($status === 401 || $status === 403) throw new RuntimeException('Grafana ha rifiutato l autenticazione o l accesso al datasource.');
            if ($status !== 200) throw new RuntimeException('Grafana ha restituito HTTP ' . $status . '. La calibrazione non e stata modificata.');
            $response = json_decode($body, true);
            if (!is_array($response)) throw new RuntimeException('Risposta Grafana non valida.');
            return $response;
        } finally {
            curl_close($handle);
        }
    }

    public static function solution($response, $cameraCode) {
        $result = isset($response['results']['A']) ? $response['results']['A'] : null;
        if (!is_array($result) || !empty($result['error']) || (isset($result['status']) && $result['status'] !== 200)) {
            throw new RuntimeException('La query di calibrazione su Grafana non e riuscita.');
        }
        $frames = isset($result['frames']) ? $result['frames'] : array();
        if (!is_array($frames)) throw new RuntimeException('Formato della risposta Grafana inatteso.');
        if (count($frames) === 0 || (count($frames) === 1 && empty($frames[0]['data']['values']))) {
            throw new RuntimeException('Nessuna calibrazione mensile disponibile per ' . $cameraCode . '.');
        }
        if (count($frames) !== 1 || !isset($frames[0]['schema']['fields'], $frames[0]['data']['values']) ||
                !is_array($frames[0]['schema']['fields']) || !is_array($frames[0]['data']['values'])) {
            throw new RuntimeException('Formato della risposta Grafana inatteso.');
        }
        $row = array();
        foreach ($frames[0]['schema']['fields'] as $index => $field) {
            $column = isset($frames[0]['data']['values'][$index]) ? $frames[0]['data']['values'][$index] : array();
            if (!isset($field['name']) || !is_array($column) || count($column) !== 1) {
                throw new RuntimeException('Nessuna soluzione univoca ricevuta da Grafana.');
            }
            $row[$field['name']] = $column[0];
        }
        foreach (array('camera_code', 'month_start', 'star_count', 'residual_az', 'residual_zd', 'model', 'parameters_json') as $key) {
            if (!array_key_exists($key, $row)) throw new RuntimeException('Campo mancante nella risposta Grafana: ' . $key);
        }
        if ($row['camera_code'] !== $cameraCode) throw new RuntimeException('La soluzione ricevuta non appartiene alla stazione richiesta.');
        if (!is_string($row['parameters_json'])) throw new RuntimeException('Parametri della soluzione Grafana non validi.');
        $row['parameters'] = json_decode($row['parameters_json'], true);
        try {
            return MonthlyAstrometryLogic::validate($row);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Soluzione Grafana incompleta o non valida: ' . $e->getMessage());
        }
    }

    /** $fetch is a test seam; the HTTP endpoint never accepts a URL or query. */
    public static function import($path, $expectedCameraCode, $fetch = null) {
        $cameraCode = MonthlyAstrometryLogic::stationCode($path);
        if ($cameraCode !== $expectedCameraCode) throw new RuntimeException('Il codice stazione e cambiato. Confermare nuovamente l importazione.');
        $response = $fetch === null ? self::fetch(self::query($cameraCode)) : call_user_func($fetch, self::query($cameraCode));
        $solution = self::solution($response, $cameraCode);
        $existing = MonthlyAstrometryLogic::read($path);
        // Rotation describes local FITS display geometry, not the remote solution.
        if ($existing !== null) $solution['fits_rotate'] = $existing['fits_rotate'];
        return MonthlyAstrometryLogic::save($path, $solution, $cameraCode);
    }
}
