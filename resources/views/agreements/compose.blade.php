@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-5xl">
    <div id="compose-agreement" data-page="{{ json_encode($page, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript to prepare an agreement.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/compose.tsx'])
@endpush
