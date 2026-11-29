@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-5xl">
    <h1 class="text-2xl font-semibold tracking-tight mb-2">Settings</h1>
    <p class="text-muted-foreground mb-8 max-w-3xl">
      How {{ $workspace->name }} presents itself to the people it sends agreements to. Changes apply
      to pages and messages from now on; agreements already sealed keep the report they were
      sealed with.
    </p>

    <div id="workspace-settings" data-settings="{{ json_encode($payload, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript to change settings.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/settings.tsx'])
@endpush
