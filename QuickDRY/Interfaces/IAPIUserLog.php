<?php
declare(strict_types=1);

namespace QuickDRY\Interfaces;

/**
 *
 */
interface IAPIUserLog
{
    public ?string $client_id {
        get;
        set;
    }
    public ?string $created_at {
        get;
        set;
    }
    public ?string $remote_addr {
        get;
        set;
    }
    public ?int $is_success {
        get;
        set;
    }

    public string|null $host {
        get;
        set;
    }


    /**
     * @return void
     */
    public function Save(): void;
}