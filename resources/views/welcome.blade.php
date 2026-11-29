@extends('layouts.app')

@section('content')
  {{--
    Server-rendered: nothing here is interactive. A recipient never lands on this page (their
    invitation link goes straight to the signing flow), so it speaks to the people who prepare
    and send agreements.
  --}}
  <div class="mx-auto w-full max-w-3xl py-10">
    <h1 class="text-4xl font-semibold tracking-tight">{{ config('app.name') }}</h1>
    <p class="text-muted-foreground mt-4 max-w-2xl text-lg">
      Prepare agreements, send them for electronic signature, and keep the signed PDF, sealed
      with this service's certificate, together with the evidence of how each person agreed.
    </p>
    <p class="mt-8">
      <a href="{{ route('login') }}" class="inline-flex min-h-11 items-center rounded-md bg-primary px-5 text-sm font-medium text-primary-foreground">
        Sign in
      </a>
    </p>
    <p class="text-muted-foreground mt-8 max-w-2xl text-sm">
      Were you sent something to sign? Open the link in your invitation email. You do not need
      an account to sign.
    </p>
  </div>
@endsection
