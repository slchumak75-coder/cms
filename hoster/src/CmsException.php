<?php
declare(strict_types=1);

final class CmsException extends RuntimeException
{
    private int $status;
    private array $details;

    public function __construct(string $message, int $status = 400, array $details = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->details = $details;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function details(): array
    {
        return $this->details;
    }
}
