<?php
declare(strict_types=1);

namespace Maestr\Checkout;

final class MaestrException extends \RuntimeException
{
    public readonly bool $retryable;

    public function __construct(public readonly string $reason, public readonly ?int $status = null)
    {
        parent::__construct('Maestr ' . $reason);
        $this->retryable = $reason === 'network' || in_array($status, [408, 429], true) || $status >= 500;
    }
}
