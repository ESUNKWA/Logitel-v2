<?php

namespace App\Models;

use App\Models\Concerns\RecordsCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One round ordered on a customer's note (client request, 2026-11-28): to serve → served, or
 * cancelled (only while not served and not cashed). Billed through one sale per service
 * (`sales.tab_order_id`): food at the restaurant, drinks at the bar, at the price of the moment.
 */
class TabOrder extends Model
{
    use RecordsCreator;

    public const STATUS_TO_SERVE = 'a_servir';

    public const STATUS_SERVED = 'servie';

    public const STATUS_CANCELLED = 'annulee';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'served_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function tab(): BelongsTo
    {
        return $this->belongsTo(OrderTab::class, 'order_tab_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(User::class, 'served_by');
    }

    public function isToServe(): bool
    {
        return $this->status === self::STATUS_TO_SERVE;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** Total of its valid sales (FCFA). */
    public function total(): float
    {
        return (float) $this->sales->where('status', Sale::STATUS_VALID)->sum('total_amount');
    }

    public function markServed(User $by): void
    {
        DB::transaction(function () use ($by) {
            $order = static::query()->lockForUpdate()->findOrFail($this->id);
            if ($order->status !== self::STATUS_TO_SERVE) {
                throw ValidationException::withMessages(['order' => 'Cette commande n\'est plus à servir.']);
            }
            $order->forceFill(['status' => self::STATUS_SERVED, 'served_at' => now(), 'served_by' => $by->id])->save();
            $this->setRawAttributes($order->getAttributes(), true);
        });
    }

    /** A mistake: only while not served and nothing cashed on it; its sales are cancelled. */
    public function cancel(User $by): void
    {
        DB::transaction(function () use ($by) {
            $order = static::query()->lockForUpdate()->with('sales.invoice')->findOrFail($this->id);
            if ($order->status !== self::STATUS_TO_SERVE) {
                throw ValidationException::withMessages(['order' => 'Seule une commande pas encore servie peut être annulée.']);
            }
            foreach ($order->sales as $sale) {
                if (! $sale->isCancelled()) {
                    $sale->cancel($by, 'Commande annulée (note « '.$order->tab?->label.' »)');
                }
            }
            $order->forceFill(['status' => self::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
            $this->setRawAttributes($order->getAttributes(), true);
        });
    }
}
