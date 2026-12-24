{{-- «Вопросы и ответы» block (PB-11, PB-12): works without JavaScript; $items answers are sanitized HTML (NF-10). --}}
<section class="mb-8 max-w-3xl">
    <h2 class="mb-3 text-xl font-bold md:text-2xl">{{ $title }}</h2>
    <div class="divide-y divide-line rounded-card border border-line">
        @foreach ($items as $item)
            <details class="group px-4" @if ($openFirst && $loop->first) open @endif>
                <summary class="flex min-h-11 cursor-pointer items-center justify-between gap-3 py-2 font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                    <span class="min-w-0 break-words">{{ $item['question'] }}</span>
                    <span class="flex-none text-muted transition-transform group-open:rotate-45" aria-hidden="true">+</span>
                </summary>
                <x-storefront.prose class="pb-4">{!! $item['answer'] !!}</x-storefront.prose>
            </details>
        @endforeach
    </div>
</section>
