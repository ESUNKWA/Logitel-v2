@extends('admin.layouts.admin')

@section('title', 'Commandes')

@section('content')
    {{-- « Commandes » is off (Configuration → Modules, the Prestataire — 2026-11-30): said plainly,
         since a waitress lands here when she logs in. --}}
    <div class="admin-page-header">
        <div>
            <h1><i class="far fa-concierge-bell text-primary me-2"></i>Commandes</h1>
        </div>
    </div>

    <div class="admin-card orders-off">
        <i class="far fa-concierge-bell orders-off__icon" aria-hidden="true"></i>
        <h2 class="orders-off__title">La prise de commandes n'est pas activée pour cet hôtel</h2>
        @can('modules.manage')
            <p class="text-muted">Pour que les serveurs et serveuses prennent les commandes des clients du restaurant et du bar, activez « Prise de commandes au restaurant et au bar » dans les modules de l'hôtel (la restauration ou le bar doit être proposé).</p>
            <a href="{{ route('admin.modules.edit') }}#services" class="btn btn-primary"><i class="far fa-puzzle-piece"></i> Configuration → Modules</a>
        @elsecan('settings.manage')
            <p class="text-muted mb-0">La prise de commandes au restaurant et au bar est un module : pour l'ajouter à votre abonnement, contactez votre prestataire.</p>
        @else
            <p class="text-muted mb-0">Les ventes du restaurant et du bar se font depuis la réception. Si vous pensez que c'est une erreur, adressez-vous au gérant.</p>
        @endcan
    </div>
@endsection
