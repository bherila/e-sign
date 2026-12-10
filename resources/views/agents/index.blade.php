@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-5xl">
    <h1 class="text-2xl font-semibold tracking-tight mb-2">Connected agents</h1>
    <p class="text-muted-foreground mb-8 max-w-3xl">
      Agents that can act in {{ $workspace->name }} through its MCP endpoint or its API: the
      connections people made with OAuth, and the service credentials that may reach the MCP
      endpoint. Disconnecting one ends its API access at once; a download link it was already
      given keeps working until it expires, up to 15 minutes after it was issued. Nothing it did is
      undone or deleted.
    </p>

    <div id="connected-agents" data-agents="{{ json_encode($payload, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript to disconnect agents.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/agents.tsx'])
@endpush
