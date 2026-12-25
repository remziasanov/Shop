<x-mail::message>
@if ($preheader !== null)
<div style="display:none;max-height:0;overflow:hidden;">{{ $preheader }}</div>

@endif
@if ($adLabel !== '')
{!! \App\Support\MarkdownEscaper::inline($adLabel) !!}

@endif
{!! $body !!}

@foreach ($marketing->products as $product)
@if ($product['image'] !== null)
![{!! \App\Support\MarkdownEscaper::inline($product['name']) !!}]({!! $product['image'] !!})

@endif
[{!! \App\Support\MarkdownEscaper::inline($product['name']) !!}]({!! $product['url'] !!}) — {!! \App\Support\MarkdownEscaper::inline($product['price']) !!}

@endforeach
@if ($marketing->note !== null)
{!! \App\Support\MarkdownEscaper::inline($marketing->note) !!}

@endif
@if ($outro !== null)
{!! $outro !!}

@endif
@if ($marketing->buttonText !== null && $marketing->buttonUrl !== null)
<x-mail::button :url="$marketing->buttonUrl">
{{ $marketing->buttonText }}
</x-mail::button>

@endif
---

{!! \App\Support\MarkdownEscaper::inline(__('marketing_mail.footer', ['shop' => $shop])) !!}

@if ($seller !== '')
{!! \App\Support\MarkdownEscaper::escape($seller) !!}

@endif
[{{ __('marketing_mail.unsubscribe') }}]({!! $unsubscribe !!})
</x-mail::message>
