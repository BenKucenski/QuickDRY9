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
     * The error report says which server and database failed. Where they come
     * from constants, ErrorHandler shows the constant names (e.g. [MYSQLB_HOST]).
     * Database drivers name the user in their messages, so $detail goes only to
     * PHP's error log.
     */
    #[NoReturn]
    private function ConnectFailed(string $driver, int|string $code, string $detail, string $db_base): void
    {
        error_log('QuickDRY: ' . $driver . ' connection to database "' . $db_base . '" failed (' . $code . '): ' . $detail);

        Exception('Could not connect to the database', [
            'driver'     => $driver,
            'error_code' => $code,
            'host'       => $this->DB_HOST,
            // not ??: strongType's __get() throws for a property MSSQL doesn't have
            'port'       => property_exists($this, 'DB_PORT') ? $this->DB_PORT : null,
            // MySQL connects without a database first, so there may not be one yet
            'database'   => $db_base === '' ? '(none selected)' : $db_base,
        ]);
    }
}
