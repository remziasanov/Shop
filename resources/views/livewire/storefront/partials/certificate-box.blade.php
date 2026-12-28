{{-- GC-10: «Подарочный сертификат» in the payment block. The typed code is never bound to the component state. --}}
<div class="space-y-2 border-t border-line pt-3" data-certificate-box>
    <p class="text-sm font-medium">{{ __('certificates.checkout.title') }}</p>
    @if ($certificate['applied'] !== null)
        <div class="flex flex-wrap items-start justify-between gap-2 text-sm">
            <p class="min-w-0 flex-1" data-certificate-applied data-announce-change="{{ __('a11y.announce.certificate') }}">
                @if ($certificate['applied']['error'] !== null)
                    <span class="text-danger">{{ __('certificates.checkout.unusable', ['code' => $certificate['applied']['tail'], 'reason' => $certificate['applied']['error']]) }}</span>
                @else
                    {{ __($certificate['applied']['expires'] === null ? 'certificates.checkout.applied_no_expiry' : 'certificates.checkout.applied', [
                        'code' => $certificate['applied']['tail'],
                        'balance' => $certificate['applied']['balance'],
                        'date' => (string) $certificate['applied']['expires'],
                    ]) }}
                    <span class="block text-ink-mid">{{ __('certificates.checkout.will_be', ['amount' => $certificate['applied']['amount'], 'left' => $certificate['applied']['left']]) }}</span>
                @endif
            </p>
            <button type="button" wire:click="removeCertificate" class="min-h-11 rounded-btn border border-line-strong px-3 text-sm hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-certificate-remove data-focus-after="[data-certificate-remove]">{{ __('certificates.checkout.remove') }}</button>
        </div>
    @else
        @foreach ($certificate['own'] as $own)
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm" data-certificate-own>
                <span>{{ __('certificates.checkout.own', ['code' => $own['tail'], 'balance' => $own['balance']]) }}</span>
                <button type="button" wire:click="applyOwnCertificate({{ $own['id'] }})" class="min-h-11 rounded-btn border border-line-strong px-3 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('certificates.checkout.apply') }}</button>
            </div>
        @endforeach
        <div class="flex gap-2" x-data="{ code: '' }">
            <label class="sr-only" for="co-certificate">{{ __('certificates.checkout.label') }}</label>
            <input id="co-certificate" type="text" x-model="code" x-on:keydown.enter.prevent="$wire.applyCertificate(code); code = ''" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text"
                   placeholder="{{ __('certificates.checkout.label') }}" class="min-h-11 min-w-0 flex-1 rounded-btn border border-line-strong px-3 py-2 uppercase focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-focus-fallback>
            <button type="button" x-on:click="$wire.applyCertificate(code); code = ''" wire:loading.attr="disabled" wire:target="applyCertificate" class="min-h-11 flex-none rounded-btn border border-line-strong px-4 text-sm font-medium hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-60" data-certificate-apply>{{ __('certificates.checkout.apply') }}</button>
        </div>
    @endif
    @error('certificate')
        <p class="text-sm text-danger" role="alert" data-certificate-error>{{ $message }}</p>
    @enderror
</div>
