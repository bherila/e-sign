{{-- To a person who may approve or decline an agent's send request. See App\Mail\SendRequestMail. --}}
<x-mail::message :branding="$branding ?? null">
# {{ $context->recipientName }},

{{ $context->actorName }} asked to send **{{ $context->agreementTitle }}** for signature.

Nothing has been sent. Review exactly what would go out, and to whom, then approve or decline the request on the agreement's page.

<x-mail::button :url="$context->actionUrl">
Review the request
</x-mail::button>

@if ($context->expiresAt)
The request lapses on {{ $context->expiresAt->timezone(config('app.timezone'))->format('j M Y, H:i T') }} if nobody decides it. Any change to the draft before then also cancels it, so what is approved is exactly what was asked.
@endif

Thanks,<br>
{{ $branding['name'] ?? $brand }}
</x-mail::message>
