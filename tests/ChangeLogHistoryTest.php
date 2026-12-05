<?php
declare(strict_types=1);

namespace QuickDRY\Tests;

use models\ChangeLogHistory;
use PHPUnit\Framework\TestCase;
use QuickDRY\Connectors\SQL_Base;
use QuickDRY\Interfaces\IChangeLogHistory;

/**
 * $record->history goes through IChangeLogHistory, which once failed to compile.
 * The skeleton's model stands in for the application's models\ChangeLogHistory.
 */
final class ChangeLogHistoryTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/skeleton/models/ChangeLogHistory.php';
    }

    public function testInterfaceCompiles(): void
    {
        $this->assertTrue(interface_exists(IChangeLogHistory::class));
    }

    public function testAPlainPropertySatisfiesTheInterface(): void
    {
        $history = new class implements IChangeLogHistory {
            public ?array $changes = null;

            public static function GetHistory(SQL_Base $object): ?IChangeLogHistory
            {
                return new self();
            }
        };

        $this->assertNull($history->changes);
        $history->changes = ['row'];
        $this->assertSame(['row'], $history->changes);
    }

    public function testRecordHistoryReturnsTheApplicationsHistoryOnce(): void
    {
        $record = new class extends SQL_Base {
            public static array $prop_definitions = []; // generated models declare their columns here
        };

        $history = $record->history;

        $this->assertInstanceOf(ChangeLogHistory::class, $history);
        $this->assertInstanceOf(IChangeLogHistory::class, $history);
        $this->assertSame($history, $record->History());
        $this->assertNull($history->changes);
    }
}
