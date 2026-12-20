<?php

/** Seven-day archive for recordings made by Voice & Chat destinations. */
class pbx_vc_recordings {
    private const TTL_SQL = "interval '168 hours'";
    private const PATH_TEST = "right(c.record_path, 14) = '/vc-recordings'
        AND c.domain_name = d.domain_name
        AND c.record_name = c.xml_cdr_uuid::text || '.wav'";
    private const ACTIVE = "d.domain_enabled = 'true'
        AND NOT EXISTS (
            SELECT 1 FROM v_pbx_services s JOIN v_pbx_tenants t USING (tenant_uuid)
            WHERE s.domain_uuid = d.domain_uuid AND NOT t.enabled
        )";

    private static function query(PDO $db, string $sql, array $parameters = []): PDOStatement {
        $statement = $db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    public static function ready(PDO $db): bool {
        return in_array(PHP_OS_FAMILY,['Linux','Windows'],true) &&
            (bool)$db->query("SELECT to_regclass('v_pbx_vc_recording_deliveries')")->fetchColumn();
    }

    private static function root(): string {
        // Windows backups include storage and recordings, but never this short-lived spool.
        if (PHP_OS_FAMILY === 'Windows') return pbx_paths::state() . '/voice-chat';
        return rtrim((string)config::load()->get('switch.recordings.dir', '/var/lib/freeswitch/recordings'), '/');
    }

    private static function directory(string $realm): ?string {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/D', $realm)) {
            return null;
        }
        return self::root() . '/' . $realm . '/vc-recordings';
    }

    private static function path(array $row): ?string {
        $directory = self::directory($row['domain_name']);
        $id = $row['recording_uuid'];
        if ($directory === null || $directory !== $row['record_path'] ||
            !is_uuid($id) || $row['record_name'] !== "$id.wav") {
            return null;
        }
        $file = $directory . '/' . $row['record_name'];
        return !is_link(dirname($directory)) && !is_link($directory) && !is_link($file)
            && is_file($file) && pbx_paths::contains(self::root(), $file) ? $file : null;
    }

    public static function email(PDO $db, string $domain): string {
        return (string)self::query($db,
            'SELECT recipient FROM v_pbx_vc_recording_settings WHERE domain_uuid = ?', [$domain])->fetchColumn();
    }

    public static function saveEmail(PDO $db, string $domain, string $email): void {
        $email = trim($email);
        if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw new InvalidArgumentException('Enter one valid email address.');
        }
        self::query($db, 'INSERT INTO v_pbx_vc_recording_settings (domain_uuid, recipient, revision)
            VALUES (?, ?, ?) ON CONFLICT (domain_uuid) DO UPDATE SET recipient = EXCLUDED.recipient,
                revision = EXCLUDED.revision, changed_at = now()
            WHERE v_pbx_vc_recording_settings.recipient <> EXCLUDED.recipient', [$domain, $email, uuid()]);
    }

