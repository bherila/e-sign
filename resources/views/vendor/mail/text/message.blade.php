{{-- The plain-text alternative of resources/views/vendor/mail/html/message.blade.php. --}}
@props(['branding' => null])
@php
  $brandName = is_array($branding) ? (string) ($branding['name'] ?? config('app.name')) : (string) config('app.name');
  $productName = is_array($branding) ? (string) ($branding['productName'] ?? config('app.name')) : (string) config('app.name');
  $supportText = is_array($branding) ? ($branding['supportText'] ?? null) : null;
@endphp
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="config('app.url')">
            {{ $brandName }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            @if ($supportText)
{{ $supportText }}

            @endif
            {{ $brandName !== $productName ? 'Sent by '.$productName.' on behalf of '.$brandName.'.' : 'Sent by '.$productName.'.' }}
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
