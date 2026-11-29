@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-4xl">
    <h1 class="text-2xl font-semibold tracking-tight mb-2">Your workspaces</h1>
    <p class="text-muted-foreground mb-6">
      Open a workspace to work in it. Roles are granted by a workspace owner or administrator.
    </p>

    @if (session('status'))
      <p role="status" class="mb-6 rounded border px-4 py-3 text-sm">{{ session('status') }}</p>
    @endif

    <div id="workspaces" data-workspaces="{{ json_encode($workspaces, JSON_THROW_ON_ERROR) }}"></div>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/dashboard.tsx'])
@endpush
