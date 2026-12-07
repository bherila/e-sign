{{--
    "Send me a code" from a refused invitation link, and the code box that follows.

    Rendered identically for every token the button was pressed on — unknown, spent, revoked,
    expired — because whether a code actually went out is decided later, on the queue
    (App\Domain\Signing\Sessions\SpentLinkReverification). The wording is conditional and
    means it: "if this link can still be used".

    Like the compatibility resolver's page (signing/legacy.blade.php), it names nothing: no
    agreement title, no sender, no recipient, no address. The caller has shown no live
    credential for any of them.
--}}
@extends('layouts.signing')

@section('content')
  <h1 class="text-2xl font-semibold tracking-tight">Check your email</h1>

  <p class="mt-6 text-sm">
    To carry on in this browser, enter the code we email to the address the link was sent to.
    The code works only here, in the browser that asked for it, and only for a few minutes.
  </p>

  @if ($notice)
    <p class="mt-6 rounded-md border border-black/10 p-3 text-sm dark:border-white/15">{{ $notice }}</p>
  @endif

  @if ($error)
    <p class="text-destructive mt-6 rounded-md border border-destructive/40 p-3 text-sm" role="alert">{{ $error }}</p>
  @endif

  @error('code')
    <p class="text-destructive mt-6 rounded-md border border-destructive/40 p-3 text-sm" role="alert">{{ $message }}</p>
  @enderror

  <form method="POST" action="{{ $verifyUrl }}" class="mt-8 space-y-4">
    @csrf
    <div class="space-y-2">
      <label for="code" class="block text-sm font-medium">
        Enter the {{ $otpLength }}-digit code
      </label>
      <input
        id="code"
        name="code"
        type="text"
        inputmode="numeric"
        autocomplete="one-time-code"
        maxlength="{{ $otpLength }}"
        required
        autofocus
        class="block w-full min-h-11 rounded-md border border-black/20 bg-transparent px-3 text-lg tracking-[0.4em] dark:border-white/20"
      >
    </div>
    <button
      type="submit"
      class="inline-flex min-h-11 w-full items-center justify-center rounded-md bg-foreground px-4 text-base font-medium text-background sm:w-auto sm:px-8"
    >Continue</button>
  </form>

  <form method="POST" action="{{ $requestUrl }}" class="mt-8 space-y-4">
    @csrf
    <p class="text-sm text-muted-foreground">
      No code after a minute or two? Check your spam folder, or ask for another. If nothing
      arrives, ask whoever sent the agreement to send you a new link. Nothing has been signed.
    </p>
    <button
      type="submit"
      class="inline-flex min-h-11 w-full items-center justify-center rounded-md border border-black/20 px-4 text-base font-medium sm:w-auto sm:px-8 dark:border-white/20"
    >Send another code</button>
  </form>
@endsection