    public static function listing(PDO $db, string $domain, int $page, int $pageSize): array {
        $pageSize = min(100, max(1, $pageSize));
        $offset = min(1000000, max(0, $page) * $pageSize);
        return self::query($db, "SELECT c.xml_cdr_uuid AS recording_uuid, c.end_stamp AS created_at,
            c.caller_id_number AS caller_id, c.destination_number,
            CASE WHEN COALESCE(s.recipient, '') = '' THEN 'disabled'
                WHEN m.revision = s.revision THEN COALESCE(NULLIF(e.email_status, ''), 'queued')
                WHEN c.end_stamp >= s.changed_at AND m.recording_uuid IS NULL THEN 'pending'
                ELSE 'disabled' END AS delivery_state
            FROM v_xml_cdr c JOIN v_domains d USING (domain_uuid)
            LEFT JOIN v_pbx_vc_recording_settings s USING (domain_uuid)
            LEFT JOIN v_pbx_vc_recording_deliveries m
                ON m.domain_uuid = c.domain_uuid AND m.recording_uuid = c.xml_cdr_uuid
            LEFT JOIN v_email_queue e ON e.email_queue_uuid = m.queue_uuid
            WHERE c.domain_uuid = ? AND " . self::PATH_TEST . " AND " . self::ACTIVE .
            " AND c.end_stamp > now() - " . self::TTL_SQL .
            " ORDER BY c.end_stamp DESC, c.xml_cdr_uuid DESC LIMIT " . ($pageSize + 1) . " OFFSET $offset",
            [$domain])->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function audio(PDO $db, string $domain, string $id): ?string {
        if (!is_uuid($id)) {
            return null;
        }
        $row = self::query($db, "SELECT c.xml_cdr_uuid AS recording_uuid, c.domain_name, c.record_name, c.record_path
            FROM v_xml_cdr c JOIN v_domains d USING (domain_uuid)
            WHERE c.domain_uuid = ? AND c.xml_cdr_uuid = ? AND " . self::PATH_TEST . " AND " . self::ACTIVE .
            " AND c.end_stamp > now() - " . self::TTL_SQL, [$domain, $id])->fetch(PDO::FETCH_ASSOC);
        return $row ? self::path($row) : null;
    }

    public static function shared(PDO $db, string $token): ?array {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $row = self::query($db, "SELECT m.domain_uuid, m.recording_uuid
            FROM v_pbx_vc_recording_deliveries m JOIN v_pbx_vc_recording_settings s USING (domain_uuid)
            WHERE m.token_hash = ? AND m.expires_at > now() AND m.revision = s.revision AND s.recipient <> ''",
            [hash('sha256', $token)])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $host = pbx_tenant_domains::hostname((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== pbx_tenant_domains::hostname(pbx_paths::host()) &&
            pbx_tenant_domains::requestDomain($db) !== $row['domain_uuid']) {
            return null;
        }
        $path = self::audio($db, $row['domain_uuid'], $row['recording_uuid']);
        return $path ? [$path, $row['recording_uuid']] : null;
    }

    /** Range support lets browsers and email clients seek without downloading the whole call. */
    public static function stream(string $path, string $recordingUuid): void {
        $file = @fopen($path, 'rb');
        if (!$file) {
            http_response_code(404);
            return;
        }
        try {
            $size = fstat($file)['size'] ?? 0;
            if ($size <= 44) {
                http_response_code(404);
                return;
            }
            $first = 0;
            $last = $size - 1;
            $range = $_SERVER['HTTP_RANGE'] ?? null;
            if ($range !== null) {
                $valid = preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $parts)
                    && ($parts[1] !== '' || $parts[2] !== '');
                if ($valid && $parts[1] === '') {
                    $first = max(0, $size - (int)$parts[2]);
                } elseif ($valid) {
                    $first = (int)$parts[1];
                    if ($parts[2] !== '') {
                        $last = min($last, (int)$parts[2]);
                    }
                }
                if (!$valid || $first > $last) {
                    http_response_code(416);
                    header('Content-Range: bytes */' . $size);
                    return;
                }
                http_response_code(206);
                header("Content-Range: bytes $first-$last/$size");
            }
            $remaining = $last - $first + 1;
            header('Content-Type: audio/wav');
            header('Content-Length: ' . $remaining);
            header('Accept-Ranges: bytes');
            header('Content-Disposition: inline; filename="call-' . $recordingUuid . '.wav"');
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') {
                return;
            }
            fseek($file, $first);
            while ($remaining > 0 && ($data = fread($file, min(65536, $remaining))) !== false && $data !== '') {
                echo $data;
                $remaining -= strlen($data);
            }
        } finally {
            fclose($file);
        }
    }

