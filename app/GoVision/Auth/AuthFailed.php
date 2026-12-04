<?php

namespace App\GoVision\Auth;

final class AuthFailed extends \RuntimeException
{
    // invalid | forbidden | unavailable
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
