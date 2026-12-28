<?php

namespace App\Compliance\Dsar\Entities\Exceptions;

use Exception;

class DsarExportNotReadyException extends Exception
{
    public function __construct()
    {
        parent::__construct('This data export is not ready to download.');
    }
}
