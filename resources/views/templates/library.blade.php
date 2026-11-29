@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-5xl">
    <div id="templates-page" data-kind="library" data-page="{{ json_encode($page, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/templates.tsx'])
@endpush
