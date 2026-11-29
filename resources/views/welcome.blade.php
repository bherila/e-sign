@extends('layouts.app')

@section('content')
  {{-- The deployment's name (APP_NAME) is an attribute, never compiled into the bundle. --}}
  <div id="home" data-app-name="{{ config('app.name') }}"></div>
@endsection

@push('scripts')
  @vite(['resources/js/home.tsx'])
@endpush
