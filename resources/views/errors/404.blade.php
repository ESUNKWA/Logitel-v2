{{-- With the website (offer « Gestion + Site »): the site's page. Without it (« Gestion » only,
     config/modules.php): a bare page leading to the application. --}}
@extends(\App\Support\Modules::website() ? 'site.layouts.app' : 'errors.plain')

@section('title', \App\Support\Modules::website() ? 'Page introuvable - Hôtel Evasion' : 'Page introuvable')

@section('content')
@if (\App\Support\Modules::website())

<x-site::page-hero title="404" subtitle="Page introuvable, mais nous allons vous aider à vous y retrouver." breadcrumb="404" />

<section class="luxivo-error-sec pt-120 pb-120">
    <div class="container">
        <div class="row">
            <div class="col-lg-12">
                <div class="luxivo-content-box text-center">
                    <div class="luxivo-image-box mb-30">
                        <span class="error-404-text">404</span>
                    </div>
                    <h1>Hélas, cette page n'est pas accessible.</h1>
                    <p>Il semble que rien n'ait été trouvé ici. Essayez une recherche ou l'un des liens ci-dessous.</p>
                    <div class="luxivo-button">
                        <a href="{{ route('home') }}" class="theme-btn style-one">Retour à l'accueil</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

@else
    <main class="plain-error">
        <p class="plain-error__code">404</p>
        <h1>Cette page n'existe pas.</h1>
        <p>L'adresse est peut-être incomplète ou la page a été retirée.</p>
        <a href="{{ route('admin.dashboard') }}">Ouvrir l'application</a>
    </main>
@endif
@endsection
