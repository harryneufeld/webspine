<?php
declare(strict_types=1);
namespace Webspine\Uploads;
use Webspine\{Files,Request,UploadedFile};

/**
 * Private upload storage: files under storage/uploads/files/, one SQLite record each with a deletion
 * date. prune() removes expired files; erase() removes everything for one reference.
 */
final class UploadStore implements Uploads {
    public const MAX_KEEP_DAYS = 3650;
    /** Deletion log rows (ids, reasons and dates only) are kept this long. */
    public const LOG_DAYS = 365;
    /** Files without a record are removed by prune() once they are this old. */
    private const ORPHAN_SECONDS = 86400;
    private const SCAN_LIMIT = 10000;
    private ?\PDO $connection = null;
    public function __construct(private string $root) {}
    private function directory(): string { return Files::target($this->root, 'storage/uploads'); }
    private function database(): string { return $this->directory() . '/uploads.sqlite'; }
    private function files(): string { return $this->directory() . '/files'; }
    private function db(): \PDO {
        if ($this->connection) return $this->connection;
        if (!is_file($this->database())) throw new \RuntimeException('Install the upload store first: uploads:install.');
        $db = self::open($this->database());
        if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== 1) throw new \RuntimeException('Unsupported upload store schema.');
        return $this->connection = $db;
    }
    private static function open(string $path): \PDO {
        $db = new \PDO('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('PRAGMA synchronous=FULL');
        $db->exec('PRAGMA secure_delete=ON');
        return $db;
    }
    public function install(): void {
        $previous = umask(0007);
        try {
            foreach ([$this->directory(), $this->files()] as $directory) {
                if (is_dir($directory)) continue;
                if (!mkdir($directory, 02770, true) && !is_dir($directory)) throw new \RuntimeException('Cannot create private upload storage.');
                if (PHP_OS_FAMILY !== 'Windows') {
                    $group = filegroup($this->root . '/storage');
                    if ($group === false || !chgrp($directory, $group) || !chmod($directory, 02770)) throw new \RuntimeException('Cannot configure shared upload storage group.');
                }
            }
            $db = self::open($this->database());
            $db->exec('PRAGMA journal_mode=WAL');
            $schema = (int) $db->query('PRAGMA user_version')->fetchColumn();
            if (!in_array($schema, [0, 1], true)) throw new \RuntimeException('Unsupported upload store schema.');
            $db->exec('BEGIN IMMEDIATE');
            try {
                $db->exec('CREATE TABLE IF NOT EXISTS uploads (
                    id TEXT PRIMARY KEY, form TEXT NOT NULL, ref TEXT NOT NULL, name TEXT NOT NULL,
                    media_type TEXT NOT NULL, size INTEGER NOT NULL, sha256 TEXT NOT NULL,
                    created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL)');
                $db->exec('CREATE INDEX IF NOT EXISTS uploads_ref ON uploads(ref)');
                $db->exec('CREATE INDEX IF NOT EXISTS uploads_expiry ON uploads(expires_at)');
                $db->exec("CREATE TABLE IF NOT EXISTS deletions (
                    id TEXT NOT NULL, form TEXT NOT NULL, reason TEXT NOT NULL CHECK(reason IN ('used','expired','erased')),
                    created_at INTEGER NOT NULL, deleted_at INTEGER NOT NULL)");
                $db->exec('CREATE INDEX IF NOT EXISTS deletions_age ON deletions(deleted_at)');
                $db->exec('CREATE TABLE IF NOT EXISTS state (key TEXT PRIMARY KEY, value INTEGER NOT NULL)');
                $db->exec('PRAGMA user_version=1');
                $db->exec('COMMIT');
            } catch (\Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
            if (PHP_OS_FAMILY !== 'Windows' && (!chgrp($this->database(), filegroup($this->directory())) || !chmod($this->database(), 0660))) throw new \RuntimeException('Cannot configure upload database permissions.');
        } finally { umask($previous); }
    }
    /**
     * Move an accepted upload into private storage and record it.
     * @param string $form Form or feature name, as in FormGuard.
     * @param string $ref Your reference for the submission, such as a queue job or ticket id. Not an e-mail address.
     * @param int $keepDays Deletion date in days from now, 1–3650; delete() earlier once the file was used.
     */
    public function store(UploadedFile $file, string $form, string $ref, int $keepDays, ?int $now = null): StoredUpload {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $form)) throw new \InvalidArgumentException('Invalid upload form name.');
        self::checkRef($ref);
        if ($keepDays < 1 || $keepDays > self::MAX_KEEP_DAYS) throw new \InvalidArgumentException('Keep uploads for 1 to 3650 days.');
        $db = $this->db();
        $now ??= time();
        $id = bin2hex(random_bytes(16));
        $path = $this->files() . '/' . $id;
        $type = $file->mediaType();
        $hash = $file->sha256();
        $previous = umask(0007);
        try { $file->moveTo($path); } finally { umask($previous); }
        try {
            if (PHP_OS_FAMILY !== 'Windows') chmod($path, 0660);
            $size = filesize($path);
            if ($size === false) throw new \RuntimeException('Cannot read stored upload.');
            $upload = new StoredUpload($id, $form, $ref, $file->name, $type, $size, $hash, $now, $now + $keepDays * 86400, $path);
            $db->prepare('INSERT INTO uploads(id,form,ref,name,media_type,size,sha256,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $form, $ref, $upload->name, $type, $size, $hash, $now, $upload->expiresAt]);
            return $upload;
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
    }
    public function find(string $id): ?StoredUpload {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) return null;
        $stmt = $this->db()->prepare('SELECT * FROM uploads WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $this->upload($row) : null;
    }
    /** @return list<StoredUpload> Everything kept for one reference, oldest first. */
    public function forRef(string $ref): array {
        self::checkRef($ref);
        $stmt = $this->db()->prepare('SELECT * FROM uploads WHERE ref=? ORDER BY created_at,id');
        $stmt->execute([$ref]);
        return array_map($this->upload(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }
    /** Delete one upload now, for example after its mail was sent. False when it is already gone. */
    public function delete(string $id, string $reason = 'used', ?int $now = null): bool {
        if (!in_array($reason, ['used', 'expired', 'erased'], true)) throw new \InvalidArgumentException('Invalid deletion reason.');
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) return false;
        $db = $this->db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $db->prepare('SELECT id,form,created_at FROM uploads WHERE id=?');
            $stmt->execute([$id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) { $db->exec('COMMIT'); return false; }
            $path = $this->files() . '/' . $id;
            // The file goes first: a failed unlink keeps the record, so a later run retries.
            if (is_file($path) && !unlink($path)) throw new \RuntimeException('Cannot delete upload file.');
            $db->prepare('DELETE FROM uploads WHERE id=?')->execute([$id]);
            $db->prepare('INSERT INTO deletions(id,form,reason,created_at,deleted_at) VALUES(?,?,?,?,?)')
                ->execute([$id, $row['form'], $reason, (int) $row['created_at'], $now ?? time()]);
            $db->exec('COMMIT');
            return true;
        } catch (\Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
    }
    /** Delete everything kept for one reference, for an erasure request. Returns the number deleted. */
    public function erase(string $ref, ?int $now = null): int {
        $count = 0;
        foreach ($this->forRef($ref) as $upload) if ($this->delete($upload->id, 'erased', $now)) $count++;
        return $count;
    }
    /**
     * Delete expired uploads (at most $limit per run), files without a record that are older than a
     * day, and deletion log rows older than LOG_DAYS.
     */
    public function prune(?int $now = null, int $limit = 1000): array {
        if ($limit < 1 || $limit > 100000) throw new \InvalidArgumentException('Invalid prune limit.');
        $now ??= time();
        $db = $this->db();
        $stmt = $db->prepare('SELECT id FROM uploads WHERE expires_at<=? ORDER BY expires_at,id LIMIT ?');
        $stmt->bindValue(1, $now, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        $expired = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) if ($this->delete($id, 'expired', $now)) $expired++;
        $orphans = 0;
        foreach ($this->orphans() as $path) {
            $modified = filemtime($path);
            if ($modified !== false && $modified <= $now - self::ORPHAN_SECONDS && $this->find(basename($path)) === null && unlink($path)) $orphans++;
        }
        $log = $db->prepare('DELETE FROM deletions WHERE deleted_at<?');
        $log->execute([$now - self::LOG_DAYS * 86400]);
        $db->prepare('INSERT INTO state(key,value) VALUES(\'last_prune_at\',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value')->execute([$now]);
        $remaining = (int) $db->query('SELECT COUNT(*) FROM uploads WHERE expires_at<=' . $now)->fetchColumn();
        return ['expired'=>$expired, 'orphan_files'=>$orphans, 'log_rows'=>$log->rowCount(), 'remaining_expired'=>$remaining];
    }
    public function diagnostics(?int $now = null): array {
        $now ??= time();
        $db = $this->db();
        $row = $db->query('SELECT COUNT(*) AS n, COALESCE(SUM(size),0) AS bytes FROM uploads')->fetch(\PDO::FETCH_ASSOC);
        $due = $db->prepare('SELECT COUNT(*) AS n, MIN(expires_at) AS oldest FROM uploads WHERE expires_at<=?');
        $due->execute([$now]);
        $due = $due->fetch(\PDO::FETCH_ASSOC);
        $last = $db->query("SELECT value FROM state WHERE key='last_prune_at'")->fetchColumn();
        $missing = 0;
        foreach ($db->query('SELECT id FROM uploads LIMIT ' . self::SCAN_LIMIT)->fetchAll(\PDO::FETCH_COLUMN) as $id) if (!is_file($this->files() . '/' . $id)) $missing++;
        return [
            'uploads'=>(int) $row['n'], 'bytes'=>(int) $row['bytes'], 'expired'=>(int) $due['n'],
            'oldest_overdue_seconds'=>$due['oldest'] === null ? null : $now - (int) $due['oldest'],
            'last_prune_at'=>$last === false ? null : gmdate('c', (int) $last),
            'missing_files'=>$missing, 'orphan_files'=>count($this->orphans()),
            'deletions_logged'=>(int) $db->query('SELECT COUNT(*) FROM deletions')->fetchColumn(),
        ];
    }
    /**
     * Warnings: overdue_uploads (expired for over a day: prune is not running), missing_files,
     * orphan_files, and PHP settings that would refuse uploads below the configured request limit.
     */
    public function health(int $maxRequest, ?int $now = null): array {
        $status = $this->diagnostics($now);
        $warnings = [];
        if (($status['oldest_overdue_seconds'] ?? 0) > 86400) $warnings[] = 'overdue_uploads';
        if ($status['missing_files'] > 0) $warnings[] = 'missing_files';
        if ($status['orphan_files'] > 0) $warnings[] = 'orphan_files';
        if ($maxRequest === 0) $warnings[] = 'uploads_disabled';
        if (!filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOL)) $warnings[] = 'php_file_uploads_off';
        $post = Request::iniBytes((string) ini_get('post_max_size'));
        if ($maxRequest > 0 && $post > 0 && $post < $maxRequest) $warnings[] = 'php_post_max_size_below_limit';
        $file = Request::iniBytes((string) ini_get('upload_max_filesize'));
        if ($maxRequest > 0 && $file > 0 && $file < $maxRequest) $warnings[] = 'php_upload_max_filesize_below_limit';
        if (!class_exists(\finfo::class)) $warnings[] = 'php_fileinfo_missing';
        return ['ok'=>!$warnings, 'warnings'=>$warnings, 'max_request_bytes'=>$maxRequest, 'store'=>$status];
    }
    /** @return list<string> Files in storage without a record. */
    private function orphans(): array {
        if (!is_dir($this->files())) return [];
        $db = $this->db();
        $check = $db->prepare('SELECT 1 FROM uploads WHERE id=?');
        $orphans = []; $seen = 0;
        foreach (new \DirectoryIterator($this->files()) as $entry) {
            if ($entry->isDot()) continue;
            if (++$seen > self::SCAN_LIMIT) break;
            if (!$entry->isFile() || $entry->isLink() || !preg_match('/^[a-f0-9]{32}$/D', $entry->getFilename())) continue;
            $check->execute([$entry->getFilename()]);
            if ($check->fetchColumn() === false) $orphans[] = $entry->getPathname();
            $check->closeCursor();
        }
        return $orphans;
    }
    private function upload(array $row): StoredUpload {
        return new StoredUpload($row['id'], $row['form'], $row['ref'], $row['name'], $row['media_type'], (int) $row['size'],
            $row['sha256'], (int) $row['created_at'], (int) $row['expires_at'], $this->files() . '/' . $row['id']);
    }
    private static function checkRef(string $ref): void {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D', $ref)) throw new \InvalidArgumentException('Use a reference of letters, digits, dots, colons, dashes or underscores (at most 100).');
    }
}
