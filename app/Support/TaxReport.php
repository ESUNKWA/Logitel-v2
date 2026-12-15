<?php

namespace App\Support;

use App\Enums\Department;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tax;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * « Taxes collectées » (taxes step 3, client request 2026-12-16), read only, from what the
 * invoices keep (`invoices.tax_lines`, computed when the file or sale was billed — never the
 * current configuration):
 *  - billed: the tax lines of the live invoices (cancelled files / sales left out) issued over the
 *    period (business dates, `issued_at`);
 *  - collected: the share of taxes in the cash received over the period (`payments.paid_at`,
 *    business days, like Recettes and Pilotage) — each payment carries the taxes of its invoice
 *    pro rata (amount × tax line / invoice amount), so a deposit carries its part of the taxes.
 * A tax is identified by its id, calculation and rate: a TVA changed from 18 to 20 % shows as two
 * lines.
 */
final class TaxReport
{
    /**
     * The live invoices issued over [from, to] (business dates) that carry taxes.
     *
     * @return Builder<Invoice>
     */
    public static function billedInvoices(CarbonInterface $from, CarbonInterface $to): Builder
    {
        return Invoice::query()->live()
            ->whereDate('issued_at', '>=', $from->toDateString())
            ->whereDate('issued_at', '<=', $to->toDateString())
            ->where('tax_amount', '>', 0);
    }

    /**
     * Billed and collected taxes per tax and per service, with the bases and the cash received.
     *
     * @return array{taxes: list<array{key: string, label: string, billed: float, base: float, invoices: int, collected: float}>, services: array<string, array{billed: float, collected: float, cash: float, cashTaxed: float}>, billed: float, collected: float, cash: float, invoices: int}
     */
    public static function summary(CarbonInterface $from, CarbonInterface $to): array
    {
        $taxes = [];
        $services = [];
        $service = function (string $key) use (&$services): void {
            $services[$key] ??= ['billed' => 0.0, 'collected' => 0.0, 'cash' => 0.0, 'cashTaxed' => 0.0];
        };
        $tax = function (array $line) use (&$taxes): string {
            $key = self::key($line);
            $taxes[$key] ??= ['key' => $key, 'label' => self::label($line), 'billed' => 0.0, 'base' => 0.0, 'invoices' => 0, 'collected' => 0.0];

            return $key;
        };

        $invoices = 0;
        self::billedInvoices($from, $to)->select(['id', 'department', 'tax_lines'])->orderBy('id')
            ->chunk(500, function ($chunk) use (&$taxes, &$services, &$invoices, $service, $tax) {
                foreach ($chunk as $invoice) {
                    $invoices++;
                    $dept = $invoice->department?->value ?? Department::Hebergement->value;
                    $service($dept);
                    foreach ((array) $invoice->tax_lines as $line) {
                        $key = $tax($line);
                        $taxes[$key]['billed'] += (float) ($line['amount'] ?? 0);
                        $taxes[$key]['base'] += (float) ($line['base_amount'] ?? 0);
                        $taxes[$key]['invoices']++;
                        $services[$dept]['billed'] += (float) ($line['amount'] ?? 0);
                    }
                }
            });

        [$start] = BusinessDay::bounds($from);
        [, $end] = BusinessDay::bounds($to);
        $cash = 0.0;
        Payment::query()->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
            ->with('invoice:id,amount,tax_amount,tax_lines')
            ->select(['id', 'invoice_id', 'amount', 'department'])->orderBy('id')
            ->chunk(1000, function ($payments) use (&$taxes, &$services, &$cash, $service, $tax) {
                foreach ($payments as $payment) {
                    $dept = $payment->department?->value ?? Department::Hebergement->value;
                    $service($dept);
                    $amount = (float) $payment->amount;
                    $cash += $amount;
                    $services[$dept]['cash'] += $amount;
                    $invoice = $payment->invoice;
                    if (! $invoice || (float) $invoice->tax_amount <= 0 || (float) $invoice->amount <= 0) {
                        continue;
                    }
                    $services[$dept]['cashTaxed'] += $amount;
                    $ratio = $amount / (float) $invoice->amount;
                    foreach ((array) $invoice->tax_lines as $line) {
                        $share = (float) ($line['amount'] ?? 0) * $ratio;
                        $taxes[$tax($line)]['collected'] += $share;
                        $services[$dept]['collected'] += $share;
                    }
                }
            });

        // Services in their usual order, then taxes by label.
        $ordered = [];
        foreach (Department::cases() as $department) {
            if (isset($services[$department->value])) {
                $ordered[$department->value] = $services[$department->value];
            }
        }
        $taxes = array_values($taxes);
        usort($taxes, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));

        return [
            'taxes' => $taxes,
            'services' => $ordered,
            'billed' => array_sum(array_column($taxes, 'billed')),
            'collected' => array_sum(array_column($taxes, 'collected')),
            'cash' => $cash,
            'invoices' => $invoices,
        ];
    }

    /** Same tax = same id, calculation and rate (a changed rate is a new line of the report). */
    public static function key(array $line): string
    {
        return ($line['tax_id'] ?? 'n:'.($line['name'] ?? '')).'|'.($line['calculation'] ?? '').'|'.bcadd((string) ($line['value'] ?? '0'), '0', 2).'|'.($line['base'] ?? '');
    }

    /** « TVA (18 %) », « Timbre (100 F par facture) », « Taxe de séjour (500 F par personne et par unité) ». */
    public static function label(array $line): string
    {
        $value = (float) ($line['value'] ?? 0);
        $name = (string) ($line['name'] ?? 'Taxe');
        if (($line['calculation'] ?? null) === Tax::PERCENT) {
            return $name.' ('.rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',').' %)';
        }
        $base = match ($line['base'] ?? Tax::PER_INVOICE) {
            Tax::PER_UNIT => 'par unité',
            Tax::PER_PERSON_UNIT => 'par personne et par unité',
            default => 'par facture',
        };

        return $name.' ('.number_format($value, 0, ',', ' ').' F '.$base.')';
    }

    /** What the invoice is for: the guest of the stay, or the sale's label / venue booking. */
    public static function invoiceSubject(Invoice $invoice): string
    {
        if ($invoice->reservation) {
            return $invoice->reservation->reference().' — '.$invoice->reservation->clientLabel();
        }
        $sale = $invoice->sale;
        if (! $sale) {
            return '—';
        }
        $booking = $sale->venueBooking ?? null;
        if ($booking) {
            return trim(($booking->organization ?: $booking->client_name).' — '.$booking->title, ' —');
        }

        return $sale->label ?: $sale->department->getLabel();
    }
}
