{{-- One requested line of a group booking: room type × number of rooms, arrival, duration.
     $index ('__INDEX__' in the template), $line (old input or defaults), $roomTypes. --}}
<div class="group-line row g-2 align-items-end" data-group-line>
    <div class="col-12 col-md-4">
        <label class="form-label small mb-1">Type de chambre</label>
        <select class="form-select" name="lines[{{ $index }}][room_type_id]" data-field="room_type_id" required>
            <option value="">Choisissez un type</option>
            @foreach ($roomTypes as $type)
                <option value="{{ $type->id }}" @selected((string) ($line['room_type_id'] ?? '') === (string) $type->id)
                    data-hint="{{ \App\Enums\PricingMode::ratesSummary($type) }} · {{ (int) $type->capacity_adults }} adulte{{ (int) $type->capacity_adults > 1 ? 's' : '' }} max."
                    @foreach (\App\Enums\PricingMode::rated() as $case) data-{{ $case->value }}="{{ $case->rateFor($type) !== null ? '1' : '' }}"@endforeach>{{ $type->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1">Nombre de chambres</label>
        <input type="number" min="1" max="{{ \App\Support\GroupBooking::MAX_PER_LINE }}" class="form-control" name="lines[{{ $index }}][quantity]" value="{{ $line['quantity'] ?? 1 }}" data-field="quantity" required>
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1">Date d'arrivée</label>
        <input type="date" class="form-control" name="lines[{{ $index }}][arrival_date]" value="{{ $line['arrival_date'] ?? '' }}" data-field="arrival_date" required>
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1">Heure d'arrivée</label>
        <input type="time" class="form-control" name="lines[{{ $index }}][arrival_time]" value="{{ $line['arrival_time'] ?? '' }}" data-field="arrival_time" required>
    </div>
    <div class="col-4 col-md-1">
        <label class="form-label small mb-1" data-group-unit>Durée</label>
        <input type="number" min="1" max="365" class="form-control" name="lines[{{ $index }}][duration]" value="{{ $line['duration'] ?? 1 }}" data-field="duration" required>
    </div>
    <div class="col-2 col-md-1 text-end">
        <button type="button" class="btn btn-outline-danger" data-remove-group-line title="Retirer cette ligne" aria-label="Retirer cette ligne"><i class="far fa-trash-alt"></i></button>
    </div>
</div>
