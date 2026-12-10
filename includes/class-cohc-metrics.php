<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Server metrics of contract 1.1 of controleonline/healthcheck-sdk (host, memory, CPU, disk/I-O, logs),
 * ported to PHP 7.4 (same rules as SystemMetrics + MetricsStore + MetricsConfig of the SDK).
 *
 * The collection never runs per request: WP-Cron (or the system cron) calls refresh() at most once a minute
 * and it writes a JSON snapshot atomically (temporary file + rename) in uploads/controleonline-healthcheck/.
 * The endpoint only read()s it. When the snapshot is missing or stale, one request may trigger one collection,
 * behind a non-blocking lock and at most one attempt per interval. Unreadable values are null; nothing here
 * throws; paths are never returned.
 */
final class COHC_Metrics
{
    public const CRON_HOOK = 'cohc_collect_metrics';
    public const CRON_SCHEDULE = 'cohc_minute';
    public const INTERVAL = 60;
    public const NAME_PATTERN = '/^[a-z0-9_.-]{1,40}$/';
    public const MAX_LOGS = 20;
    public const DEFAULT_MAX_FILES = 2000;
    public const LOGS_TIME_BUDGET = 1.0;
    private const MAX_SAMPLE_AGE = 3600;
    private const WHOLE_DISK = '/^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|hd[a-z]+|nvme\d+n\d+|mmcblk\d+)$/';

    /** @var string|null */
    private $disk;
    /** @var array<string, string> */
    private $logs;
    /** @var int */
    private $maxFiles;
    /** @var string */
    private $procDir;
    /** @var string */
    private $file;
    /** @var int */
    private $interval;
    /** @var bool */
    private $refreshOnRequest;
    /** @var array<string, mixed> */
    private $previous = array();
    /** @var array<string, mixed> */
    private $current = array();

    /** @param array<string, string> $logs name => folder or file */
    public function __construct(?string $disk, array $logs, int $maxFiles, string $file, string $procDir = '/proc', int $interval = self::INTERVAL, bool $refreshOnRequest = true)
    {
        $this->disk = $disk;
        $this->logs = $logs;
        $this->maxFiles = $maxFiles;
        $this->file = $file;
        $this->procDir = $procDir;
        $this->interval = $interval;
        $this->refreshOnRequest = $refreshOnRequest;
    }

    /** Instance for this WordPress site (healthcheck.json + defaults). */
    public static function forSite(): self
    {
        $configFile = defined('COHC_CONFIG_FILE') ? (string) COHC_CONFIG_FILE : WP_CONTENT_DIR . '/healthcheck.json';
        $debugLog = defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) && '' !== WP_DEBUG_LOG ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
        $config = self::config($configFile, ABSPATH, array('debug' => $debugLog));

