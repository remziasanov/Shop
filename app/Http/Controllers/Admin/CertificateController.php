<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\CertificateException;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Models\GiftCertificate;
use App\Models\User;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Certificates\CertificateGrants;
use App\Services\Certificates\CertificatePdf;
use App\Services\Certificates\CertificateService;
use App\Services\Users\PermissionService;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages of certificates that show a code (GC-05, GC-28, GC-30, GC-32). They are plain server pages on purpose:
 * a code never sits in the state of a Livewire component or in an address. Nothing is cached.
 */
final class CertificateController
{
    private const NO_STORE = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly CertificateService $certificates,
        private readonly CertificateFeatures $features,
        private readonly CertificateGrants $grants,
        private readonly PermissionService $permissions,
    ) {}

    /** The code on the screen: after the issue (once) or «Показать код». */
    public function code(Request $request, int $certificate, CertificateCode $codes): Response|RedirectResponse
    {
        [$user, $model] = $this->certificate($request, $certificate);
        $grant = $this->grants->pull($model->id, CertificateGrants::SCREEN, $user->id);

        if ($grant === null) {
            return redirect(GiftCertificateResource::getUrl('view', ['record' => $model]));
        }

        $code = $this->certificates->reveal($user, $model, $grant['issued'] ? 'issued' : 'screen', $grant['issued']);

        // GC-05: whoever issued it may also download the file of this one once, without the reveal right.
        if ($grant['issued']) {
            $this->grants->put($model->id, CertificateGrants::PDF, $user->id, true);
        }

        return response()->view('admin.certificates.code', [
            'certificate' => $model,
            'code' => $codes->format($code),
            'issued' => $grant['issued'],
            'pdf' => $grant['issued'] || $this->permissions->allows($user, 'gift_certificates.reveal'),
            'send' => $this->features->enabled() && filled($model->recipient_email) && $model->sent_at === null
                && ($grant['issued'] || $this->permissions->allows($user, 'gift_certificates.reveal')),
            'back' => GiftCertificateResource::getUrl('view', ['record' => $model]),
        ], 200, self::NO_STORE);
    }

    /** GC-31: «Отправить» on the page that showed the code. */
    public function send(Request $request, int $certificate): RedirectResponse
    {
        [$user, $model] = $this->certificate($request, $certificate);
        $grant = $this->grants->pull($model->id, CertificateGrants::SEND, $user->id);

        try {
            $this->certificates->send($user, $model, $grant !== null && $grant['issued']);
        } catch (CertificateException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return redirect(GiftCertificateResource::getUrl('view', ['record' => $model]));
        } catch (AuthorizationException) {
            abort(403);
        }

        Notification::make()->success()->title(__('certificates.sending.queued'))->send();

        return redirect(GiftCertificateResource::getUrl('view', ['record' => $model]));
    }

    public function pdf(Request $request, int $certificate, CertificatePdf $pdf): Response
    {
        [$user, $model] = $this->certificate($request, $certificate);
        $grant = $this->grants->pull($model->id, CertificateGrants::PDF, $user->id);
        $issued = $grant !== null && $grant['issued'];

        abort_unless($issued || $this->permissions->allows($user, 'gift_certificates.reveal'), 403);

        $code = $this->certificates->reveal($user, $model, 'pdf', $issued);
        $name = 'certificate-'.$model->id.'.pdf';

        return response($pdf->render([['certificate' => $model, 'code' => $code]]), 200, self::NO_STORE + [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** GC-28: «Найти по коду». */
    public function findForm(Request $request): Response
    {
        $this->finder($request);

        return response()->view('admin.certificates.find', ['error' => null], 200, self::NO_STORE);
    }

    public function find(Request $request): Response|RedirectResponse
    {
        $user = $this->finder($request);
        $input = $request->input('certificate_code');

        try {
            $model = $this->certificates->findForStaff($user, is_string($input) ? $input : null, (string) $request->ip());
        } catch (CertificateException $e) {
            // Not a redirect: the typed code must not be flashed into the session.
            return response()->view('admin.certificates.find', ['error' => $e->getMessage()], 422, self::NO_STORE);
        }

        return redirect(GiftCertificateResource::getUrl('view', ['record' => $model]));
    }

    private function finder(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->features->sectionVisible(), 404);
        abort_unless($this->permissions->allows($user, 'gift_certificates.view')
            && $this->permissions->allowsAny($user, 'gift_certificates.redeem', 'gift_certificates.reveal'), 403);

        return $user;
    }

    /**
     * @return array{0: User, 1: GiftCertificate}
     */
    private function certificate(Request $request, int $id): array
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->features->sectionVisible(), 404);

        $model = GiftCertificate::query()->listed()->findOrFail($id);
        Gate::forUser($user)->authorize('view', $model);

        return [$user, $model];
    }
}
