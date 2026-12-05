@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-3xl">
    <div id="contract-import" data-page="{{ json_encode($page, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript to import a document.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/contract-import.tsx'])
@endpush
