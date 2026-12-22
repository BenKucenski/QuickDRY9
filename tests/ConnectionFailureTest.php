<?php
declare(strict_types=1);

namespace QuickDRY\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A failed database connection must say which server and database failed,
 * without the user or password (or a hash of it). Visitors see only an error
 * code. Connecting stops the request, so it runs in a child process.
 * The credentials are deliberately not constants, so ErrorHandler's redaction
 * of constants can't be what hides them.
 */
final class ConnectionFailureTest extends TestCase
{
    private const string HOST = '127.0.0.1';
    private const string USER = 'quickdry_secret_user';
    private const string PASS = 'quickdry_secret_pass';
    private const string BASE = 'quickdry_secret_base';

    private string $dataFolder;

    protected function setUp(): void
    {
        $this->dataFolder = sys_get_temp_dir() . '/quickdry-test-' . bin2hex(random_bytes(6));
        mkdir($this->dataFolder);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dataFolder . '/{,logs/}*.*', GLOB_BRACE) ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dataFolder . '/logs');
        @rmdir($this->dataFolder);
    }

    public static function mysqlModes(): array
    {
        return [
            'production'                   => [false, ''],
            'errors on screen'             => [true, ''],
            'mysqli not throwing'          => [false, 'mysqli_report(MYSQLI_REPORT_OFF);'],
            'ssl'                          => [true, "define('MYSQL_SSL', true);"],
            'ssl, mysqli not throwing'     => [true, "define('MYSQL_SSL', true); mysqli_report(MYSQLI_REPORT_OFF);"],
        ];
    }

    #[DataProvider('mysqlModes')]
    public function testMySQL(bool $outputErrors, string $setup): void
    {
        if (!extension_loaded('mysqli')) {
            self::markTestSkipped('ext-mysqli is not loaded');
        }

        // Nothing listens on port 1
        $this->assertNothingLeaks($outputErrors, $setup, sprintf(
            'new \QuickDRY\Connectors\mysql\MySQL_Connection(%s, %s, %s, 1)->SetDatabase(%s);',
            var_export(self::HOST, true),
            var_export(self::USER, true),
            var_export(self::PASS, true),
            var_export(self::BASE, true),
        ));
    }

    public static function outputModes(): array
    {
        return ['production' => [false], 'errors on screen' => [true]];
    }

    #[DataProvider('outputModes')]
    public function testMSSQL(bool $outputErrors): void
    {
        if (!function_exists('sqlsrv_connect') || PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('ext-sqlsrv on Windows is required');
        }

        $this->assertNothingLeaks($outputErrors, '', sprintf(
            'new \QuickDRY\Connectors\mssql\MSSQL_Connection(%s, %s, %s)->SetDatabase(%s);',
            var_export(self::HOST . ',1', true),
            var_export(self::USER, true),
            var_export(self::PASS, true),
            var_export(self::BASE, true),
        ));

        // MSSQL connects straight to the database, so the report names it
        $logs = glob($this->dataFolder . '/logs/*.txt') ?: [];
        self::assertStringContainsString(self::BASE, (string)file_get_contents($logs[0]));
    }

    public function testReportNamesTheHostConstant(): void
    {
        if (!extension_loaded('mysqli')) {
            self::markTestSkipped('ext-mysqli is not loaded');
        }

        // With several databases, the constant name says which one failed
        [, $log] = $this->runFailure(false, "define('MYSQLB_HOST', '127.0.0.1');",
            'new \QuickDRY\Connectors\mysql\MySQL_Connection(MYSQLB_HOST, \'user\', \'pass\', 1);');

        self::assertStringContainsString('"host": "[MYSQLB_HOST]"', $log);
        self::assertStringContainsString('"port": 1', $log);
        self::assertStringContainsString('"database": "(none selected)"', $log);
    }

    private function assertNothingLeaks(bool $outputErrors, string $setup, string $body): void
    {
        [$output, $log] = $this->runFailure($outputErrors, $setup, $body);

        self::assertStringContainsString(self::HOST, $log);
        foreach ([self::USER, self::PASS, md5(self::PASS)] as $secret) {
            self::assertStringNotContainsString($secret, $output, 'shown on screen');
            self::assertStringNotContainsString($secret, $log, 'written to the error report');
        }
        if (!$outputErrors) {
            self::assertStringNotContainsString(self::HOST, $output);
            self::assertStringNotContainsString(self::BASE, $output);
        }
    }

    /**
     * @return array{0: string, 1: string} what was output, and the error report
     */
    private function runFailure(bool $outputErrors, string $setup, string $body): array
    {
        $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
        $folder = var_export($this->dataFolder, true);
        $output_errors = var_export($outputErrors, true);

        $file = $this->dataFolder . '/run.php';
        file_put_contents($file, <<<PHP
        <?php
        declare(strict_types=1);
        require {$bootstrap};
        define('DATA_FOLDER', {$folder});
        define('CONST_OUTPUT_ERRORS', {$output_errors});
        {$setup}
        {$body}
        echo 'NOT STOPPED';
        PHP);

        // error_log goes to a file, as it does on a web server, so it isn't part of the output
        $output = [];
        exec(escapeshellarg(PHP_BINARY)
            . ' -d display_errors=1 -d error_reporting=-1 -d zend.exception_ignore_args=0'
            . ' -d ' . escapeshellarg('error_log=' . $this->dataFolder . '/php_error.log')
            . ' ' . escapeshellarg($file) . ' 2>&1', $output);
        $output = implode("\n", $output);

        $logs = glob($this->dataFolder . '/logs/*.txt') ?: [];
        self::assertCount(1, $logs, "expected one error log. Output:\n" . $output);
        $log = (string)file_get_contents($logs[0]);

        self::assertStringContainsString('Could not connect to the database', $log);
        self::assertStringContainsString($outputErrors ? 'Could not connect to the database' : 'An Error Occurred: ', $output);
        self::assertStringNotContainsString('NOT STOPPED', $output);

        return [$output, $log];
    }
}
