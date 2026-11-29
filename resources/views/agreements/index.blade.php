@extends('layouts.app')

@section('content')
  <div class="mx-auto w-full max-w-5xl">
    <div id="agreements" data-page="{{ json_encode($page, JSON_THROW_ON_ERROR) }}"></div>
    <noscript>This page needs JavaScript to list agreements.</noscript>
  </div>
@endsection

@push('scripts')
  @vite(['resources/js/agreements.tsx'])
@endpush
