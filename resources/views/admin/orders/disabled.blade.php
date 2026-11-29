@extends('admin.layouts.admin')

@section('title', 'Commandes')

@section('content')
    {{-- « Commandes » is off (Configuration → Hôtel, client request 2026-11-29): said plainly, since a
         waitress lands here when she logs in. --}}
    <div class="admin-page-header">
        <div>
            <h1><i class="far fa-concierge-bell text-primary me-2"></i>Commandes</h1>
        </div>
    </div>

    <div class="admin-card orders-off">
        <i class="far fa-concierge-bell orders-off__icon" aria-hidden="true"></i>
        <h2 class="orders-off__title">La prise de commandes n'est pas activée pour cet hôtel</h2>
        @can('settings.manage')
            <p class="text-muted">Pour que les serveurs et serveuses prennent les commandes des clients du restaurant et du bar, activez « Prise de commandes au restaurant et au bar » dans la configuration de l'hôtel (la restauration ou le bar doit être proposé).</p>
            <a href="{{ route('admin.hotel.edit') }}#services" class="btn btn-primary"><i class="far fa-cog"></i> Configuration → Hôtel</a>
        @else
            <p class="text-muted mb-0">Les ventes du restaurant et du bar se font depuis la réception. Si vous pensez que c'est une erreur, adressez-vous au gérant.</p>
        @endcan
    </div>
@endsection