    private static function queue(PDO $db): void {
        $rows = self::query($db, "SELECT c.xml_cdr_uuid AS recording_uuid, c.domain_uuid,
            c.record_name, c.record_path, c.domain_name, s.recipient, s.revision,
            c.end_stamp + " . self::TTL_SQL . " AS expires_at
            FROM v_pbx_vc_recording_settings s JOIN v_domains d USING (domain_uuid)
            JOIN v_xml_cdr c USING (domain_uuid)
            WHERE s.recipient <> '' AND c.end_stamp >= s.changed_at AND c.end_stamp > now() - " . self::TTL_SQL .
            " AND " . self::PATH_TEST . " AND " . self::ACTIVE . "
            AND NOT EXISTS (SELECT 1 FROM v_pbx_vc_recording_deliveries m
                WHERE m.domain_uuid=c.domain_uuid AND m.recording_uuid=c.xml_cdr_uuid)
            ORDER BY c.end_stamp DESC LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $file = self::path($row);
            if ($file === null || @filesize($file) <= 44) {
                continue;
            }
            $token = bin2hex(random_bytes(32));
            $base = pbx_tenant_domains::url($db, $row['domain_uuid']) . '/app/pbx_vc_recordings/share.php?token=' . $token;
            $player = htmlspecialchars($base, ENT_QUOTES, 'UTF-8');
            $body = '<p>A Voice &amp; Chat call recording is available.</p>'
                . '<audio controls preload="none" src="' . $player . '&amp;audio=1"></audio>'
                . '<p><a href="' . $player . '">Play recording</a></p>'
                . '<p>Anyone with this link can listen until the recording expires seven days after the call ended.</p>';
            $id = uuid();
            // One transaction claims a finished call and enqueues its mail. A retry cannot send it twice.
            self::query($db, "WITH claimed AS (
                INSERT INTO v_pbx_vc_recording_deliveries (domain_uuid, recording_uuid, revision, queue_uuid, token_hash, expires_at)
                SELECT domain_uuid, ?, revision, ?, ?, ? FROM v_pbx_vc_recording_settings
                WHERE domain_uuid = ? AND revision = ?
                ON CONFLICT (domain_uuid, recording_uuid) DO NOTHING RETURNING *
            ) INSERT INTO v_email_queue
                (email_queue_uuid, domain_uuid, hostname, email_date, email_to, email_subject, email_body, email_status, insert_date)
                SELECT queue_uuid, domain_uuid, ?, now(), ?, 'Voice & Chat call recording', ?, 'waiting', now() FROM claimed",
                [$row['recording_uuid'], $id, hash('sha256', $token), $row['expires_at'],
                    $row['domain_uuid'], $row['revision'], gethostname(), $row['recipient'], $body]);
        }
    }

    /** The call is complete before it is eligible for CDR-based removal. */
    private static function expire(PDO $db): void {
        $rows = self::query($db, "SELECT c.xml_cdr_uuid AS recording_uuid, c.domain_uuid,
            c.domain_name, c.record_name, c.record_path
            FROM v_xml_cdr c JOIN v_domains d USING (domain_uuid) WHERE " . self::PATH_TEST .
            " AND c.end_stamp <= now() - " . self::TTL_SQL . " ORDER BY c.end_stamp LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $path = self::path($row);
            if ($path !== null && !@unlink($path)) {
                error_log('OpenWeb PBX could not remove expired VC audio');
                continue;
            }
            self::query($db, "UPDATE v_xml_cdr SET record_name=NULL, record_path=NULL, record_length=NULL
                WHERE domain_uuid=? AND xml_cdr_uuid=? AND record_path=? AND record_name=?",
                [$row['domain_uuid'], $row['recording_uuid'], $row['record_path'], $row['record_name']]);
        }
        $db->exec("WITH expired AS (
            DELETE FROM v_pbx_vc_recording_deliveries WHERE expires_at <= now() RETURNING queue_uuid
        ) DELETE FROM v_email_queue e USING expired x WHERE e.email_queue_uuid=x.queue_uuid");
    }

    /** A deleted or failed CDR import must not leave audio on disk indefinitely. */
    private static function expireOrphans(): void {
        $root = self::root();
        if (!is_dir($root) || is_link($root)) {
            return;
        }
        $limit = time() - 7 * 86400;
        foreach (new DirectoryIterator($root) as $realm) {
            if ($realm->isDot() || !$realm->isDir() || $realm->isLink()) {
                continue;
            }
            $directory = self::directory($realm->getFilename());
            if ($directory === null || !is_dir($directory) || is_link($directory)) {
                continue;
            }
            foreach (new DirectoryIterator($directory) as $file) {
                $name = $file->getFilename();
                if ($file->isFile() && !$file->isLink() && str_ends_with($name, '.wav') &&
                    is_uuid(substr($name, 0, -4)) && $file->getMTime() <= $limit &&
                    !@unlink($file->getPathname())) {
                    error_log('OpenWeb PBX could not remove expired unindexed VC audio');
                }
            }
        }
    }

    public static function maintain(PDO $db): void {
        if (!self::ready($db)) {
            return;
        }
        if (!$db->query('SELECT pg_try_advisory_lock(20933, 7)')->fetchColumn()) {
            return;
        }
        try {
            self::expire($db);
            if (gmdate('i') === '17') {
                self::expireOrphans();
            }
            self::queue($db);
        } finally {
            $db->query('SELECT pg_advisory_unlock(20933, 7)');
        }
    }
}
