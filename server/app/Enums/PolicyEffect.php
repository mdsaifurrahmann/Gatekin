<?php

namespace App\Enums;

enum PolicyEffect: string
{
    case Allow = 'allow';
    case Deny = 'deny';
    /** Allowed, and runnable with admin rights through `gatekin elevate` until it expires. */
    case Elevate = 'elevate';
}
