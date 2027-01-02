<?php

namespace App\Services\Agent;

final class AgentExecutionDeadline
{
    private \Closure $clock;

    private function __construct(
        private readonly float $runDeadlineAt,
        private readonly float $toolDeadlineAt,
        ?callable $clock = null
    ) {
        $this->clock = $clock === null
            ? static fn (): float => hrtime(true) / 1_000_000_000
            : \Closure::fromCallable($clock);
    }

    public static function forRun(
        float $runDeadlineAt,
        ?callable $clock = null
    ): self {
        return new self($runDeadlineAt, $runDeadlineAt, $clock);
    }

    public static function forTool(
        float $runDeadlineAt,
        int $toolLimitSeconds,
        ?callable $clock = null
    ): self {
        $clock ??= static fn (): float => hrtime(true) / 1_000_000_000;
        $now = $clock();

        return new self(
            $runDeadlineAt,
            min($runDeadlineAt, $now + $toolLimitSeconds),
            $clock
        );
    }

    public function deadlineAt(): float
    {
        return min($this->runDeadlineAt, $this->toolDeadlineAt);
    }

    public function remainingSeconds(): float
    {
        return max(0.0, $this->deadlineAt() - ($this->clock)());
    }

    public function remainingMilliseconds(): int
    {
        return (int) floor($this->remainingSeconds() * 1000);
    }

    public function isExceeded(): bool
    {
        return $this->remainingSeconds() <= 0.0;
    }

    public function assertActive(): void
    {
        if ($this->isExceeded()) {
            throw new AgentToolException(AgentToolException::TOOL_TIMEOUT);
        }
    }
}
