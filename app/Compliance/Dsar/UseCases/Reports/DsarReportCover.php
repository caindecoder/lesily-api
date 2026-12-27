<?php

namespace App\Compliance\Dsar\UseCases\Reports;

use Carbon\CarbonImmutable;

class DsarReportCover
{
    public function __construct(
        public readonly string $subjectName,
        public readonly string $subjectEmail,
        public readonly string $companyName,
        public readonly string $reference,
        public readonly CarbonImmutable $requestedAt,
        public readonly CarbonImmutable $generatedAt,
    ) {}
}
