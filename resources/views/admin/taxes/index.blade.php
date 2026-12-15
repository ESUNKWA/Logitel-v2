@extends('admin.layouts.admin')

@section('title', 'Taxes et frais')

@section('content')
    <div class="admin-page-header">
        <div>
            <h1>Taxes et frais</h1>
            <div class="dash-subtitle">Taxes ajoutées au prix des prestations (taxe de séjour, timbre…). Seules les taxes actives s'appliquent, aux nouveaux dossiers : les factures déjà établies ne changent jamais.</div>
        </div>
        <a href="{{ route('admin.taxes.create') }}" class="btn btn-primary"><i class="far fa-plus"></i> Nouvelle taxe</a>
    </div>

    <div class="admin-card">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Taxe</th>
                    <th>Calcul</th>
                    <th>Services</th>
                    <th>Formules</th>
                    <th>Statut</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($taxes as $tax)
                    <tr>
                        <td><strong>{{ $tax->name }}</strong>
                            @if ($tax->description)<div class="small text-muted">{{ $tax->description }}</div>@endif
                        </td>
                        <td class="text-nowrap">{{ $tax->calculationLabel() }}</td>
                        <td class="small">{{ $tax->departmentsLabel() }}</td>
                        <td class="small">{{ $tax->modesLabel() }}</td>
                        <td>
                            @if ($tax->is_active)
                                <span class="badge bg-success">Active</span>
                            @else
                                <span class="badge bg-secondary">Inactive</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <a href="{{ route('admin.taxes.edit', $tax) }}" class="btn btn-sm btn-outline-primary">Modifier</a>
                            <form method="POST" action="{{ route('admin.taxes.destroy', $tax) }}" class="d-inline" onsubmit="return confirm('Supprimer cette taxe ? Une taxe déjà facturée ne peut pas être supprimée : désactivez-la.');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">Supprimer</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">Aucune taxe pour l'instant : les prix sont facturés sans taxe.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
