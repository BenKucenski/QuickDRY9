<?php
declare(strict_types=1);

namespace QuickDRY\Connectors;

use JetBrains\PhpStorm\NoReturn;

/**
 * Keeps connection credentials out of error output.
 *
 * ErrorHandler reports include the backtrace with its objects, and are dumped
 * to the screen when CONST_OUTPUT_ERRORS is on. A connection class using this
 * must implement JsonSerializable, so ErrorHandler reads jsonSerialize()
 * instead of dumping every property, and should mark its credential
 * parameters #[\SensitiveParameter].
 */
trait ConnectionFailureTrait
{
    /** Only what is safe to show: no host, user, password or database handles */
    public function jsonSerialize(): array
    {
        return ['__class' => static::class, 'current_db' => $this->current_db];
    }

    /**
     * Report a failed connection and stop.
     *
     * Database drivers name the host and user in their messages, so $detail
     * goes only to PHP's error log. The error report gets the code.
     */
    #[NoReturn]
    private function ConnectFailed(string $driver, int|string $code, string $detail, string $db_base): void
    {
        error_log('QuickDRY: ' . $driver . ' connection to database "' . $db_base . '" failed (' . $code . '): ' . $detail);

        Exception('Could not connect to the database', ['driver' => $driver, 'error_code' => $code]);
    }
}
