<?php

namespace App\Models;

use App\Enums\Department;
use App\Enums\PricingMode;
use App\Exceptions\DeletionBlocked;
use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A tax or fee configured by the manager (Configuration → Taxes et frais, client request
 * 2026-12-16), **added on top of the price**: a percentage of the amount after discount, or a
 * fixed amount per invoice, per unit (hour, day, night, séjour) or per person and per unit.
 *
 * Only active taxes are taken by new files. A file keeps a snapshot of its taxes (rules(), stored
 * in reservations.tax_rules) and its invoice the computed lines: editing, deactivating or deleting
 * a tax never changes an existing invoice. The amounts are computed by App\Support\Taxes only.
 */
class Tax extends Model
{
    use Audited;

    public const PERCENT = 'pourcentage';

    public const FIXED = 'montant';

    public const PER_INVOICE = 'facture';

    public const PER_UNIT = 'unite';

    public const PER_PERSON_UNIT = 'personne_unite';

    public const CALCULATIONS = [self::PERCENT => 'Pourcentage', self::FIXED => 'Montant fixe'];

    public const BASES = [
        self::PER_INVOICE => 'par facture',
        self::PER_UNIT => 'par unité (heure, journée, nuit, séjour)',
        self::PER_PERSON_UNIT => 'par personne et par unité',
    ];

    /** Bases counting units / people only make sense for accommodation (sales: percentage or per invoice). */
    public const UNIT_BASES = [self::PER_UNIT, self::PER_PERSON_UNIT];

    protected $fillable = [
        'name',
        'description',
        'calculation',
        'value',
        'base',
        'departments',
        'modes',
        'position',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'departments' => 'array',
            'modes' => 'array',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function auditFields(): array
    {
        return [
            'name' => 'Libellé', 'description' => 'Description', 'calculation' => 'Calcul', 'value' => 'Valeur',
            'base' => 'Base', 'departments' => 'Services', 'modes' => 'Formules', 'is_active' => 'Active',
        ];
    }

    public function auditKey(): string
    {
        return 'tax';
    }

    public function auditCategory(): string
    {
        return 'configuration';
    }

    public function auditName(): string
    {
        return 'taxe « '.$this->name.' »';
    }

    protected static function booted(): void
    {
        // Kept for the history: a tax already billed is deactivated, never deleted.
        static::deleting(function (Tax $tax) {
            if ($tax->isUsed()) {
                throw new DeletionBlocked("La taxe « {$tax->name} » figure déjà sur des factures : désactivez-la plutôt (les factures existantes ne changent pas).");
            }
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }

    /** Some file already carries it (its snapshot keeps the tax id). */
    public function isUsed(): bool
    {
        // Snapshots are written by json_encode (no spaces): {"id":5,"name":…}.
        $needle = '%"id":'.(int) $this->id.',%';

        return Reservation::query()->whereNotNull('tax_rules')->whereRaw('CAST(tax_rules AS TEXT) LIKE ?', [$needle])->exists()
            || Sale::query()->whereNotNull('tax_rules')->whereRaw('CAST(tax_rules AS TEXT) LIKE ?', [$needle])->exists();
    }

    public function appliesTo(Department $department, ?PricingMode $mode = null): bool
    {
        if (! in_array($department->value, (array) $this->departments, true)) {
            return false;
        }

        return $mode === null || empty($this->modes) || in_array($mode->value, (array) $this->modes, true);
    }

    /**
     * The definition a file keeps (its snapshot): never read from input.
     *
     * @return array{id: int, name: string, calculation: string, value: string, base: ?string}
     */
    public function rule(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'calculation' => (string) $this->calculation,
            'value' => bcadd((string) $this->value, '0', 2),
            'base' => $this->calculation === self::FIXED ? ($this->base ?: self::PER_INVOICE) : null,
        ];
    }

    /**
     * The active taxes of a service (and formula, for accommodation), in their order: what a new
     * file of that kind takes.
     *
     * @return list<array{id: int, name: string, calculation: string, value: string, base: ?string}>
     */
    public static function rulesFor(Department $department, ?PricingMode $mode = null): array
    {
        return static::query()->active()->ordered()->get()
            ->filter(fn (Tax $tax) => $tax->appliesTo($department, $mode))
            ->map(fn (Tax $tax) => $tax->rule())
            ->values()
            ->all();
    }

    /** Some active tax applies to that service (the website then says « hors taxes »). */
    public static function anyActiveFor(Department $department): bool
    {
        return static::query()->active()->get()->contains(fn (Tax $tax) => $tax->appliesTo($department));
    }

    /**
     * Active accommodation taxes for the live previews (admin.js): each rule with its formulas
     * (`modes`: null = every formula). Display only — the server recomputes.
     *
     * @return list<array<string, mixed>>
     */
    public static function previewRules(Department $department = Department::Hebergement): array
    {
        return static::query()->active()->ordered()->get()
            ->filter(fn (Tax $tax) => $tax->appliesTo($department))
            ->map(fn (Tax $tax) => $tax->rule() + ['modes' => empty($tax->modes) ? null : array_values((array) $tax->modes)])
            ->values()
            ->all();
    }

    public function modesLabel(): string
    {
        if (empty($this->modes)) {
            return 'Toutes les formules';
        }

        return collect(PricingMode::cases())
            ->filter(fn (PricingMode $mode) => in_array($mode->value, (array) $this->modes, true))
            ->map->getLabel()
            ->implode(', ');
    }

    public function departmentsLabel(): string
    {
        return collect((array) $this->departments)
            ->map(fn ($value) => Department::tryFrom((string) $value)?->getLabel())
            ->filter()
            ->implode(', ');
    }

    public function calculationLabel(): string
    {
        if ($this->calculation === self::PERCENT) {
            return rtrim(rtrim(number_format((float) $this->value, 2, ',', ' '), '0'), ',').' %';
        }

        return number_format((float) $this->value, 0, ',', ' ').' FCFA '.(self::BASES[$this->base ?: self::PER_INVOICE] ?? '');
    }
}
