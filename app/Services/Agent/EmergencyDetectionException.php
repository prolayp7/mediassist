<?php

namespace App\Services\Agent;

use RuntimeException;

class EmergencyDetectionException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Emergency detection could not complete.');
    }
}
