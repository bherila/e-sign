@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-5xl">
    <div id="contract" data-contract="{{ json_encode($payload, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript to show the contract.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/contract.tsx'])
@endpush
