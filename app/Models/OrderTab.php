<?php

namespace App\Models;

use App\Enums\Department;
use App\Enums\PaymentMethod;
use App\Enums\ReservationStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A customer's note at the restaurant / bar (client request, 2026-11-28): opened by a waitress for
 * a table or a customer (free name), it collects the rounds ordered (TabOrder) — food and drinks
 * together — each served when ready; it can be cashed at any time, in several times, before or
 * after being served, or charged to the room of a hotel guest; it is closed once everything is
 * served and settled. The money lives in the rounds' sales (one per service): a note has no
 * amount of its own.
 */
class OrderTab extends Model
{
    public const STATUS_OPEN = 'ouverte';

    public const STATUS_CLOSED = 'fermee';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(TabOrder::class)->orderBy('id');
    }

    public function stay(): BelongsTo
    {
        return $this->belongsTo(Reservation::class, 'reservation_id');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /** Valid sales of its rounds, with their invoice and what was paid. */
    public function sales(): Collection
    {
        return Sale::query()->valid()
            ->whereIn('tab_order_id', TabOrder::query()->select('id')->where('order_tab_id', $this->id))
            ->with(['invoice' => fn ($q) => $q->withSum('payments', 'amount'), 'lines'])
            ->orderBy('id')->get();
    }

    /**
     * @return array{total: float, paid: float, remaining: float, charged: float, toServe: int}
     *                                                                                          remaining = still to cash at the table (what is charged to the room is settled with the stay)
     */
    public function figures(): array
    {
        $sales = $this->sales();
        $charged = (float) $sales->filter(fn (Sale $s) => $s->reservation_id !== null)
            ->sum(fn (Sale $s) => max(0.0, (float) $s->invoice?->amount - (float) $s->invoice?->payments_sum_amount));
        $total = (float) $sales->sum('total_amount');
        $paid = (float) $sales->sum(fn (Sale $s) => (float) $s->invoice?->payments_sum_amount);

        return [
            'total' => $total,
            'paid' => $paid,
            'charged' => $charged,
            'remaining' => max(0.0, $total - $paid - $charged),
            'toServe' => $this->orders()->where('status', TabOrder::STATUS_TO_SERVE)->count(),
        ];
    }

    /** Opens a note. */
    public static function open(string $label, User $by, ?Reservation $stay = null): self
    {
        $tab = new self;
        $tab->forceFill([
            'label' => mb_substr(trim($label), 0, 120),
            'status' => self::STATUS_OPEN,
            'reservation_id' => self::checkedStay($stay)?->id,
            'opened_by' => $by->id,
        ])->save();

        return $tab;
    }

    /**
     * A round: `$quantities` = catalogue item id => quantity, from the restaurant and the bar.
     * One sale per service involved (prices of the catalogue, refused if an item isn't on sale),
     * labelled with the note's name, charged to the room when the note is.
     *
     * @param  array<int|string, int>  $quantities
     */
    public function addOrder(array $quantities): TabOrder
    {
        return DB::transaction(function () use ($quantities) {
            $tab = static::query()->lockForUpdate()->findOrFail($this->id);
            if (! $tab->isOpen()) {
                throw ValidationException::withMessages(['items' => 'Cette note est fermée : ouvrez-en une nouvelle.']);
            }
            $quantities = array_filter(array_map('intval', $quantities), fn (int $q) => $q > 0);
            if ($quantities === []) {
                throw ValidationException::withMessages(['items' => 'Choisissez au moins un plat ou une boisson.']);
            }
            $services = self::services();
            $items = CatalogItem::query()->whereIn('id', array_keys($quantities))->active()
                ->whereIn('department', array_map(fn (Department $d) => $d->value, $services))->get()->keyBy('id');
            if ($items->count() !== count($quantities)) {
                throw ValidationException::withMessages(['items' => 'Un des articles choisis n\'est plus proposé : rechargez la page.']);
            }

            $order = new TabOrder;
            $order->forceFill(['order_tab_id' => $tab->id, 'status' => TabOrder::STATUS_TO_SERVE])->save();

            foreach ($services as $department) {
                $lines = [];
                foreach ($quantities as $id => $quantity) {
                    if ($items[$id]->department === $department) {
                        $lines[$id] = $quantity;
                    }
                }
                if ($lines !== []) {
                    $sale = Sale::record($department, $lines, $tab->label, $tab->stay);
                    // Linked without an extra journal line (the sale's own creation is logged).
                    Sale::query()->whereKey($sale->id)->update(['tab_order_id' => $order->id]);
                }
            }

            return $order->load('sales.lines');
        });
    }

    /**
     * Cashes `$lines` (methods, amounts, cash received) on the note: spread over its rounds still
     * due (oldest first), never above what remains; the change on the cash line comes back once.
     *
     * @param  list<array{method: string, amount: string, received?: string|null}>  $lines
     */
    public function settle(array $lines, CarbonInterface $paidAt): float
    {
        return DB::transaction(function () use ($lines, $paidAt) {
            $tab = static::query()->lockForUpdate()->findOrFail($this->id);
            $invoices = Invoice::query()->lockForUpdate()
                ->whereIn('sale_id', Sale::query()->select('id')->valid()->whereNull('reservation_id')
                    ->whereIn('tab_order_id', TabOrder::query()->select('id')->where('order_tab_id', $tab->id)))
                ->orderBy('id')->get()
                ->filter(fn (Invoice $i) => bccomp($i->remainingAmount(), '0', 2) > 0)->values();
            $due = $invoices->reduce(fn (string $sum, Invoice $i) => bcadd($sum, $i->remainingAmount(), 2), '0');
            $total = array_reduce($lines, fn (string $sum, array $l) => bcadd($sum, (string) $l['amount'], 2), '0');
            if (bccomp($due, '0', 2) <= 0) {
                throw ValidationException::withMessages(['payments' => 'Rien à encaisser sur cette note.']);
            }
            if (bccomp($total, $due, 2) > 0) {
                throw ValidationException::withMessages(['payments' => 'Le montant encaissé ('.number_format((float) $total, 0, ',', ' ').' FCFA) dépasse le reste à payer ('.number_format((float) $due, 0, ',', ' ').' FCFA).']);
            }

            // Spread the lines over the invoices, oldest first.
            $queue = array_map(fn (array $l) => ['method' => $l['method'], 'left' => (string) $l['amount']], $lines);
            $plan = [];
            foreach ($invoices as $invoice) {
                $need = $invoice->remainingAmount();
                foreach ($queue as $k => $line) {
                    if (bccomp($need, '0', 2) <= 0) {
                        break;
                    }
                    if (bccomp($line['left'], '0', 2) <= 0) {
                        continue;
                    }
                    $part = bccomp($line['left'], $need, 2) <= 0 ? $line['left'] : $need;
                    $plan[] = ['invoice' => $invoice, 'method' => $line['method'], 'amount' => $part];
                    $queue[$k]['left'] = bcsub($line['left'], $part, 2);
                    $need = bcsub($need, $part, 2);
                }
            }
            // Cash: what the customer handed over covers the cash parts; the change goes on the last one.
            $cash = collect($lines)->firstWhere('method', PaymentMethod::Especes->value);
            if ($cash) {
                $received = filled($cash['received'] ?? null) ? (string) $cash['received'] : (string) $cash['amount'];
                if (bccomp($received, (string) $cash['amount'], 2) < 0) {
                    throw ValidationException::withMessages(['payments' => 'Le montant reçu en espèces est inférieur au montant encaissé.']);
                }
                $change = bcsub($received, (string) $cash['amount'], 2);
                $lastCash = null;
                foreach ($plan as $i => $part) {
                    if ($part['method'] === PaymentMethod::Especes->value) {
                        $plan[$i]['received'] = $part['amount'];
                        $lastCash = $i;
                    }
                }
                if ($lastCash !== null) {
                    $plan[$lastCash]['received'] = bcadd($plan[$lastCash]['amount'], $change, 2);
                }
            }

            foreach (collect($plan)->groupBy(fn (array $p) => $p['invoice']->id) as $parts) {
                $parts->first()['invoice']->settle($parts->map(fn (array $p) => array_filter([
                    'method' => $p['method'], 'amount' => $p['amount'], 'received' => $p['received'] ?? null,
                ], fn ($v) => $v !== null))->values()->all(), $paidAt, 'Note « '.$tab->label.' »');
            }

            return isset($change) ? (float) $change : 0.0;
        });
    }

    /**
     * Charges the note to the room of a guest in-house (or takes it back with null): the rounds not
     * cashed at all move with it; later rounds follow the note.
     */
    public function chargeTo(?Reservation $stay): void
    {
        DB::transaction(function () use ($stay) {
            $tab = static::query()->lockForUpdate()->findOrFail($this->id);
            if (! $tab->isOpen()) {
                throw ValidationException::withMessages(['reservation_id' => 'Cette note est fermée.']);
            }
            $stay = self::checkedStay($stay);
            foreach ($tab->sales() as $sale) {
                if ((float) $sale->invoice?->payments_sum_amount <= 0) {
                    Sale::query()->whereKey($sale->id)->update(['reservation_id' => $stay?->id]);
                }
            }
            $tab->forceFill(['reservation_id' => $stay?->id])->save();
            $this->setRawAttributes($tab->getAttributes(), true);
        });
    }

    /** Closes the note: everything served (or cancelled) and nothing left to cash at the table. */
    public function close(User $by): void
    {
        DB::transaction(function () use ($by) {
            $tab = static::query()->lockForUpdate()->findOrFail($this->id);
            if (! $tab->isOpen()) {
                throw ValidationException::withMessages(['tab' => 'Cette note est déjà fermée.']);
            }
            $figures = $tab->figures();
            if ($figures['toServe'] > 0) {
                throw ValidationException::withMessages(['tab' => 'Il reste '.$figures['toServe'].' commande(s) à servir : servez-les ou annulez-les avant de fermer la note.']);
            }
            if ($figures['remaining'] > 0) {
                throw ValidationException::withMessages(['tab' => 'Il reste '.number_format($figures['remaining'], 0, ',', ' ').' FCFA à encaisser : encaissez-les ou reportez la note sur la chambre du client.']);
            }
            $tab->forceFill(['status' => self::STATUS_CLOSED, 'closed_at' => now(), 'closed_by' => $by->id])->save();
            $this->setRawAttributes($tab->getAttributes(), true);
        });
    }

    /**
     * The hotel uses « Commandes » (client request, 2026-11-29: an option of Configuration → Modules,
     * off by default) and offers the restaurant or the bar.
     */
    public static function enabled(): bool
    {
        return (string) config('hotel.orders', '') === '1' && self::services() !== [];
    }

    /** @return list<Department> the services a note orders from: restaurant and bar, when offered. */
    public static function services(): array
    {
        return array_values(array_filter([Department::Restauration, Department::Bar], fn (Department $d) => $d->isOffered()));
    }

    private static function checkedStay(?Reservation $stay): ?Reservation
    {
        if ($stay === null) {
            return null;
        }
        $stay = Reservation::query()->find($stay->id);
        if (! $stay || ! $stay->isStay() || $stay->status !== ReservationStatus::Enregistree) {
            throw ValidationException::withMessages(['reservation_id' => 'Le report n\'est possible que sur la chambre d\'un client actuellement en séjour.']);
        }

        return $stay;
    }
}
