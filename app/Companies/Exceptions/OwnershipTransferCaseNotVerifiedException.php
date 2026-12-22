<?php

namespace App\Companies\Exceptions;

use Exception;
use App\Companies\Enums\OwnershipTransferCaseStatus;

/**
 * Only a verified ownership-transfer case may be executed (UC-1-093 error
 * flow 3a; the case's current state named).
 */
class OwnershipTransferCaseNotVerifiedException extends Exception
{
    public function __construct(OwnershipTransferCaseStatus $ownershipTransferCaseStatus)
    {
        parent::__construct('Only a verified ownership-transfer case can be executed; this case is '.$ownershipTransferCaseStatus->value.'.');
    }
}