        return new self($config['disk'], $config['logs'], $config['logs_max_files'], self::snapshotDir() . '/metrics.json');
    }

    public static function snapshotDir(): string
    {
        $uploads = function_exists('wp_upload_dir') ? wp_upload_dir(null, false) : array();
        $base = is_array($uploads) && !empty($uploads['basedir']) ? $uploads['basedir'] : WP_CONTENT_DIR . '/uploads';

        return rtrim($base, '/\\') . '/controleonline-healthcheck';
    }

    /**
     * Reads healthcheck.json (schema/config.schema.json of the SDK). Missing or invalid file = defaults.
     *
     * @param array<string, string> $defaultLogs
     *
     * @return array{disk: string|null, logs: array<string, string>, logs_max_files: int}
     */
    public static function config(?string $file, ?string $defaultDisk, array $defaultLogs): array
    {
        $data = array();
        if (null !== $file && '' !== $file && @is_file($file) && @is_readable($file)) {
            $decoded = json_decode((string) @file_get_contents($file), true);
            $data = is_array($decoded) ? $decoded : array();
        }
        $base = null !== $file ? dirname($file) : null;

        $disk = isset($data['disk']) && is_string($data['disk']) && '' !== trim($data['disk']) ? self::resolve(trim($data['disk']), $base) : $defaultDisk;
        $logs = array();
        $source = array_key_exists('logs', $data) && is_array($data['logs']) ? $data['logs'] : $defaultLogs;
        foreach ($source as $name => $path) {
            if (is_string($name) && preg_match(self::NAME_PATTERN, $name) && is_string($path) && '' !== trim($path) && count($logs) < self::MAX_LOGS) {
                $logs[$name] = self::resolve(trim($path), $base);
            }
        }
        $max = isset($data['logs_max_files']) && is_int($data['logs_max_files']) ? max(1, min($data['logs_max_files'], 100000)) : self::DEFAULT_MAX_FILES;

        return array('disk' => $disk, 'logs' => $logs, 'logs_max_files' => $max);
    }

    /** Block keys; every key is present in the report (null when unavailable). */
    public static function template(): array
    {
        return array(
            'host' => array('os', 'uptime_seconds'),
            'memory' => array('process_bytes', 'process_peak_bytes', 'process_limit_bytes', 'system_total_bytes', 'system_available_bytes',
                'system_used_bytes', 'system_used_percent', 'swap_total_bytes', 'swap_used_bytes'),
            'cpu' => array('cores', 'load_1m', 'load_5m', 'load_15m', 'load_percent', 'usage_percent', 'iowait_percent'),
            'disk' => array('total_bytes', 'used_bytes', 'free_bytes', 'used_percent', 'read_bytes', 'write_bytes',
                'read_bytes_per_second', 'write_bytes_per_second', 'busy_percent'),
        );
    }

    /** @return array<string, mixed> */
    public static function emptyMetrics(): array
    {
        $metrics = array();
        foreach (self::template() as $block => $keys) {
            $metrics[$block] = array_fill_keys($keys, null);
        }
        $metrics['logs'] = array('total_bytes' => null, 'items' => new \stdClass());

        return $metrics;
    }

    /**
     * Snapshot for the report. Only reads, except the locked fallback described in the class comment.
     *
     * @return array{collected_at: string|null, collected_age_seconds: int|null, metrics: array<string, mixed>}
     */
    public function read(): array
    {
        $snapshot = $this->load();
        if ($this->refreshOnRequest && (null === $snapshot || $this->age($snapshot) >= $this->interval)) {
            if ($this->refresh(false)) {
                $snapshot = $this->load();
            }
        }
        if (null === $snapshot) {
            return array('collected_at' => null, 'collected_age_seconds' => null, 'metrics' => self::emptyMetrics());
        }

        return array(
            'collected_at' => $snapshot['collected_at'],
            'collected_age_seconds' => max(0, (int) floor($this->age($snapshot))),
            'metrics' => $snapshot['metrics'] + self::emptyMetrics(),
        );
    }

    /** Collects and writes the snapshot (at most once per interval unless $force). Never throws. */
    public function refresh(bool $force = false): bool
    {
        $dir = dirname($this->file);
        if (!self::prepareDir($dir)) {
            return false;
        }
        $lockFile = $this->file . '.lock';
        $lock = @fopen($lockFile, 'c');
        if (false === $lock) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $snapshot = $this->load();
            if (!$force) {
                if (null !== $snapshot && $this->age($snapshot) < $this->interval) {
                    return false;
                }
                clearstatcache(true, $lockFile);
                $attempt = @filemtime($lockFile);
                $size = @filesize($lockFile);
                if (false !== $attempt && $size > 0 && time() - $attempt < $this->interval) {
                    return false;
                }
            }
            ftruncate($lock, 0);
            fwrite($lock, (string) time());
            fflush($lock);

            $metrics = $this->collect(isset($snapshot['raw']) && is_array($snapshot['raw']) ? $snapshot['raw'] : array());
            $now = microtime(true);
            $json = (string) json_encode(array(
                'collected_at' => gmdate('Y-m-d\TH:i:s', (int) $now) . '+00:00',
                'time' => $now,
                'metrics' => $metrics,
                'raw' => $this->current,
            ), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

            $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (false === @file_put_contents($tmp, $json)) {
                return false;
            }
            if (!@rename($tmp, $this->file)) {
                @unlink($tmp);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * Collects now (expensive: called only by refresh()).
     *
     * @param array<string, mixed> $previous raw counters of the previous collection
     *
     * @return array<string, mixed>
     */
    public function collect(array $previous = array()): array
    {
        $this->previous = $previous;
        $this->current = array('time' => microtime(true));
        $readers = array('host' => 'host', 'memory' => 'memory', 'cpu' => 'cpu', 'disk' => 'disk');
        $metrics = array();
        foreach (self::template() as $block => $keys) {
            try {
                $values = $this->{$readers[$block]}();
            } catch (\Throwable $e) {
                $values = array();
            }
            foreach ($keys as $key) {
                $metrics[$block][$key] = isset($values[$key]) ? $values[$key] : null;
            }
        }
        try {
            $metrics['logs'] = $this->logs();
        } catch (\Throwable $e) {
            $metrics['logs'] = array('total_bytes' => null, 'items' => new \stdClass());
        }

        return $metrics;
    }

    /** @return array<string, mixed> */
    public function raw(): array
    {
        return $this->current;
    }

    private function host(): array
    {
        $uptime = $this->readProc('uptime');

        return array(
            'os' => PHP_OS_FAMILY,
            'uptime_seconds' => null !== $uptime && preg_match('/^(\d+)/', $uptime, $m) ? (int) $m[1] : null,
        );
    }

    private function memory(): array
    {
        $memory = array(
            'process_bytes' => memory_get_usage(true),
            'process_peak_bytes' => memory_get_peak_usage(true),
        );
        $limit = COHC_Report::bytes((string) ini_get('memory_limit'));
        $memory['process_limit_bytes'] = $limit > 0 ? $limit : null;

        $info = $this->readProc('meminfo');
        if (null === $info) {
            return $memory;
        }
        $kb = static function (string $key) use ($info): ?int {
            return preg_match('/^' . $key . ':\s+(\d+) kB/m', $info, $m) ? (int) $m[1] * 1024 : null;
        };
        $total = $kb('MemTotal');
        $available = $kb('MemAvailable');
        $free = $kb('MemFree');
        if (null === $available && null !== $free) {
            $available = $free + (int) $kb('Buffers') + (int) $kb('Cached');
        }
        if (null !== $total && $total > 0 && null !== $available) {
            $used = max(0, $total - $available);
            $memory['system_total_bytes'] = $total;
            $memory['system_available_bytes'] = $available;
            $memory['system_used_bytes'] = $used;
            $memory['system_used_percent'] = round(100 * $used / $total, 1);
        }
        $swapTotal = $kb('SwapTotal');
        $swapFree = $kb('SwapFree');
        if (null !== $swapTotal && null !== $swapFree) {
            $memory['swap_total_bytes'] = $swapTotal;
            $memory['swap_used_bytes'] = max(0, $swapTotal - $swapFree);
        }

        return $memory;
    }

    private function cpu(): array
    {
        $cpu = array('cores' => $this->cores());
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        if (is_array($load) && 3 === count($load)) {
            $cpu['load_1m'] = round((float) $load[0], 2);
            $cpu['load_5m'] = round((float) $load[1], 2);
            $cpu['load_15m'] = round((float) $load[2], 2);
            if (null !== $cpu['cores']) {
                $cpu['load_percent'] = round(100 * $cpu['load_1m'] / $cpu['cores'], 1);
            }
        }

        $stat = $this->readProc('stat');
        if (null !== $stat && preg_match('/^cpu\s+(\d+(?:\s+\d+){3,})/m', $stat, $m)) {
            $ticks = array_pad(array_slice(array_map('intval', preg_split('/\s+/', trim($m[1]))), 0, 8), 8, 0);
            $this->current['cpu'] = $ticks;
            $before = isset($this->previous['cpu']) ? $this->previous['cpu'] : null;
            if (null !== $this->elapsed() && is_array($before) && 8 === count($before)) {
                $total = array_sum($ticks) - array_sum($before);
                $idle = ($ticks[3] + $ticks[4]) - ((int) $before[3] + (int) $before[4]);
                $iowait = $ticks[4] - (int) $before[4];
                if ($total > 0 && $idle >= 0 && $iowait >= 0) {
                    $cpu['usage_percent'] = round(100 * max(0, $total - $idle) / $total, 1);
                    $cpu['iowait_percent'] = round(100 * $iowait / $total, 1);
                }
            }
        }

        return $cpu;
    }

    private function disk(): array
    {
        $path = null !== $this->disk ? $this->disk : (getcwd() ?: null);
        if (null === $path) {
            return array();
        }
        $disk = array();
        $free = function_exists('disk_free_space') ? @disk_free_space($path) : false;
        $total = function_exists('disk_total_space') ? @disk_total_space($path) : false;
        if (false !== $free && false !== $total && $total > 0) {
            $disk['total_bytes'] = (int) $total;
            $disk['free_bytes'] = (int) $free;
            $disk['used_bytes'] = max(0, (int) $total - (int) $free);
            $disk['used_percent'] = round(100 * max(0, $total - $free) / $total, 1);
        }

        $io = $this->diskIo($path);
        if (null !== $io) {
            list($read, $write, $busyMs) = $io;
            $disk['read_bytes'] = $read;
            $disk['write_bytes'] = $write;
            $this->current['io'] = $io;
            $before = isset($this->previous['io']) ? $this->previous['io'] : null;
            $elapsed = $this->elapsed();
            if (null !== $elapsed && is_array($before) && 3 === count($before)
                && $read >= $before[0] && $write >= $before[1] && $busyMs >= $before[2]) {
                $disk['read_bytes_per_second'] = (int) round(($read - $before[0]) / $elapsed);
                $disk['write_bytes_per_second'] = (int) round(($write - $before[1]) / $elapsed);
                $disk['busy_percent'] = round(min(100, 100 * ($busyMs - $before[2]) / 1000 / $elapsed), 1);
            }
        }

        return $disk;
    }

    /** @return array{0: int, 1: int, 2: int}|null */
    private function diskIo(string $path): ?array
    {
        $stats = $this->readProc('diskstats');
        if (null === $stats) {
            return null;
        }
        $device = null;
        $stat = @stat($path);
        if (is_array($stat) && $stat['dev'] > 0) {
            $dev = $stat['dev'];
            $device = array((($dev >> 8) & 0xfff) | (($dev >> 32) & ~0xfff), ($dev & 0xff) | (($dev >> 12) & ~0xff));
        }
        $own = null;
        $all = null;
        foreach (preg_split('/\R/', $stats) ?: array() as $line) {
            $f = preg_split('/\s+/', trim($line));
            if (!is_array($f) || count($f) < 13) {
                continue;
            }
            $values = array((int) $f[5] * 512, (int) $f[9] * 512, (int) $f[12]);
            if (null !== $device && (int) $f[0] === $device[0] && (int) $f[1] === $device[1]) {
                $own = $values;
            }
            if (preg_match(self::WHOLE_DISK, $f[2])) {
                $all = null === $all ? $values : array($all[0] + $values[0], $all[1] + $values[1], max($all[2], $values[2]));
            }
        }

        return null !== $own ? $own : $all;
    }

    private function logs(): array
    {
        $deadline = microtime(true) + self::LOGS_TIME_BUDGET;
        $items = array();
        $total = null;
        foreach ($this->logs as $name => $path) {
            $item = $this->sizeOf($path, $deadline);
            $items[$name] = $item;
            if (null !== $item['bytes']) {
                $total = (null === $total ? 0 : $total) + $item['bytes'];
            }
        }

        return array('total_bytes' => $total, 'items' => $items ? $items : new \stdClass());
    }

    private function sizeOf(string $path, float $deadline): array
    {
        $empty = array('bytes' => null, 'files' => null, 'largest_file_bytes' => null, 'truncated' => false);
        if (@is_file($path)) {
            $size = @filesize($path);

            return false === $size ? $empty : array('bytes' => $size, 'files' => 1, 'largest_file_bytes' => $size, 'truncated' => false);
        }
        if (!@is_dir($path) || !@is_readable($path)) {
            return $empty;
        }
        $bytes = $files = $largest = 0;
        $truncated = false;
        $stack = array($path);
        while ($stack && !$truncated) {
            $dir = array_pop($stack);
            $handle = @opendir($dir);
            if (false === $handle) {
                continue;
            }
            while (false !== ($entry = readdir($handle))) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if ($files >= $this->maxFiles || microtime(true) > $deadline) {
                    $truncated = true;
                    break;
                }
                $full = $dir . DIRECTORY_SEPARATOR . $entry;
                if (@is_link($full)) {
                    continue;
                }
                if (@is_dir($full)) {
                    $stack[] = $full;
                } elseif (false !== ($size = @filesize($full))) {
                    ++$files;
                    $bytes += $size;
                    $largest = max($largest, $size);
                }
            }
            closedir($handle);
        }

        return array('bytes' => $bytes, 'files' => $files, 'largest_file_bytes' => $largest, 'truncated' => $truncated);
    }

    private function cores(): ?int
    {
        $info = $this->readProc('cpuinfo');
        if (null !== $info && ($cores = preg_match_all('/^processor\s*:/m', $info)) > 0) {
            return $cores;
        }
        $windows = getenv('NUMBER_OF_PROCESSORS');

        return is_string($windows) && ctype_digit($windows) && (int) $windows > 0 ? (int) $windows : null;
    }

    private function readProc(string $file): ?string
    {
        $path = rtrim($this->procDir, '/') . '/' . $file;
        $content = @is_readable($path) ? @file_get_contents($path) : false;

        return is_string($content) && '' !== $content ? $content : null;
    }

    private function elapsed(): ?float
    {
        $before = isset($this->previous['time']) ? $this->previous['time'] : null;
        if (!is_float($before) && !is_int($before)) {
            return null;
        }
        $elapsed = $this->current['time'] - $before;

        return $elapsed > 0.5 && $elapsed <= self::MAX_SAMPLE_AGE ? $elapsed : null;
    }

    private function load(): ?array
    {
        clearstatcache(true, $this->file);
        $content = @is_file($this->file) ? @file_get_contents($this->file) : false;
        $data = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($data) || !isset($data['collected_at'], $data['time'], $data['metrics']) || !is_string($data['collected_at'])
            || !is_numeric($data['time']) || !is_array($data['metrics'])) {
            return null;
        }
        $data['time'] = (float) $data['time'];
        if (isset($data['metrics']['logs']['items']) && array() === $data['metrics']['logs']['items']) {
            $data['metrics']['logs']['items'] = new \stdClass();
        }

        return $data;
    }

    private function age(array $snapshot): float
    {
        return microtime(true) - $snapshot['time'];
    }

    /** Creates the snapshot folder, closed to web access (Apache) and to directory listing. */
    private static function prepareDir(string $dir): bool
    {
        if (!@is_dir($dir) && !@mkdir($dir, 0775, true) && !@is_dir($dir)) {
            return false;
        }
        if (!@is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
        if (!@is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        }

        return true;
    }

    private static function resolve(string $path, ?string $base): string
    {
        $absolute = '/' === $path[0] || '\\' === $path[0] || 1 === preg_match('/^[a-zA-Z]:[\\\\\/]/', $path);
        if ($absolute || null === $base) {
            return $path;
        }

        return rtrim($base, '/\\') . '/' . ('.' === $path ? '' : $path);
    }
}
