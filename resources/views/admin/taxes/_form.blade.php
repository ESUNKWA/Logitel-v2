@csrf
@php
    $calculation = old('calculation', $tax->calculation ?? \App\Models\Tax::PERCENT);
    $selectedDepartments = (array) old('departments', $tax->departments ?? ['hebergement']);
    $selectedModes = (array) old('modes', $tax->modes ?? []);
    $value = old('value', $tax->exists ? rtrim(rtrim(number_format((float) $tax->value, 2, ',', ''), '0'), ',') : '');
@endphp

<div class="row g-3">
    <div class="col-md-6">
        <label class="form-label" for="name">Libellé <span class="text-danger">*</span></label>
        <input type="text" class="form-control @error('name') is-invalid @enderror" id="name" name="name" maxlength="100" value="{{ old('name', $tax->name) }}" placeholder="Ex. Taxe de séjour" required>
        <div class="form-text">Imprimé sur la facture et le reçu.</div>
        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="position">Ordre</label>
        <input type="number" min="0" max="999" class="form-control" id="position" name="position" value="{{ old('position', $tax->position ?? 0) }}">
    </div>
    <div class="col-6 col-md-3 d-flex align-items-end">
        <div class="form-check mb-2">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" class="form-check-input" id="is_active" name="is_active" value="1" @checked(old('is_active', $tax->is_active ?? true))>
            <label class="form-check-label" for="is_active">Active</label>
        </div>
    </div>
    <div class="col-12">
        <label class="form-label" for="description">Description</label>
        <textarea class="form-control @error('description') is-invalid @enderror" id="description" name="description" rows="2" maxlength="500" placeholder="Ex. Taxe communale reversée chaque mois">{{ old('description', $tax->description) }}</textarea>
        @error('description')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
</div>

<h6 class="mt-4 mb-2">Calcul</h6>
<div class="row g-3 align-items-start">
    <div class="col-md-4">
        <div class="btn-group w-100" role="group" aria-label="Mode de calcul">
            @foreach (\App\Models\Tax::CALCULATIONS as $key => $label)
                <input type="radio" class="btn-check" name="calculation" id="calc-{{ $key }}" value="{{ $key }}" @checked($calculation === $key) data-tax-calculation>
                <label class="btn btn-outline-primary" for="calc-{{ $key }}">{{ $label }}</label>
            @endforeach
        </div>
        @error('calculation')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-3">
        <label class="form-label visually-hidden" for="value">Valeur</label>
        <div class="input-group">
            <input type="text" inputmode="decimal" class="form-control @error('value') is-invalid @enderror" id="value" name="value" value="{{ $value }}" placeholder="Valeur" required>
            <span class="input-group-text" data-tax-unit>{{ $calculation === \App\Models\Tax::PERCENT ? '%' : 'FCFA' }}</span>
            @error('value')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
    </div>
    <div class="col-md-5" data-tax-base @if ($calculation !== \App\Models\Tax::FIXED) hidden @endif>
        <label class="form-label visually-hidden" for="base">Base du montant fixe</label>
        <select class="form-select @error('base') is-invalid @enderror" id="base" name="base" data-no-search>
            @foreach (\App\Models\Tax::BASES as $key => $label)
                <option value="{{ $key }}" @selected(old('base', $tax->base ?? \App\Models\Tax::PER_INVOICE) === $key)>{{ ucfirst($label) }}</option>
            @endforeach
        </select>
        @error('base')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
</div>
<p class="form-text mb-0">Un pourcentage porte sur le montant après remise. Un montant fixe n'est jamais réduit par une remise ; « par personne » compte les adultes et les enfants du dossier.</p>

<h6 class="mt-4 mb-2">Services concernés</h6>
<div class="amenity-grid">
    <input type="checkbox" class="btn-check" id="tax-dep-hebergement" name="departments[]" value="hebergement" @checked(in_array('hebergement', $selectedDepartments, true))>
    <label class="amenity-chip" for="tax-dep-hebergement"><i class="far {{ \App\Enums\Department::Hebergement->icon() }}"></i> {{ \App\Enums\Department::Hebergement->getLabel() }}</label>
    @foreach (\App\Enums\Department::offeredSalesServices() as $service)
        <input type="checkbox" class="btn-check" id="tax-dep-{{ $service->value }}" name="departments[]" value="{{ $service->value }}" @checked(in_array($service->value, $selectedDepartments, true))>
        <label class="amenity-chip" for="tax-dep-{{ $service->value }}"><i class="far {{ $service->icon() }}"></i> {{ $service->getLabel() }}</label>
    @endforeach
</div>
<p class="form-text mb-0">Ventes et salles : un pourcentage ou un montant fixe « par facture » (chaque vente a sa facture ; une commande du restaurant ou du bar en compte une par service).</p>
@error('departments')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
@error('departments.*')<div class="text-danger small mt-1">{{ $message }}</div>@enderror

<h6 class="mt-4 mb-1">Formules (hébergement)</h6>
<p class="text-muted small mb-2">Sans formule cochée : toutes les formules.</p>
<div class="amenity-grid">
    @foreach (\App\Enums\PricingMode::cases() as $mode)
        <input type="checkbox" class="btn-check" id="tax-mode-{{ $mode->value }}" name="modes[]" value="{{ $mode->value }}" @checked(in_array($mode->value, $selectedModes, true))>
        <label class="amenity-chip" for="tax-mode-{{ $mode->value }}"><i class="fas {{ $mode->icon() }}"></i> {{ $mode->getLabel() }}</label>
    @endforeach
</div>
@error('modes.*')<div class="text-danger small mt-1">{{ $message }}</div>@enderror

<div class="alert alert-light border mt-4 mb-0 small">
    <i class="far fa-info-circle"></i> La taxe <strong>s'ajoute au prix</strong> des affectations, réservations, ventes et réservations de salle enregistrées ensuite (aperçu, facture, reçu).
    Un dossier garde les taxes en vigueur à sa création, même s'il est prolongé : modifier ou désactiver une taxe ne change jamais une facture déjà établie.
</div>

<div class="mt-4">
    <button type="submit" class="btn btn-primary">Enregistrer</button>
    <a href="{{ route('admin.taxes.index') }}" class="btn btn-outline-secondary">Annuler</a>
</div>
