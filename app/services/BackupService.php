<?php
/**
 * app/services/BackupService.php
 * Creates database backups as .sql (or .sql.gz when zlib is available).
 *
 * The dump is written in PHP through PDO, so it needs no mysqldump.exe and no
 * password on a command line. Each run is recorded in the `backups` table.
 * Requires config/config.php (DB_NAME, BACKUP_PATH).
 *
 * To restore, import the .sql file in phpMyAdmin (unzip .gz first). Restoring
 * replaces the current tables, so do it deliberately.
 */
class BackupService
{
    /**
     * Run one backup.
     * @return array{ok:bool,file:string,size:int,message:string,pruned:int}
     */
    public static function run(PDO $pdo, string $by, string $type = 'manual', int $retentionDays = 30): array
    {
        @set_time_limit(0);
        $result = ['ok' => false, 'file' => '', 'size' => 0, 'message' => '', 'pruned' => 0];

        // One backup at a time.
        if (!(int) $pdo->query("SELECT GET_LOCK('nfa_backup', 0)")->fetchColumn()) {
            $result['message'] = 'Another backup is already running. Try again in a minute.';
            return $result;
        }

        $full   = '';
        $handle = null;
        $gz     = function_exists('gzopen');

        try {
            $dir  = self::prepareFolder();
            $file = DB_NAME . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql' . ($gz ? '.gz' : '');
            $full = $dir . DIRECTORY_SEPARATOR . $file;

            $handle = $gz ? @gzopen($full, 'wb6') : @fopen($full, 'wb');
            if (!$handle) {
                throw new RuntimeException('Could not create the backup file in ' . $dir . '.');
            }

            $write = function (string $text) use ($handle, $gz) {
                $written = $gz ? gzwrite($handle, $text) : fwrite($handle, $text);
                if ($written === false) {
                    throw new RuntimeException('Could not write to the backup file. The disk may be full.');
                }
            };
            self::dump($pdo, $write);

            $gz ? gzclose($handle) : fclose($handle);
            $handle = null;

            clearstatcache(true, $full);
            $size = (int) filesize($full);
            if ($size <= 0) {
                throw new RuntimeException('The backup file is empty.');
            }

            self::record($pdo, 'success', $size, $file, $by, $type, null);
            $result = ['ok' => true, 'file' => $file, 'size' => $size, 'message' => '', 'pruned' => 0];
            $result['pruned'] = self::prune($pdo, $retentionDays);
        } catch (Throwable $ex) {
            error_log('[backup] ' . $ex->getMessage());
            if ($handle) {
                $gz ? @gzclose($handle) : @fclose($handle);
            }
            if ($full !== '' && is_file($full)) {
                @unlink($full);
            }

            $message = $ex->getMessage();
            if ($ex instanceof PDOException && stripos($message, 'Unknown column') !== false) {
                $message = 'The backups table is missing the new columns. Run schema-backup-update.sql in phpMyAdmin.';
            }
            $result = ['ok' => false, 'file' => '', 'size' => 0, 'message' => $message, 'pruned' => 0];

            try {
                self::record($pdo, 'failed', 0, null, $by, $type, mb_substr($message, 0, 255));
            } catch (Throwable $ignored) {
                // Nothing more can be done; the error is already in the server log.
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('nfa_backup')");
        }

        return $result;
    }

    /**
     * Full path of a recorded backup file, or null if the name is unsafe or the
     * file is gone. Only names stored in the backups table should be passed in.
     */
    public static function path(string $file): ?string
    {
        if ($file === '' || $file !== basename($file) || !preg_match('/^[A-Za-z0-9_.-]+\.sql(\.gz)?$/', $file)) {
            return null;
        }
        $dir  = realpath(BACKUP_PATH);
        $full = $dir ? realpath($dir . DIRECTORY_SEPARATOR . $file) : false;
        if (!$dir || !$full || strpos($full, $dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($full)) {
            return null;
        }
        return $full;
    }

    /**
     * Delete files older than $days, keeping the newest successful backup no
     * matter how old. The history rows stay; only the file reference is cleared.
     */
    public static function prune(PDO $pdo, int $days): int
    {
        $days = max(1, $days);
        $st = $pdo->query(
            'SELECT id, file_name FROM backups
             WHERE file_name IS NOT NULL
               AND created_at < NOW() - INTERVAL ' . $days . ' DAY
               AND id <> COALESCE((SELECT id FROM (SELECT id FROM backups WHERE status = \'success\'
                                                    ORDER BY created_at DESC, id DESC LIMIT 1) newest), 0)'
        );
        $removed = 0;
        $clear   = $pdo->prepare('UPDATE backups SET file_name = NULL WHERE id = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $path = self::path((string) $row['file_name']);
            if ($path) {
                @unlink($path);
            }
            $clear->execute([(int) $row['id']]);
            $removed++;
        }
        return $removed;
    }

    /* ---------- internals ---------- */

    private static function prepareFolder(): string
    {
        $dir = BACKUP_PATH;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the backup folder ' . $dir . '.');
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('The web server cannot write to the backup folder ' . $dir . '.');
        }
        // Backup files contain password hashes: never let the web server hand them out.
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess',
                "# Backups must never be downloaded directly.\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
        return $dir;
    }

    private static function record(PDO $pdo, string $status, int $size, ?string $file, string $by, string $type, ?string $message): void
    {
        $pdo->prepare(
            'INSERT INTO backups (created_at, status, size_bytes, file_name, created_by, backup_type, message)
             VALUES (NOW(), ?, ?, ?, ?, ?, ?)'
        )->execute([$status, $size, $file, substr($by, 0, 30), $type === 'scheduled' ? 'scheduled' : 'manual', $message]);
    }

    /** Write CREATE TABLE and INSERT statements for every base table. */
    private static function dump(PDO $pdo, callable $write): void
    {
        $write("-- NFA Stock Prediction database backup\n"
            . '-- Database: ' . DB_NAME . "\n"
            . '-- Created:  ' . date('Y-m-d H:i:s') . "\n\n"
            . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        $tables = $pdo->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
        )->fetchAll(PDO::FETCH_COLUMN);

        $chunk = 500;
        foreach ($tables as $table) {
            $q      = '`' . str_replace('`', '``', $table) . '`';
            $create = $pdo->query('SHOW CREATE TABLE ' . $q)->fetch(PDO::FETCH_NUM);
            $write('-- Table ' . $table . "\nDROP TABLE IF EXISTS " . $q . ";\n" . $create[1] . ";\n\n");

            for ($offset = 0; ; $offset += $chunk) {
                $rows = $pdo->query('SELECT * FROM ' . $q . ' ORDER BY 1 LIMIT ' . $chunk . ' OFFSET ' . $offset)
                    ->fetchAll(PDO::FETCH_NUM);
                if (!$rows) {
                    break;
                }
                $tuples = [];
                foreach ($rows as $row) {
                    $vals = [];
                    foreach ($row as $v) {
                        $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
                    }
                    $tuples[] = '(' . implode(',', $vals) . ')';
                }
                $write('INSERT INTO ' . $q . " VALUES\n" . implode(",\n", $tuples) . ";\n");
                if (count($rows) < $chunk) {
                    break;
                }
            }
            $write("\n");
        }

        $write("SET FOREIGN_KEY_CHECKS=1;\n-- End of backup\n");
    }
}