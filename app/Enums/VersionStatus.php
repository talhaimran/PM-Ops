<?php

namespace App\Enums;

enum VersionStatus: string
{
    case Unreleased = 'unreleased';
    case Released = 'released';
    case Archived = 'archived';
}
