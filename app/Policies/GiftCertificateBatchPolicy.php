<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GiftCertificateBatch;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Certificates\CertificateFeatures;

/** Batches of certificates (GC-06): read with the section; started and resumed by the service with `create`. */
class GiftCertificateBatchPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return app(CertificateFeatures::class)->sectionVisible() && $this->allows($user, 'gift_certificates.view');
    }

    public function view(User $user, GiftCertificateBatch $batch): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, GiftCertificateBatch $batch): bool
    {
        return false;
    }

    public function delete(User $user, GiftCertificateBatch $batch): bool
    {
        return false;
    }
}
