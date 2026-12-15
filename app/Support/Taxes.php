<?php

namespace App\Support;

use App\Models\Tax;

/**
 * The one place that computes taxes (client request, 2026-12-16), from a file's snapshot of tax
 * definitions (Tax::rule()). Added on top of the price:
 *  - percentage: of the amount after discount (or of the forfait), rounded to the franc;
 *  - fixed amount: per invoice, per unit (hours, days, nights, séjours) or per person and per unit
 *    — never reduced by a discount.
 * Nothing is taxed when the amount after discount is zero (free stay, entry included).
 * Mirrored for display only by taxLines() in public/app/js/admin.js.
 */
final class Taxes
{
    /**
     * @param  list<array<string, mixed>>|null  $rules
     * @return list<array{tax_id: ?int, name: string, calculation: string, value: string, base: ?string, quantity: int, base_amount: string, amount: string}>
     */
    public static function lines(?array $rules, string $net, int $units = 1, int $people = 1): array
    {
        $units = max(1, $units);
        $people = max(1, $people);
        // Nothing sold (a free stay, a pool entry included in the stay): no tax, fixed ones included.
        if (bccomp($net, '0', 2) <= 0) {
            return [];
        }
        $net = bcadd($net, '0', 2);
        $lines = [];

        foreach ($rules ?? [] as $rule) {
            if (! is_array($rule) || ! isset($rule['calculation'], $rule['value'])) {
                continue;
            }
            $value = bcadd((string) $rule['value'], '0', 2);
            if (bccomp($value, '0', 2) <= 0) {
                continue;
            }

            if ($rule['calculation'] === Tax::PERCENT) {
                $quantity = 1;
                $amount = self::franc(bcdiv(bcmul($net, $value, 4), '100', 4));
            } else {
                $quantity = match ($rule['base'] ?? Tax::PER_INVOICE) {
                    Tax::PER_UNIT => $units,
                    Tax::PER_PERSON_UNIT => $units * $people,
                    default => 1,
                };
                $amount = bcmul($value, (string) $quantity, 2);
            }

            $lines[] = [
                'tax_id' => isset($rule['id']) ? (int) $rule['id'] : null,
                'name' => (string) ($rule['name'] ?? 'Taxe'),
                'calculation' => (string) $rule['calculation'],
                'value' => $value,
                'base' => $rule['calculation'] === Tax::PERCENT ? null : (string) ($rule['base'] ?? Tax::PER_INVOICE),
                'quantity' => $quantity,
                'base_amount' => $net,
                'amount' => $amount,
            ];
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    public static function total(array $lines): string
    {
        return array_reduce($lines, fn (string $sum, array $line) => bcadd($sum, (string) $line['amount'], 2), '0.00');
    }

    /**
     * @param  list<array<string, mixed>>|null  $rules
     */
    public static function amount(?array $rules, string $net, int $units = 1, int $people = 1): string
    {
        return self::total(self::lines($rules, $net, $units, $people));
    }

    /** « Taxe de séjour (1 000 FCFA × 4) », « TVA (18 %) », « Timbre ». */
    public static function lineLabel(array $line): string
    {
        $value = (float) ($line['value'] ?? 0);
        if (($line['calculation'] ?? null) === Tax::PERCENT) {
            return $line['name'].' ('.rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',').' %)';
        }
        $quantity = (int) ($line['quantity'] ?? 1);

        return $quantity > 1 ? $line['name'].' ('.number_format($value, 0, ',', ' ').' × '.$quantity.')' : (string) $line['name'];
    }

    /** Rounded half up to the whole franc. */
    private static function franc(string $amount): string
    {
        return bcadd(bcadd($amount, '0.5', 4), '0', 0).'.00';
    }
}
