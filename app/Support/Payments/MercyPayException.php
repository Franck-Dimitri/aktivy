<?php

namespace App\Support\Payments;

use RuntimeException;

/** Refus ou panne de l'API Mercy Pay. Le code est celui de leur documentation (ex. validation_failed). */
class MercyPayException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly ?int $status = null, public readonly ?string $requestId = null)
    {
        parent::__construct("Mercy Pay : {$errorCode}".($status ? " ({$status})" : '').($requestId ? " {$requestId}" : ''));
    }
}
