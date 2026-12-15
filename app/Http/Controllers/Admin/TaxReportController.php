<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Department;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Support\Audit;
use App\Support\BusinessDay;
use App\Support\PeriodFilter;
use App\Support\TaxReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * « Taxes collectées » (taxes step 3, permission taxes.report — the Gérant, grantable to an
 * accountant): billed and collected taxes over a period of business days, per tax and per
 * service, and the taxed invoices of the period (page and CSV). Read only.
 */
class TaxReportController extends Controller
{
    public const PERIODS = [
        'aujourdhui' => "Aujourd'hui",
        'hier' => 'Hier',
        'semaine' => 'Cette semaine',
        'mois' => 'Ce mois',
        'mois-dernier' => 'Mois dernier',
        'annee' => 'Cette année',
    ];

    public function index(Request $request): View
    {
        ['period' => $period, 'from' => $from, 'to' => $to] = $this->period($request);

        $invoices = TaxReport::billedInvoices($from, $to)
            ->with(['reservation.guest', 'reservation.occupant', 'sale.venueBooking'])
            ->orderBy('issued_at')->orderBy('id')
            ->paginate(50)->withQueryString();

        return view('admin.tax-report.index', [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'today' => BusinessDay::today(),
            'periods' => self::PERIODS,
            'report' => TaxReport::summary($from, $to),
            'invoices' => $invoices,
            'query' => $this->query($period, $from, $to),
        ]);
    }

    /** The taxed invoices of the period, one column per tax (CSV, semicolons, UTF-8 BOM). */
    public function export(Request $request): StreamedResponse
    {
        ['from' => $from, 'to' => $to] = $this->period($request);
        $taxes = TaxReport::summary($from, $to)['taxes'];
        Audit::record('export.tax_report', 'export', 'Export des taxes collectées du '.$from->format('d/m/Y').' au '.$to->format('d/m/Y'));

        return response()->streamDownload(function () use ($from, $to, $taxes) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Date', 'Facture', 'Service', 'Objet', 'Montant HT', ...array_column($taxes, 'label'), 'Total taxes', 'Montant TTC', 'Encaissé à ce jour'], ';');
            TaxReport::billedInvoices($from, $to)
                ->with(['reservation.guest', 'reservation.occupant', 'sale.venueBooking'])
                ->withSum('payments', 'amount')
                ->orderBy('issued_at')->orderBy('id')
                ->chunk(500, function ($invoices) use ($out, $taxes) {
                    foreach ($invoices as $invoice) {
                        $byKey = [];
                        foreach ((array) $invoice->tax_lines as $line) {
                            $byKey[TaxReport::key($line)] = ($byKey[TaxReport::key($line)] ?? 0) + (float) ($line['amount'] ?? 0);
                        }
                        fputcsv($out, [
                            $invoice->issued_at?->format('d/m/Y'),
                            $invoice->number,
                            $this->service($invoice)->getLabel(),
                            self::cell(TaxReport::invoiceSubject($invoice)),
                            (int) round((float) $invoice->amount - (float) $invoice->tax_amount),
                            ...array_map(fn (array $tax) => (int) round($byKey[$tax['key']] ?? 0), $taxes),
                            (int) round((float) $invoice->tax_amount),
                            (int) round((float) $invoice->amount),
                            (int) round((float) $invoice->payments_sum_amount),
                        ], ';');
                    }
                });
            fclose($out);
        }, 'taxes-collectees-'.$from->format('Y-m-d').'-au-'.$to->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function service(Invoice $invoice): Department
    {
        return $invoice->department ?? Department::Hebergement;
    }

    /** A text cell never starts a spreadsheet formula (= + - @). */
    private static function cell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /** @return array{period: string, from: Carbon, to: Carbon} */
    private function period(Request $request): array
    {
        // Nothing chosen: this month (taxes are declared monthly).
        $chosen = collect(['periode', 'jour', 'du', 'au'])->contains(fn (string $key) => is_string($request->query($key)) && $request->query($key) !== '');
        if (! $chosen) {
            $request->query->set('periode', 'mois');
        }

        return PeriodFilter::fromRequest($request, self::PERIODS);
    }

    /** @return array<string, string> */
    private function query(string $period, $from, $to): array
    {
        return match ($period) {
            'personnalisee' => ['du' => $from->toDateString(), 'au' => $to->toDateString()],
            'jour' => ['jour' => $from->toDateString()],
            default => ['periode' => $period],
        };
    }
}
