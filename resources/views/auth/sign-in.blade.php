@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-md">
    <h1 class="text-2xl font-semibold tracking-tight mb-6">Sign in to {{ config('app.name') }}</h1>

    @if ($mode === 'sso')
      {{-- A normal navigation link is usable before any JavaScript has loaded. --}}
      <div class="rounded-xl border bg-card text-card-foreground shadow-sm">
        <div class="p-6 pb-0">
          <h2 class="font-semibold">Continue with your organization account</h2>
          <p class="mt-2 text-sm text-muted-foreground">Authentication happens at your identity provider. This application never sees your password.</p>
        </div>
        <div class="space-y-4 p-6">
          @if (session('status'))
            <p role="status" class="rounded-lg border p-4 text-sm">{{ session('status') }}</p>
          @endif
          @if ($message = $errors->first('email') ?: $errors->first('password'))
            <div role="alert" class="rounded-lg border border-destructive p-4 text-sm text-destructive">
              <p class="font-medium">Could not sign you in</p>
              <p>{{ $message }}</p>
            </div>
          @endif
          <a href="{{ $ssoUrl }}" class="inline-flex min-h-11 w-full items-center justify-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">Sign in with single sign-on</a>
        </div>
      </div>
    @else
      <div
        id="sign-in"
        data-mode="{{ $mode }}"
        data-sso-url="{{ $ssoUrl }}"
        data-login-url="{{ $loginUrl }}"
        data-csrf-token="{{ csrf_token() }}"
        data-email="{{ old('email') }}"
        data-error="{{ $errors->first('email') ?: $errors->first('password') }}"
        data-status="{{ session('status') }}"
      ></div>
    @endif
  </div>
@endsection

@push('scripts')
  @if ($mode !== 'sso')
    @vite(['resources/js/sign-in.tsx'])
  @endif
@endpush
