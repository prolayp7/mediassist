<?php

namespace App\Services\Agent;

final readonly class AgentContinuationState
{
    public function __construct(private mixed $opaquePayload)
    {
    }

    public function opaquePayload(): mixed
    {
        return $this->opaquePayload;
    }
}
