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

declare(strict_types=1);

namespace Buckaroo\PrestaShop\Tests\Unit\Logs;

use Buckaroo\PrestaShop\Src\Logs\LogFileWriter;
use PHPUnit\Framework\TestCase;

final class LogFileWriterTest extends TestCase
{
    /** 2026-12-05 12:00:00 UTC */
    private const NOW = 1796472000;

    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/buckaroo3-log-writer-' . bin2hex(random_bytes(4)) . '/';
    }

    protected function tearDown(): void
    {
        foreach ((array) @scandir($this->dir) as $name) {
            if (is_string($name) && is_file($this->dir . $name)) {
                unlink($this->dir . $name);
            }
        }
        if (is_dir($this->dir . 'archive')) {
            rmdir($this->dir . 'archive');
        }
        @rmdir($this->dir);
    }

    public function testAppendsToTheFileAndCreatesTheDirectory(): void
    {
        $writer = new LogFileWriter($this->dir);

        $writer->append('api-return-log-2026-12-05.txt', "first\n");
        $writer->append('api-return-log-2026-12-05.txt', "second\n");

        self::assertSame("first\nsecond\n", file_get_contents($this->dir . 'api-return-log-2026-12-05.txt'));
    }

    public function testAFileStopsGrowingAtTheSizeLimitAndSaysSoOnce(): void
    {
        $writer = new LogFileWriter($this->dir, 100);
        $file = 'api-return-log-2026-12-05.txt';
        $entry = str_repeat('x', 39) . "\n";

        for ($i = 0; $i < 10; ++$i) {
            $writer->append($file, $entry);
        }

        $content = (string) file_get_contents($this->dir . $file);
        self::assertSame(3, substr_count($content, $entry), 'entries are written until the limit is passed');
        self::assertSame(1, substr_count($content, LogFileWriter::LIMIT_NOTICE));
        self::assertStringEndsWith(LogFileWriter::LIMIT_NOTICE . "\n", $content);
    }

    public function testTheSizeLimitIsPerFile(): void
    {
        $writer = new LogFileWriter($this->dir, 10);
        $writer->append('api-return-log-2026-12-05.txt', str_repeat('x', 20) . "\n");
        $writer->append('api-return-log-2026-12-05.txt', "dropped\n");

        $writer->append('api-request-log-2026-12-05.txt', "kept\n");

        self::assertStringNotContainsString('dropped', (string) file_get_contents($this->dir . 'api-return-log-2026-12-05.txt'));
        self::assertSame("kept\n", file_get_contents($this->dir . 'api-request-log-2026-12-05.txt'));
    }

    public function testPruneRemovesDailyFilesOlderThanTheRetention(): void
    {
        mkdir($this->dir . 'archive', 0777, true);
        foreach ([
            'api-return-log-2026-12-05.txt',
            'api-return-log-2026-11-06.txt',
            'api-return-log-2026-11-04.txt',
            'api-request-log-2025-01-01.txt',
            'report_log.txt',
            'notes-2020-01-01.txt',
        ] as $name) {
            file_put_contents($this->dir . $name, 'x');
        }

        $removed = (new LogFileWriter($this->dir, LogFileWriter::DEFAULT_MAX_BYTES, 30))->prune(self::NOW);

        self::assertSame(2, $removed);
        self::assertFileExists($this->dir . 'api-return-log-2026-12-05.txt');
        self::assertFileExists($this->dir . 'api-return-log-2026-11-06.txt', '29 days old');
        self::assertFileDoesNotExist($this->dir . 'api-return-log-2026-11-04.txt', '31 days old');
        self::assertFileDoesNotExist($this->dir . 'api-request-log-2025-01-01.txt');
        self::assertFileExists($this->dir . 'report_log.txt', 'not a daily file');
        self::assertFileExists($this->dir . 'notes-2020-01-01.txt', 'not written by the module');
        self::assertDirectoryExists($this->dir . 'archive');
    }

    public function testPruneOfAMissingDirectoryDoesNothing(): void
    {
        self::assertSame(0, (new LogFileWriter($this->dir . 'missing'))->prune(self::NOW));
    }

    public function testStartingANewDailyFileRemovesExpiredOnes(): void
    {
        mkdir($this->dir, 0777, true);
        file_put_contents($this->dir . 'api-return-log-2020-01-01.txt', 'x');
        $writer = new LogFileWriter($this->dir);
        $today = 'api-return-log-' . date('Y-m-d') . '.txt';

        $writer->append($today, "entry\n");

        self::assertFileDoesNotExist($this->dir . 'api-return-log-2020-01-01.txt');
        self::assertSame("entry\n", file_get_contents($this->dir . $today));
    }
}
