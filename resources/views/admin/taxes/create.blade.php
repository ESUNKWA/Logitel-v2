@extends('admin.layouts.admin')

@section('title', 'Nouvelle taxe')

@section('content')
    <div class="admin-page-header">
        <h1>Nouvelle taxe</h1>
    </div>

    <div class="admin-card">
        <form method="POST" action="{{ route('admin.taxes.store') }}" data-tax-form>
            @include('admin.taxes._form')
        </form>
    </div>
@endsection
