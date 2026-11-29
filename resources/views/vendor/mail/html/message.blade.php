{{--
  The HTML layout of every transactional message, overriding the framework's only to carry the
  brand: a workspace's logo (an inline part of this message, never a remote image) or its name
  in the header, and its support line in the footer. $branding is resolved by
  App\Mail\OutboundMailable; without it this is the deployment's product name.
--}}
@props(['branding' => null])
{{-- `name`, `productName` and `supportText` arrive Markdown-escaped (App\Mail\MailCopy); `headerName` is raw, for the header cell only. --}}
@php
  $brandName = is_array($branding) ? (string) ($branding['name'] ?? config('app.name')) : (string) config('app.name');
  $headerName = is_array($branding) ? (string) ($branding['headerName'] ?? config('app.name')) : (string) config('app.name');
  $productName = is_array($branding) ? (string) ($branding['productName'] ?? config('app.name')) : (string) config('app.name');
  $onBehalf = is_array($branding) && ($branding['isWorkspaceBrand'] ?? false) === true;
  $logoCid = is_array($branding) ? ($branding['logoCid'] ?? null) : null;
  $supportText = is_array($branding) ? ($branding['supportText'] ?? null) : null;
@endphp
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<tr>
<td class="header">
@if ($logoCid)
<img src="cid:{{ $logoCid }}" alt="{{ $headerName }}" style="max-height: 48px; max-width: 240px; border: 0;">
@else
<span style="display: inline-block;">{{ $headerName }}</span>
@endif
</td>
</tr>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
@if ($supportText)
{{ $supportText }}

@endif
@if ($onBehalf)
Sent by {{ $productName }} on behalf of {{ $brandName }}.
@else
Sent by {{ $productName }}.
@endif
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
