<?php

namespace App\Exceptions;

use DomainException;

class IdempotencyConflictException extends DomainException
{
}