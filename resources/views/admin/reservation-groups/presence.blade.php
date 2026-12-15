@php
    $company = $group->guest;
    $count = $present->count();
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Liste de présence {{ $group->reference() }} — {{ $hotelInfo->name() }}</title>
    <style>
        @page { size: A4; margin: 12mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e9edf3; color: #111; font-family: 'Helvetica Neue', Arial, 'Liberation Sans', sans-serif; font-size: 13px; line-height: 1.45; }
        .toolbar { position: sticky; top: 0; display: flex; gap: 8px; justify-content: center; padding: 10px; background: #15264a; }
        .toolbar button { font: inherit; font-weight: 600; border: 0; border-radius: 8px; padding: 8px 16px; cursor: pointer; }
        .toolbar .print { background: #c9a24b; color: #15264a; }
        .toolbar .close { background: rgba(255, 255, 255, .15); color: #fff; }
        .page { width: 210mm; max-width: 100%; min-height: 297mm; margin: 18px auto; padding: 14mm; background: #fff; box-shadow: 0 4px 18px rgba(15, 27, 45, .18); }
        .head { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 16px; border-bottom: 2px solid #15264a; padding-bottom: 10px; margin-bottom: 16px; }
        .hotel { font-size: 20px; font-weight: 800; text-transform: uppercase; }
        .muted { color: #555; }
        h1 { font-size: 20px; letter-spacing: 1px; margin: 0 0 4px; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 24px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 14px; }
        th, td { padding: 7px 6px; border: 1px solid #bbb; text-align: left; vertical-align: top; }
        th { background: #f2f4f8; font-size: 12px; }
        td.n { width: 28px; text-align: center; }
        td.sign { width: 18%; }
        .name { min-width: 150px; font-weight: 600; }
        .nowrap { white-space: nowrap; }
        .empty { text-align: center; padding: 24px; color: #555; }
        .footer { margin-top: 26px; display: grid; grid-template-columns: 1fr 1fr; gap: 24px; font-size: 12px; }
        .footer .box { border-top: 1px solid #111; padding-top: 6px; min-height: 70px; }
        .printed { margin-top: 18px; font-size: 11px; color: #555; }
        tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        @media (max-width: 640px) {
            .page { margin: 0; padding: 14px; min-height: 0; box-shadow: none; }
            .grid, .footer { grid-template-columns: 1fr; }
            table { min-width: 620px; }
        }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .page { margin: 0; box-shadow: none; width: auto; min-height: 0; padding: 0; }
            .table-wrap { overflow: visible; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" class="print" onclick="window.print()">🖨 Imprimer</button>
        <button type="button" class="close" onclick="if (history.length > 1) { history.back(); } else { window.close(); }">Fermer</button>
    </div>
    <div class="page">
        <div class="head">
            <div>
                <div class="hotel">{{ $hotelInfo->name() }}</div>
                @if ($hotelInfo->fullAddress())<div class="muted">{{ $hotelInfo->fullAddress() }}</div>@endif
                @if ($hotelInfo->phones())<div class="muted">Tél. {{ implode(' / ', array_map([\App\Support\PhoneFormat::class, 'display'], $hotelInfo->phones())) }}</div>@endif
                @if ($hotelInfo->legalLine())<div class="muted">{{ $hotelInfo->legalLine() }}</div>@endif
            </div>
            <div>
                <h1>LISTE DE PRÉSENCE</h1>
                <div>Groupe {{ $group->reference() }}</div>
            </div>
        </div>

        <div class="grid">
            <div><strong>Entreprise :</strong> {{ $company?->fullName() ?? '—' }}</div>
            @if ($company?->tax_id)<div><strong>RCCM / NCC :</strong> {{ $company->tax_id }}</div>@endif
            <div><strong>Formule :</strong> {{ $group->pricing_mode->getLabel() }}</div>
            <div><strong>Présents :</strong> {{ $count }} sur {{ $expected }} chambre{{ $expected > 1 ? 's' : '' }} réservée{{ $expected > 1 ? 's' : '' }}</div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>N°</th>
                        <th>Nom et prénom</th>
                        <th>Téléphone</th>
                        <th>Chambre</th>
                        <th>Arrivée</th>
                        <th>Départ</th>
                        <th>Signature</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($present as $i => $stay)
                        <tr>
                            <td class="n">{{ $i + 1 }}</td>
                            <td class="name">{{ $stay->occupant?->fullName() ?? 'Occupant non renseigné' }}</td>
                            <td class="nowrap">{{ $stay->occupant?->phone ? \App\Support\PhoneFormat::display($stay->occupant->phone) : '—' }}</td>
                            <td class="nowrap">N°{{ $stay->room?->number }}<div class="muted">{{ $stay->room?->roomType?->name }}</div></td>
                            <td class="nowrap">{{ ($stay->checked_in_at ?? $stay->check_in)->format('d/m/Y H\hi') }}</td>
                            <td class="nowrap">
                                @if ($stay->status === \App\Enums\ReservationStatus::Terminee)
                                    {{ ($stay->checked_out_at ?? $stay->check_out)->format('d/m/Y H\hi') }}
                                @else
                                    {{ $stay->check_out->format('d/m/Y H\hi') }}<div class="muted">prévu — encore présent</div>
                                @endif
                            </td>
                            <td class="sign"></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">Aucun salarié n'est encore arrivé.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="footer">
            <div class="box"><strong>Pour l'hôtel</strong> (nom, date et signature)</div>
            <div class="box"><strong>Pour l'entreprise</strong> (nom, date et signature)</div>
        </div>

        <div class="printed">Imprimé le {{ now()->format('d/m/Y à H\hi') }} par {{ auth()->user()?->name }}.</div>
    </div>
</body>
</html>
