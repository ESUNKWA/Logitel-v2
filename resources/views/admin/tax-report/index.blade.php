@extends('admin.layouts.admin')

@section('title', 'Taxes collectées')

@section('content')
    @php
        $fcfa = fn ($v) => number_format(round((float) $v), 0, ',', ' ');
        $range = fn ($a, $b) => $a->isSameDay($b) ? $a->format('d/m/Y') : $a->format('d/m/Y').' – '.$b->format('d/m/Y');
        $hasTaxes = $report['taxes'] !== [];
    @endphp

    <div class="admin-page-header">
        <div>
            <h1><i class="far fa-percent text-primary me-2"></i>Taxes collectées</h1>
            <div class="dash-subtitle">Taxes facturées et encaissées — {{ $range($from, $to) }}.</div>
        </div>
        @if ($hasTaxes)
            <div class="d-flex gap-2 phone-hidden revenue-actions">
                <a href="{{ route('admin.tax-report.export', $query) }}" class="btn btn-outline-primary"><i class="far fa-file-excel"></i> Exporter (Excel)</a>
                <button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="far fa-print"></i> Imprimer</button>
            </div>
        @endif
    </div>

    <form method="GET" action="{{ route('admin.tax-report.index') }}" class="admin-card revenue-filters">
        <div class="d-flex flex-wrap gap-2 mb-2">
            @foreach ($periods as $key => $label)
                <a href="{{ route('admin.tax-report.index', ['periode' => $key]) }}" class="btn btn-sm {{ $period === $key ? 'btn-primary' : 'btn-outline-primary' }}">{{ $label }}</a>
            @endforeach
        </div>
        <div class="row g-2 align-items-end">
            <div class="col-6 col-md-3">
                <label class="form-label small" for="du">Du</label>
                <input type="date" class="form-control form-control-sm" id="du" name="du" value="{{ $from->toDateString() }}" max="{{ $today->toDateString() }}">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small" for="au">Au</label>
                <input type="date" class="form-control form-control-sm" id="au" name="au" value="{{ $to->toDateString() }}" max="{{ $today->toDateString() }}">
            </div>
            <div class="col-12 col-md-auto">
                <button type="submit" class="btn btn-sm btn-primary"><i class="far fa-filter"></i> Afficher</button>
            </div>
        </div>
    </form>

    <div class="pilot-kpis">
        <div class="admin-card pilot-kpi pilot-kpi--total">
            <div class="pilot-kpi__label">Taxes encaissées</div>
            <div class="pilot-kpi__value">{{ $fcfa($report['collected']) }} <small>FCFA</small></div>
            <div class="pilot-kpi__compare"><span>Part des taxes dans les {{ $fcfa($report['cash']) }} FCFA encaissés sur la période.</span></div>
        </div>
        <div class="admin-card pilot-kpi">
            <div class="pilot-kpi__label">Taxes facturées</div>
            <div class="pilot-kpi__value">{{ $fcfa($report['billed']) }} <small>FCFA</small></div>
            <div class="pilot-kpi__compare"><span>{{ $report['invoices'] }} facture{{ $report['invoices'] > 1 ? 's' : '' }} taxée{{ $report['invoices'] > 1 ? 's' : '' }} émise{{ $report['invoices'] > 1 ? 's' : '' }} sur la période.</span></div>
        </div>
        <div class="admin-card pilot-kpi">
            <div class="pilot-kpi__label">Encaissé hors taxes</div>
            <div class="pilot-kpi__value">{{ $fcfa($report['cash'] - $report['collected']) }} <small>FCFA</small></div>
            <div class="pilot-kpi__compare"><span>Encaissé {{ $fcfa($report['cash']) }} − taxes {{ $fcfa($report['collected']) }}.</span></div>
        </div>
    </div>

    @if (! $hasTaxes)
        <div class="admin-card text-muted">
            Aucune taxe facturée ni encaissée sur cette période.
            @can('taxes.manage')
                <a href="{{ route('admin.taxes.index') }}">Configurer les taxes et frais</a>.
            @endcan
        </div>
    @else
        <div class="admin-card">
            <h5>Par taxe</h5>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th data-card-title>Taxe</th>
                            <th class="text-end">Factures</th>
                            <th class="text-end">Base HT facturée</th>
                            <th class="text-end">Facturé</th>
                            <th class="text-end">Encaissé</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['taxes'] as $tax)
                            <tr>
                                <td>{{ $tax['label'] }}</td>
                                <td class="text-end">{{ $tax['invoices'] }}</td>
                                <td class="text-end text-nowrap">{{ $fcfa($tax['base']) }} F</td>
                                <td class="text-end text-nowrap">{{ $fcfa($tax['billed']) }} F</td>
                                <td class="text-end text-nowrap fw-semibold">{{ $fcfa($tax['collected']) }} F</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold">
                            <td>Total</td>
                            <td></td>
                            <td></td>
                            <td class="text-end text-nowrap">{{ $fcfa($report['billed']) }} F</td>
                            <td class="text-end text-nowrap">{{ $fcfa($report['collected']) }} F</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="small text-muted mt-2 mb-0">
                <strong>Facturé</strong> : taxes des factures émises sur la période (dossiers et ventes annulés exclus).
                <strong>Encaissé</strong> : part des taxes dans les paiements reçus sur la période, au prorata de chaque facture (un acompte de 50 % porte 50 % des taxes).
            </p>
        </div>

        <div class="admin-card">
            <h5>Par service</h5>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th data-card-title>Service</th>
                            <th class="text-end">Encaissé (TTC)</th>
                            <th class="text-end">dont taxes</th>
                            <th class="text-end">Encaissé HT</th>
                            <th class="text-end">Taxes facturées</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['services'] as $value => $row)
                            <tr>
                                <td class="text-nowrap"><i class="far {{ \App\Enums\Department::from($value)->icon() }} text-muted"></i> {{ \App\Enums\Department::from($value)->getLabel() }}</td>
                                <td class="text-end text-nowrap">{{ $fcfa($row['cash']) }} F</td>
                                <td class="text-end text-nowrap fw-semibold">{{ $fcfa($row['collected']) }} F</td>
                                <td class="text-end text-nowrap">{{ $fcfa($row['cash'] - $row['collected']) }} F</td>
                                <td class="text-end text-nowrap">{{ $fcfa($row['billed']) }} F</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="admin-card">
            <h5>Factures taxées de la période</h5>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th data-card-title>Facture</th>
                            <th>Service</th>
                            <th>Objet</th>
                            <th class="text-end">HT</th>
                            <th>Taxes</th>
                            <th class="text-end">TTC</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invoices as $invoice)
                            @php($service = $invoice->department ?? \App\Enums\Department::Hebergement)
                            <tr>
                                <td class="text-nowrap" data-order="{{ $invoice->issued_at?->toDateString() }}">{{ $invoice->issued_at?->format('d/m/Y') }}</td>
                                <td class="text-nowrap">
                                    @can('invoices.view')
                                        <a href="{{ route('admin.invoices.show', $invoice) }}">{{ $invoice->number }}</a>
                                    @else
                                        {{ $invoice->number }}
                                    @endcan
                                </td>
                                <td class="text-nowrap">{{ $service->getLabel() }}</td>
                                <td>{{ \App\Support\TaxReport::invoiceSubject($invoice) }}</td>
                                <td class="text-end text-nowrap">{{ $fcfa((float) $invoice->amount - (float) $invoice->tax_amount) }} F</td>
                                <td class="small">
                                    @foreach ((array) $invoice->tax_lines as $line)
                                        <div class="text-nowrap">{{ \App\Support\Taxes::lineLabel($line) }} : {{ $fcfa($line['amount'] ?? 0) }} F</div>
                                    @endforeach
                                </td>
                                <td class="text-end text-nowrap fw-semibold">{{ $fcfa($invoice->amount) }} F</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-2">{{ $invoices->links() }}</div>
        </div>
    @endif
@endsection
