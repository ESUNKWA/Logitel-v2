@extends('admin.layouts.admin')

@section('title', 'Modifier la taxe')

@section('content')
    <div class="admin-page-header">
        <h1>Modifier la taxe « {{ $tax->name }} »</h1>
    </div>

    <div class="admin-card">
        <form method="POST" action="{{ route('admin.taxes.update', $tax) }}" data-tax-form>
            @method('PUT')
            @include('admin.taxes._form')
        </form>
    </div>
@endsection
