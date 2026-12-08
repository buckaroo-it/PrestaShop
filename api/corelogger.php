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
use Buckaroo\PrestaShop\Src\Logs\LogContext;
use Buckaroo\PrestaShop\Src\Logs\LogFileWriter;
use Buckaroo\PrestaShop\Src\Logs\LogLevel;

if (!defined('_PS_VERSION_')) {
    exit;
}

class CoreLogger
{
    public const DEBUG = LogLevel::DEBUG;
    public const INFO = LogLevel::INFO;
    public const WARN = LogLevel::WARNING;
    public const ERROR = LogLevel::ERROR;

    public const LOG = true;

    /** Log directory below the shop root, outside the public module directory. */
    public const LOG_DIR = '/var/logs/buckaroo3/';

    public static $log_level = LogLevel::LABELS;
    private $level = LogLevel::DEFAULT_LEVEL;
    private $filename = 'logger';
    private $logtype = 'api';

    /**
     * @param string $filename part of the log file name, e.g. "return" for api-return-log-<date>.txt
     * @param string|int|null $level lowest level to write; null uses the level set in the module settings
     */
    public function __construct($filename = 'logger', $level = null)
    {
        $this->filename = (string) $filename;
        $this->level = $level === null
            ? LogLevel::configured()
            : (LogLevel::normalize($level) ?? LogLevel::DEFAULT_LEVEL);
    }

    public function getLevel(): string
    {
        return $this->level;
    }

    private function logEvent($info, $level, $descr = null)
    {
        if ((int) $level >= (int) $this->level) {
            $prefix = self::$log_level[$level] . ' ' . date('Y-m-d H:i:s') . ' ';
            $info_str = LogContext::text((string) $info);
            if (!is_null($descr)) {
                $info_str .= "\nDescription:\n" . LogContext::describe($descr) . "\n";
            }
            $this->write(
                $this->logtype . '-' . $this->filename . '-log-' . date('Y-m-d') . '.txt',
                $prefix . $info_str . "\n"
            );
        }
    }

    private function logUserEvent($info)
    {
        $this->write('report_log.txt', date('Y-m-d H:i:s') . '|||' . LogContext::text((string) $info) . "\n");
    }

    /**
     * Absolute log directory. PrestaShop's var/ is denied over HTTP by the core
     * var/.htaccess on Apache and by the recommended Nginx configuration, so the
     * logs are never downloadable, unlike files inside modules/buckaroo3/.
     */
    public static function logDirectory(): string
    {
        $root = defined('_PS_ROOT_DIR_') ? _PS_ROOT_DIR_ : dirname(__DIR__, 3);

        return rtrim($root, '/\\') . self::LOG_DIR;
    }

    private function write($filename, $content)
    {
        (new LogFileWriter(self::logDirectory()))->append($filename, $content);
    }

    public function logDebug($info, $descr = null)
    {
        $this->logEvent($info, self::DEBUG, $descr);
    }

    public function logError($info, $descr = null)
    {
        $this->logEvent($info, self::ERROR, $descr);
    }

    public function logForUser($info)
    {
        $this->logUserEvent($info);
    }

    public function logWarn($info, $descr = null)
    {
        $this->logEvent($info, self::WARN, $descr);
    }

    public function logInfo($info, $descr = null)
    {
        $this->logEvent($info, self::INFO, $descr);
    }
}
