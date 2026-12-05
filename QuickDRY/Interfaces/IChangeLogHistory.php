<?php
declare(strict_types=1);

namespace QuickDRY\Interfaces;

use QuickDRY\Connectors\SQL_Base;

/**
 * The history of one record. Applications implement this as models\ChangeLogHistory,
 * which is what $record->history returns.
 */
interface IChangeLogHistory
{
    /**
     * The recorded changes, in the order the application wants them shown. The rows are
     * whatever class the application stores its change log in. A plain public property
     * satisfies this. Interface properties can't have a default value, so don't add one.
     */
    public ?array $changes {
        get;
        set;
    }

    /**
     * @param SQL_Base $object
     * @return IChangeLogHistory|null
     */
    public static function GetHistory(SQL_Base $object): ?IChangeLogHistory;
}
