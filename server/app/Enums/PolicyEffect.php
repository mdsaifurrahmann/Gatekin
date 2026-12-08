<?php

namespace App\Enums;

enum PolicyEffect: string
{
    case Allow = 'allow';
    case Deny = 'deny';
}
