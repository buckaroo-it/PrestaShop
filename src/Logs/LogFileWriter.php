<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * It is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this file
 *
 *  @author    Buckaroo.nl <plugins@buckaroo.nl>
 *  @copyright Copyright (c) Buckaroo B.V.
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Buckaroo\PrestaShop\Src\Logs;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Appends to the log files of CoreLogger and keeps the log directory bounded:
 * a file stops growing at a size limit, and daily files
 * (api-<channel>-log-<Y-m-d>.txt) older than the retention are removed whenever
 * a new daily file is started.
 *
 * Logging must never break a request, so every failure here is silent.
 */
class LogFileWriter
{
    /** A single log file never grows beyond this (plus the entry that passes it). */
    public const DEFAULT_MAX_BYTES = 10485760;

    /** Daily files are kept for this many days. */
    public const DEFAULT_RETENTION_DAYS = 30;

    /** Last line of a file that reached the size limit. */
    public const LIMIT_NOTICE = 'Warning: log file size limit reached; further entries for this file are not written.';

    private const DAILY_FILE = '/^api-[a-z0-9_-]*-log-(\d{4}-\d{2}-\d{2})\.txt$/';

    /** @var string */
    private $directory;

    /** @var int */
    private $maxBytes;

    /** @var int */
    private $retentionDays;

    public function __construct(
        string $directory,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $retentionDays = self::DEFAULT_RETENTION_DAYS
    ) {
        $this->directory = rtrim($directory, '/\\') . '/';
        $this->maxBytes = $maxBytes;
        $this->retentionDays = $retentionDays;
    }

    public function append(string $filename, string $content): void
    {
        $dir = $this->directory;
        // PrestaShop 9.1+ rejects a module as invalid if a warning is raised while it
        // is loaded (e.g. when the log directory cannot be created on a fresh install).
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        if (!is_writable($dir)) {
            return;
        }

        $path = $dir . $filename;
        clearstatcache(true, $path);
        $isNew = !is_file($path);
        $size = $isNew ? 0 : (int) @filesize($path);
        if ($size >= $this->maxBytes) {
            return;
        }

        if ($isNew && preg_match(self::DAILY_FILE, $filename)) {
            $this->prune();
        }

        if ($size + strlen($content) >= $this->maxBytes) {
            $content .= self::LIMIT_NOTICE . "\n";
        }
        @file_put_contents($path, $content, FILE_APPEND | LOCK_EX);
    }

    /**
     * Remove the daily files older than the retention. Other files in the
     * directory are left alone.
     *
     * @param int|null $now Unix time to count back from; the current time when null
     *
     * @return int number of files removed
     */
    public function prune(?int $now = null): int
    {
        $oldestKept = date('Y-m-d', ($now ?? time()) - $this->retentionDays * 86400);
        $removed = 0;
        foreach ((array) @scandir($this->directory) as $name) {
            if (!is_string($name)
                || !preg_match(self::DAILY_FILE, $name, $match)
                || $match[1] >= $oldestKept
                || !is_file($this->directory . $name)
            ) {
                continue;
            }
            if (@unlink($this->directory . $name)) {
                ++$removed;
            }
        }

        return $removed;
    }
}
