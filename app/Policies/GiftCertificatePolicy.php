<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GiftCertificate;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Certificates\CertificateFeatures;

/**
 * NF-149, D-355: the section needs `gift_certificates.view` and exists only while the switch is on or a certificate
 * was ever issued; each action has its own right. Certificates are never deleted.
 */
class GiftCertificatePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return app(CertificateFeatures::class)->sectionVisible() && $this->allows($user, 'gift_certificates.view');
    }

    public function view(User $user, GiftCertificate $certificate): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return app(CertificateFeatures::class)->enabled() && $this->viewAny($user) && $this->allows($user, 'gift_certificates.create');
    }

    public function update(User $user, GiftCertificate $certificate): bool
    {
        return $this->viewAny($user) && $this->allows($user, 'gift_certificates.update');
    }

    public function adjust(User $user, GiftCertificate $certificate): bool
    {
        return $this->viewAny($user) && $this->allows($user, 'gift_certificates.adjust');
    }

    public function reveal(User $user, GiftCertificate $certificate): bool
    {
        return $this->viewAny($user) && $this->allows($user, 'gift_certificates.reveal');
    }

    public function delete(User $user, GiftCertificate $certificate): bool
    {
        return false;
    }
}
