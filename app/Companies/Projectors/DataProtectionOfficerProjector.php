<?php

namespace App\Companies\Projectors;

use Illuminate\Support\Facades\Crypt;
use App\Companies\Entities\CompanyDataProtectionOfficer;
use App\Companies\Events\CompanyDataProtectionOfficerSet;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;
use App\Companies\Events\CompanyDataProtectionOfficerRemoved;

/**
 * Mirrors the DPO events into `company_data_protection_officers` (ERD-1-02) — the
 * table's only writer.
 */
class DataProtectionOfficerProjector extends Projector
{
    public function onCompanyDataProtectionOfficerSet(CompanyDataProtectionOfficerSet $companyDataProtectionOfficerSet): void
    {
        // The event holds ciphertext; the decrypted values are saved through the model so its
        // encrypted casts apply — a query update skips them.
        CompanyDataProtectionOfficer::query()
            ->firstOrNew(['company_id' => $companyDataProtectionOfficerSet->aggregateRootUuid()])
            ->fill([
                'name' => Crypt::decryptString($companyDataProtectionOfficerSet->encryptedName),
                'email' => Crypt::decryptString($companyDataProtectionOfficerSet->encryptedEmail),
                'phone' => $companyDataProtectionOfficerSet->encryptedPhone === null ? null : Crypt::decryptString($companyDataProtectionOfficerSet->encryptedPhone),
            ])
            ->save();
    }

    public function onCompanyDataProtectionOfficerRemoved(CompanyDataProtectionOfficerRemoved $companyDataProtectionOfficerRemoved): void
    {
        CompanyDataProtectionOfficer::query()->where('company_id', $companyDataProtectionOfficerRemoved->aggregateRootUuid())->delete();
    }
}
