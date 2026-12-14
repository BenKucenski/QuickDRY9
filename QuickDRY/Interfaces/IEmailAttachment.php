<?php
declare(strict_types=1);

namespace QuickDRY\Interfaces;

/**
 *
 */
interface IEmailAttachment
{
    public ?string $FileName {
        get;
        set;
    }
    public ?string $FileLocation {
        get;
        set;
    }
}