@extends('admin.layouts.admin')

@section('title', 'Catalogue des prestations')

@section('content')
    <div class="admin-page-header">
        <div>
            <h1><i class="far fa-list text-primary me-2"></i>Catalogue des prestations</h1>
        </div>
    </div>
    <div class="alert alert-info">
        L'établissement ne propose aucun service en plus de l'hébergement.
        @can('modules.manage')
            Cochez les services proposés (restauration, bar, plage et piscine, réunions et événements) dans <a href="{{ route('admin.modules.edit') }}#services">Configuration → Modules</a>.
        @elsecan('settings.manage')
            Pour ajouter la restauration, le bar, la plage et piscine ou les réunions et événements, contactez votre prestataire.
        @endcan
    </div>
@endsection
