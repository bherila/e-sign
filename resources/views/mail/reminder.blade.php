{{-- Reminder. Same single link as the invitation; see App\Mail\ReminderMail. --}}
<x-mail::message :branding="$branding ?? null">
# {{ $context->recipientName }},

**{{ $context->agreementTitle }}** is still waiting for your {{ $context->asksForApproval() ? 'approval' : 'signature' }}. {{ $context->senderName }} sent it to you earlier.

<x-mail::button :url="$context->actionUrl">
{{ $context->asksForApproval() ? 'Review and approve' : 'Review and sign' }}
</x-mail::button>

@if ($context->expiresAt)
This link stops working on {{ $context->expiresAt->timezone(config('app.timezone'))->format('j M Y, H:i T') }}.
@endif

If you have decided not to {{ $context->asksForApproval() ? 'approve' : 'sign' }}, you can say so on the same page. Declining is a normal outcome and it tells {{ $context->senderName }} where things stand.

Thanks,<br>
{{ $branding['name'] ?? $brand }}
</x-mail::message>
