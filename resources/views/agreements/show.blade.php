@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-5xl">
    <div id="agreement" data-agreement="{{ json_encode($payload, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript to show the agreement.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/agreement.tsx'])
@endpush
