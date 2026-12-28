<?php

namespace App\Compliance\Dsar\UseCases\Export;

use App\Compliance\Dsar\Exceptions\DsarExportArchiveFailedException;

interface DsarExportArchiveInterface
{
    /**
     * The export as ZIP bytes — one data.json holding every section beside report.pdf.
     *
     * @param  array<string, mixed>  $sections
     *
     * @throws DsarExportArchiveFailedException when the ZIP cannot be built
     */
    public function build(array $sections, string $reportPdf): string;
}
