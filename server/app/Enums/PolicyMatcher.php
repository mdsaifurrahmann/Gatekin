<?php

namespace App\Enums;

enum PolicyMatcher: string
{
    case Sha256 = 'sha256';
    case Publisher = 'publisher';
    case Path = 'path';
}
