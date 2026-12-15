(function () {
    'use strict';

    // Sidebar toggle (mobile)
    var toggle = document.getElementById('sidebarToggle');
    var sidebar = document.querySelector('.admin-sidebar');
    if (toggle && sidebar) {
        toggle.addEventListener('click', function () {
            sidebar.classList.toggle('is-open');
        });
    }

    // --- Stay pricing helpers (mirror App\Enums\PricingMode; the server recomputes everything) ---
    var RATE_KEYS = { heure: 'hourlyRate', journee: 'dayRate', nuitee: 'nightRate', sejour: 'stayRate' };

    var pad = function (n) { return (n < 10 ? '0' : '') + n; };

    var formatDateTime = function (d) {
        return pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + '/' + d.getFullYear() + ' à ' + pad(d.getHours()) + 'h' + pad(d.getMinutes());
    };

    var formatAmount = function (n) {
        return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' FCFA';
    };

    // --- Money inputs ([data-money], FCFA, whole numbers): thousands separators while typing
    // ("150 000"). Always read them with moneyValue() and write them with setMoney(); the server
    // strips the spaces (App\Http\Middleware\NormalizeMoneyInputs).
    var groupDigits = function (digits) { return digits.replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };

    var moneyDigits = function (value) {
        return String(value).replace(/[.,]\d{1,2}$/, '').replace(/\D/g, '').replace(/^0+(?=\d)/, '');
    };

    var moneyValue = function (input) {
        var digits = moneyDigits(input.value);
        return digits === '' ? 0 : parseInt(digits, 10);
    };

    var setMoney = function (input, n) {
        input.value = n === '' || n === null || n === undefined || isNaN(n) ? '' : groupDigits(String(Math.round(n)));
    };

    var formatMoneyInput = function (input) {
        var caret = input.selectionStart === null ? input.value.length : input.selectionStart;
        var digitsBefore = input.value.slice(0, caret).replace(/\D/g, '').length;
        var formatted = groupDigits(moneyDigits(input.value));
        if (formatted === input.value) {
            return;
        }
        input.value = formatted;
        if (document.activeElement === input) {
            var pos = 0;
            for (var seen = 0; pos < formatted.length && seen < digitsBefore; pos++) {
                if (/\d/.test(formatted.charAt(pos))) {
                    seen++;
                }
            }
            input.setSelectionRange(pos, pos);
        }
    };

    // Capture phase: the value is formatted before any other "input" handler reads it.
    document.addEventListener('input', function (event) {
        if (event.target.matches && event.target.matches('[data-money]')) {
            formatMoneyInput(event.target);
        }
    }, true);
    document.querySelectorAll('[data-money]').forEach(formatMoneyInput);

    // « 12:00 » → « 12h00 ».
    var clockLabel = function (time) {
        return String(time || '').slice(0, 5).replace(':', 'h');
    };

    var unitLabels = function (mode, config) {
        return {
            heure: { duration: "Nombre d'heures", rate: '/ heure' },
            journee: { duration: 'Journées de ' + config.dayHours + ' h', rate: '/ journée' },
            nuitee: { duration: 'Nombre de nuits', rate: '/ nuit' },
            sejour: config.stayUntil
                ? { duration: 'Nombre de séjours (sortie à ' + clockLabel(config.stayUntil) + ')', rate: '/ séjour' }
                : { duration: 'Périodes de ' + config.stayHours + ' h', rate: '/ ' + config.stayHours + ' h' },
        }[mode];
    };

    // Séjour button label for a room type: « Séjour (jusqu'à 12h00) » when it ends the next day at
    // a fixed time (data-stay-until), else « Séjour (N h) ». Only the label's text after its icon
    // changes (the markup stays the server's).
    var applyStayLabel = function (scope, stayUntil, stayHours) {
        if (!scope) {
            return;
        }
        scope.querySelectorAll('input[type="radio"][value="sejour"]').forEach(function (radio) {
            var label = radio.id ? scope.querySelector('label[for="' + radio.id + '"]') : null;
            var text = label ? label.lastChild : null;
            if (text && text.nodeType === 3) {
                text.textContent = ' ' + (stayUntil ? "Séjour (jusqu'à " + clockLabel(stayUntil) + ')' : 'Séjour (' + stayHours + ' h)');
            }
        });
    };

    // Departure for an arrival "now" (affectation), same rules as PricingMode::end().
    var departureFor = function (mode, start, duration, config) {
        var end = new Date(start.getTime());
        if (mode === 'heure') {
            end.setHours(end.getHours() + duration);
        } else if (mode === 'journee') {
            end.setHours(end.getHours() + duration * config.dayHours);
        } else if (mode === 'sejour' && config.stayUntil) {
            // Séjour ending the next day at a fixed time: that time N days after the arrival's date.
            var fixed = String(config.stayUntil).split(':');
            end.setHours(0, 0, 0, 0);
            end.setDate(end.getDate() + duration);
            end.setHours(parseInt(fixed[0], 10), parseInt(fixed[1], 10));
        } else if (mode === 'sejour') {
            end.setHours(end.getHours() + duration * config.stayHours);
        } else {
            var until = config.nightUntil.split(':');
            var beforeNoon = pad(start.getHours()) + ':' + pad(start.getMinutes()) < config.nightUntil;
            end.setHours(0, 0, 0, 0);
            end.setDate(end.getDate() + (beforeNoon ? duration - 1 : duration));
            end.setHours(parseInt(until[0], 10), parseInt(until[1], 10));
        }
        return end;
    };

    // --- Discount ("remise", [data-discount]): amount in FCFA or percentage of the subtotal.
    // Same rule as Reservation::discountFor(): capped at the subtotal, percentage rounded to the franc.
    var discountAmount = function (scope, subtotal) {
        var box = scope ? scope.querySelector('[data-discount]') : null;
        if (!box || subtotal <= 0) {
            return 0;
        }
        var value = moneyValue(box.querySelector('[data-discount-value]'));
        var amount = box.querySelector('[data-discount-type]').value === 'pourcentage'
            ? Math.round(subtotal * Math.min(value, 100) / 100)
            : value;
        return Math.max(0, Math.min(amount, subtotal));
    };

    // The server refuses these (typo protection); the preview says so instead of showing 0 FCFA.
    var discountTooHigh = function (scope, subtotal) {
        var box = scope ? scope.querySelector('[data-discount]') : null;
        if (!box) {
            return false;
        }
        var value = moneyValue(box.querySelector('[data-discount-value]'));
        return box.querySelector('[data-discount-type]').value === 'pourcentage' ? value > 100 : value > subtotal;
    };

    // "Total : 15 000 FCFA", or "Sous-total 15 000 FCFA − remise 1 500 FCFA = Total : 13 500 FCFA".
    // Writes « lead + Total : X » into el, the amount to pay in its own span (.assign-pay__amount,
    // coloured like the chosen mode by admin.css — client request, 2026-10-25). textContent only.
    // « … + taxes 1 600 FCFA = Total : … » when the file takes taxes (client request, 2026-12-16).
    var renderTotal = function (el, lead, subtotal, discount, tooHigh, tax) {
        tax = tax || 0;
        var net = tooHigh ? subtotal : subtotal - discount;
        var parts = !tooHigh && discount > 0
            ? 'Sous-total ' + formatAmount(subtotal) + ' − remise ' + formatAmount(discount)
            : '';
        if (tax > 0) {
            parts += (parts ? '' : 'Prix ' + formatAmount(net)) + ' + taxes ' + formatAmount(tax);
        }
        el.textContent = lead + (parts ? parts + ' = ' : '') + 'Total : ';
        var amount = document.createElement('span');
        amount.className = 'assign-pay__amount';
        amount.textContent = formatAmount(net + tax);
        el.appendChild(amount);
        if (tooHigh) {
            el.appendChild(document.createTextNode(' — ⚠ la remise dépasse le montant du séjour'));
        }
    };

    // --- Taxes ([data-tax-rules], Configuration → Taxes et frais): same rule as App\Support\Taxes —
    // a percentage of the amount after discount (rounded to the franc), a fixed amount per invoice,
    // per unit or per person and per unit. Display only: the server recomputes.
    var parseRules = function (json) {
        try {
            var rules = JSON.parse(json || '[]');
            return Array.isArray(rules) ? rules : [];
        } catch (e) {
            return [];
        }
    };
    var taxAmount = function (rules, mode, net, units, people) {
        units = Math.max(1, units || 1);
        people = Math.max(1, people || 1);
        if (!(net > 0)) {
            return 0; // nothing to pay, no tax (App\Support\Taxes::lines)
        }
        return rules.reduce(function (sum, rule) {
            if (!rule || (Array.isArray(rule.modes) && rule.modes.indexOf(mode) === -1)) {
                return sum;
            }
            var value = parseFloat(rule.value) || 0;
            if (rule.calculation === 'pourcentage') {
                return sum + Math.round(net * value / 100);
            }
            var quantity = rule.base === 'unite' ? units : (rule.base === 'personne_unite' ? units * people : 1);
            return sum + value * quantity;
        }, 0);
    };
    // Shared with the sale / room-booking previews further down (no mode: every rule applies).
    window.ekTaxes = { parse: parseRules, amount: taxAmount };
    var occupantsIn = function (scope) {
        var adults = scope ? scope.querySelector('[name="adults"]') : null;
        var children = scope ? scope.querySelector('[name="children"]') : null;
        return (parseInt(adults && adults.value, 10) || 0) + (parseInt(children && children.value, 10) || 0);
    };

    var bindDiscount = function (scope, refresh) {
        var box = scope ? scope.querySelector('[data-discount]') : null;
        if (box) {
            box.querySelector('[data-discount-value]').addEventListener('input', refresh);
            box.querySelector('[data-discount-type]').addEventListener('change', refresh);
        }
    };

    // --- Room assignment modal (room board) ---
    // Each clickable room card carries data-assign-url / data-room-number / data-room-type and
    // data-hourly-rate / data-night-rate / data-stay-rate (empty = mode not offered for the type).
    // The same stay form also lives outside a modal, on the page validating a guest's request
    // ([data-stay-standalone], which carries the room type's rates like a room card does).
    var assignModal = document.getElementById('assignRoomModal');
    var stayScope = assignModal || document.querySelector('[data-stay-standalone]');
    var stayForm = stayScope ? stayScope.querySelector('[data-stay-form]') : null;
    var currentCard = assignModal ? null : stayScope;

    // « Entrée » ([data-entry-time], above « Départ prévu »): the stay starts when the form is
    // saved, so it follows the current minute (display only — the server uses its own time).
    var refreshEntryTime = function () {
        if (!stayForm) {
            return;
        }
        stayForm.querySelectorAll('[data-entry-time]').forEach(function (el) {
            el.textContent = formatDateTime(new Date());
        });
    };
    if (stayForm && stayForm.querySelector('[data-entry-time]')) {
        window.setInterval(refreshEntryTime, 15000);
    }

    var refreshStayPreview = function () {
        if (!stayForm) {
            return;
        }
        refreshEntryTime();
        var config = {
            nightUntil: stayForm.dataset.nightUntil,
            stayHours: parseInt(stayForm.dataset.stayHours, 10),
            dayHours: parseInt(stayForm.dataset.dayHours, 10),
            stayUntil: currentCard ? (currentCard.dataset.stayUntil || '') : '',
        };
        var checked = stayForm.querySelector('[data-mode-option]:checked');
        var durationInput = stayForm.querySelector('[data-duration-input]');
        var rateInput = stayForm.querySelector('[data-unit-rate-input]');
        var preview = stayForm.querySelector('[data-stay-preview]');

        if (!checked) {
            preview.textContent = 'Choisissez un mode.';
            renderPerksHint(stayForm.querySelector('[data-perks-hint]'), null, null);
            return;
        }

        toggleNegotiated(checked.value === 'negocie');

        // « Tarif négocié » (2026-12-05): the agreed price for the whole stay and the agreed
        // departure, typed by the réception — no rate, duration, forfait or included perk.
        if (checked.value === 'negocie') {
            var priceInput = stayForm.querySelector('[data-negotiated-price]');
            var outInput = stayForm.querySelector('[data-negotiated-check-out]');
            var agreed = priceInput ? moneyValue(priceInput) : 0;
            var out = outInput && outInput.value ? new Date(outInput.value) : null;
            var negotiatedTooHigh = discountTooHigh(stayScope, agreed);
            var negotiatedDiscount = negotiatedTooHigh ? 0 : discountAmount(stayScope, agreed);
            renderForfaitHint(checked.value, 1);
            renderPerksHint(stayForm.querySelector('[data-perks-hint]'), null, null);
            var negotiatedTax = taxAmount(parseRules(stayForm.dataset.taxRules), 'negocie', agreed - negotiatedDiscount, 1, occupantsIn(stayForm));
            renderTotal(preview, (out && !isNaN(out.getTime()) ? 'Sortie convenue : ' + formatDateTime(out) : 'Saisissez la sortie convenue') + ' — Tarif négocié — ',
                agreed, negotiatedDiscount, negotiatedTooHigh, negotiatedTax);
            var negotiatedPayments = stayScope.querySelector('[data-payment-lines]');
            if (negotiatedPayments && negotiatedPayments.paymentLines) {
                negotiatedPayments.paymentLines.setDue(agreed - negotiatedDiscount + negotiatedTax);
            }
            return;
        }

        var labels = unitLabels(checked.value, config);
        stayForm.querySelector('[data-duration-label]').textContent = labels.duration;
        stayForm.querySelector('[data-rate-unit]').textContent = labels.rate;

        var duration = Math.max(1, parseInt(durationInput.value, 10) || 1);
        var rate = moneyValue(rateInput);
        var departure = departureFor(checked.value, new Date(), duration, config);
        var normal = rate * duration;
        // Forfait of the day for this exact duration, when cheaper (same rule as SpecialRate::best()).
        var forfait = forfaitFor(currentCard, checked.value, duration);
        var subtotal = forfait !== null && forfait < normal ? forfait : normal;
        var tooHigh = discountTooHigh(stayScope, subtotal);
        var discount = tooHigh ? 0 : discountAmount(stayScope, subtotal);

        var tax = taxAmount(parseRules(stayForm.dataset.taxRules), checked.value, subtotal - discount, duration, occupantsIn(stayForm));
        renderTotal(preview, 'Départ prévu : ' + formatDateTime(departure) + ' — '
            + (subtotal < normal ? 'Forfait : ' + formatAmount(subtotal) + ' au lieu de ' + formatAmount(normal) + ' — ' : ''),
            subtotal, discount, tooHigh, tax);
        renderForfaitHint(checked.value, duration);
        renderPerksHint(stayForm.querySelector('[data-perks-hint]'), currentCard, checked.value);

        var paymentBox = stayScope.querySelector('[data-payment-lines]');
        if (paymentBox && paymentBox.paymentLines) {
            paymentBox.paymentLines.setDue(subtotal - discount + tax);
        }
    };

    // Forfaits ("2 heures = 5 000 FCFA") of the day for the card's room type: data-forfaits =
    // {"heure": {"2": 5000}} (only those cheaper than the normal price, built by the server).
    // Included perks (Configuration → Avantages inclus): « Inclus : A, B » for the chosen mode,
    // from a data-perks JSON {mode: [labels]} on the room card / room type option. Display only:
    // the server snapshots them on save. textContent only.
    var renderPerksHint = function (hint, source, mode) {
        if (!hint) {
            return;
        }
        var menu = {};
        try {
            menu = source && source.dataset.perks ? (JSON.parse(source.dataset.perks) || {}) : {};
        } catch (e) {
            menu = {};
        }
        var labels = mode && Array.isArray(menu[mode]) ? menu[mode] : [];
        hint.textContent = '';
        hint.hidden = labels.length === 0;
        if (!labels.length) {
            return;
        }
        var icon = document.createElement('i');
        icon.className = 'far fa-gift';
        icon.setAttribute('aria-hidden', 'true');
        var title = document.createElement('strong');
        title.textContent = ' Inclus : ';
        hint.appendChild(icon);
        hint.appendChild(title);
        hint.appendChild(document.createTextNode(labels.join(', ')));
    };

    var forfaitsOf = function (card) {
        if (!card || !card.dataset.forfaits) {
            return {};
        }
        try {
            return JSON.parse(card.dataset.forfaits) || {};
        } catch (e) {
            return {};
        }
    };

    var forfaitFor = function (card, mode, duration) {
        var menu = forfaitsOf(card)[mode] || {};
        return Object.prototype.hasOwnProperty.call(menu, String(duration)) ? parseFloat(menu[String(duration)]) : null;
    };

    var FORFAIT_UNITS = { heure: ['heure', 'heures'], journee: ['journée', 'journées'], nuitee: ['nuit', 'nuits'], sejour: ['période', 'périodes'] };

    // Under the duration: the mode's forfaits as buttons that set the duration.
    var renderForfaitHint = function (mode, duration) {
        var hint = stayForm ? stayForm.querySelector('[data-forfait-hint]') : null;
        if (!hint) {
            return;
        }
        var menu = forfaitsOf(currentCard)[mode] || {};
        var durations = Object.keys(menu).map(Number).sort(function (a, b) { return a - b; });
        hint.textContent = '';
        hint.hidden = durations.length === 0;
        if (!durations.length) {
            return;
        }
        var title = document.createElement('span');
        title.className = 'forfait-hint__title';
        title.textContent = 'Forfaits du jour :';
        hint.appendChild(title);
        durations.forEach(function (d) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'forfait-hint__item' + (d === duration ? ' is-active' : '');
            var units = mode === 'sejour' && currentCard && currentCard.dataset.stayUntil ? ['séjour', 'séjours'] : FORFAIT_UNITS[mode];
            button.textContent = d + ' ' + units[d > 1 ? 1 : 0] + ' = ' + formatAmount(menu[String(d)]);
            button.addEventListener('click', function () {
                stayForm.querySelector('[data-duration-input]').value = d;
                refreshStayPreview();
            });
            hint.appendChild(button);
        });
    };

    // Shows the « Tarif négocié » fields (and hides duration and rate), or the reverse; only the
    // shown fields are required.
    var toggleNegotiated = function (on) {
        if (!stayForm) {
            return;
        }
        var box = stayForm.querySelector('[data-negotiated-fields]');
        if (box) {
            box.hidden = !on;
            // Price and departure are required; the reason is optional (client request, 2026-12-05).
            box.querySelectorAll('[data-negotiated-price], [data-negotiated-check-out]').forEach(function (input) { input.required = on; });
        }
        stayForm.querySelectorAll('[data-rated-only]').forEach(function (el) { el.hidden = on; });
        var duration = stayForm.querySelector('[data-duration-input]');
        if (duration) {
            duration.required = !on;
        }
    };

    var selectMode = function (radio) {
        radio.checked = true;
        var rateInput = stayForm.querySelector('[data-unit-rate-input]');
        if (currentCard && radio.value !== 'negocie') {
            var rate = currentCard.dataset[RATE_KEYS[radio.value]];
            setMoney(rateInput, rate ? parseFloat(rate) : ''); // FCFA: no decimals
        }
        refreshStayPreview();
    };

    if (stayForm) {
        stayForm.querySelectorAll('[data-mode-option]').forEach(function (radio) {
            radio.addEventListener('change', function () { selectMode(radio); });
        });
        stayForm.querySelector('[data-duration-input]').addEventListener('input', refreshStayPreview);
        stayForm.querySelectorAll('[data-negotiated-price], [data-negotiated-check-out]').forEach(function (input) {
            input.addEventListener('input', refreshStayPreview);
            input.addEventListener('change', refreshStayPreview);
        });
        bindDiscount(stayScope, refreshStayPreview);
        // « par personne » taxes follow the occupants.
        stayForm.querySelectorAll('[name="adults"], [name="children"]').forEach(function (input) {
            input.addEventListener('input', refreshStayPreview);
        });
    }

    // restore = true when reopening after a failed submission: the fields already hold the user's
    // input (old values rendered by the server), so nothing is reset.
    var openAssignModal = function (card, restore) {
        if (!assignModal) {
            return;
        }
        currentCard = card;
        var stayFormOfModal = assignModal.querySelector('[data-stay-form]');
        applyStayLabel(assignModal, card.dataset.stayUntil || '', stayFormOfModal ? stayFormOfModal.dataset.stayHours : 24);

        var form = assignModal.querySelector('form');
        form.action = card.dataset.assignUrl;
        var roomIdInput = form.querySelector('[data-assign-room-id]');
        if (roomIdInput) {
            roomIdInput.value = card.dataset.roomId;
        }

        var assignPayments = assignModal.querySelector('[data-payment-lines]');
        if (!restore && assignPayments && assignPayments.paymentLines) {
            assignPayments.paymentLines.reset();
        }

        // A new room starts without a discount (after a failed submission it's kept).
        var discountBox = assignModal.querySelector('[data-discount]');
        // « Tarif négocié »: empty for a new room; the departure can't be before now.
        var negotiatedBox = assignModal.querySelector('[data-negotiated-fields]');
        if (negotiatedBox) {
            if (!restore) {
                negotiatedBox.querySelectorAll('input').forEach(function (input) { input.value = ''; });
            }
            var nowLocal = new Date();
            var outField = negotiatedBox.querySelector('[data-negotiated-check-out]');
            if (outField) {
                outField.min = nowLocal.getFullYear() + '-' + pad(nowLocal.getMonth() + 1) + '-' + pad(nowLocal.getDate()) + 'T' + pad(nowLocal.getHours()) + ':' + pad(nowLocal.getMinutes());
            }
        }

        if (!restore && discountBox) {
            discountBox.querySelector('[data-discount-value]').value = '';
            discountBox.querySelector('[data-discount-type]').value = 'montant';
            discountBox.querySelector('[data-discount-reason]').value = '';
        }

        assignModal.querySelector('[data-room-label]').textContent =
            'Chambre N°' + card.dataset.roomNumber + ' — ' + card.dataset.roomType;

        if (stayForm) {
            var firstEnabled = null;
            var preferred = null;
            var kept = null;

            // Only the modes the room type offers are shown (client request, 2026-10-19) — the
            // others are hidden, not greyed. The nuitée stays selectable before its window: the
            // receptionist may let a guest in at 21h30 (it's then that evening's night).
            stayForm.querySelectorAll('[data-mode-option]').forEach(function (radio) {
                // « Tarif négocié » has no rate: offered whenever its button is there (permission).
                var offered = radio.value === 'negocie' || card.dataset[RATE_KEYS[radio.value]] !== '';
                radio.disabled = !offered;
                var label = stayForm.querySelector('label[for="' + radio.id + '"]');
                if (label) {
                    label.hidden = !offered;
                }
                if (restore && radio.checked && !radio.disabled) {
                    kept = radio;
                }
                radio.checked = false;
                if (!radio.disabled) {
                    firstEnabled = firstEnabled || radio;
                    // « Passage » (formerly « À l'heure ») is preselected at any time of day (client request, 2026-11-13);
                    // a type without an hourly rate starts on its first formula.
                    if (radio.value === 'heure') {
                        preferred = radio;
                    }
                }
            });

            if (kept) {
                selectMode(kept); // keep the submitted mode and duration; the rate is the room type's
            } else {
                stayForm.querySelector('[data-duration-input]').value = 1;
                var initial = preferred || firstEnabled;
                if (initial) {
                    selectMode(initial);
                } else {
                    stayForm.querySelector('[data-unit-rate-input]').value = '';
                    stayForm.querySelector('[data-stay-preview]').textContent =
                        "Aucun tarif n'est défini pour ce type de chambre : renseignez-en un dans Configuration → Types de chambre.";
                }
            }
        }

        var modal = window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(assignModal) : null;
        if (modal) {
            modal.show();
        }
    };

    // Occupied room cards ([data-open-url]): the whole card opens the stay, by mouse or keyboard
    // (client request, 2026-10-25); links inside the card (« Prolonger ») keep their own target.
    document.querySelectorAll('[data-open-url]').forEach(function (card) {
        var open = function () { window.location.href = card.dataset.openUrl; };
        card.addEventListener('click', function (event) {
            if (event.target.closest('a, button, form, input, select, textarea')) {
                return;
            }
            open();
        });
        card.addEventListener('keydown', function (event) {
            if (event.target === card && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                open();
            }
        });
    });

    document.querySelectorAll('[data-assign-room]').forEach(function (card) {
        card.addEventListener('click', function () { openAssignModal(card, false); });
    });

    // --- Client type ([data-client-form]): natural person or company. Fields marked
    // data-client-only="morale" / "physique" only show for that type (they're still submitted;
    // the server ignores company fields for a person).
    document.querySelectorAll('[data-client-form]').forEach(function (form) {
        var apply = function () {
            var checked = form.querySelector('[data-client-type]:checked');
            var type = checked ? checked.value : 'physique';
            form.querySelectorAll('[data-client-only]').forEach(function (el) {
                el.hidden = el.dataset.clientOnly !== type;
            });
        };
        form.querySelectorAll('[data-client-type]').forEach(function (radio) {
            radio.addEventListener('change', apply);
        });
        apply();
    });

    // --- Guest search autocomplete ---
    // Usage: a text <input data-guest-search data-guest-search-url="...">,
    // a hidden <input data-guest-id-input name="guest_id">, and an empty
    // <div data-guest-search-results> right after the text input for suggestions.
    document.querySelectorAll('[data-guest-search]').forEach(function (input) {
        var url = input.dataset.guestSearchUrl;
        var hiddenInput = document.querySelector(input.dataset.guestIdTarget);
        var resultsBox = input.parentElement.querySelector('[data-guest-search-results]');
        var timer = null;

        if (!url || !hiddenInput || !resultsBox) {
            return;
        }

        input.addEventListener('input', function () {
            hiddenInput.value = '';
            var query = input.value.trim();

            clearTimeout(timer);
            if (query.length < 2) {
                resultsBox.innerHTML = '';
                return;
            }

            timer = setTimeout(function () {
                fetch(url + '?q=' + encodeURIComponent(query))
                    .then(function (response) { return response.json(); })
                    .then(function (guests) {
                        resultsBox.innerHTML = '';
                        guests.forEach(function (guest) {
                            var item = document.createElement('button');
                            item.type = 'button';
                            item.className = 'list-group-item list-group-item-action';
                            item.textContent = guest.label;
                            item.addEventListener('click', function () {
                                input.value = guest.label;
                                hiddenInput.value = guest.id;
                                resultsBox.innerHTML = '';
                            });
                            resultsBox.appendChild(item);
                        });
                    });
            }, 250);
        });

        document.addEventListener('click', function (event) {
            if (!input.parentElement.contains(event.target)) {
                resultsBox.innerHTML = '';
            }
        });
    });

    // --- Dynamic room availability select (reservation form) ---
    // Usage: inputs with data-availability-trigger (check_in, and check_out for date-based
    // nuitées or duration for other modes), an optional pricing_mode field, a
    // <select data-room-select name="room_id"> to repopulate, and optionally a rate input
    // with data-rate-target (pre-filled with the room type's rate for the stay's mode).
    var roomSelect = document.querySelector('[data-room-select]');
    var triggers = document.querySelectorAll('[data-availability-trigger]');

    if (roomSelect && triggers.length) {
        var url = roomSelect.dataset.availabilityUrl;
        var excludeId = roomSelect.dataset.excludeReservationId || '';
        var rateInput = document.querySelector('[data-rate-target]');
        var form = roomSelect.form;

        var field = function (name) {
            // For radio groups (pricing_mode), the checked one; otherwise the field itself.
            var el = form.querySelector('[name="' + name + '"]:checked') || form.querySelector('[name="' + name + '"]:not([type="radio"])');
            return el ? el.value : '';
        };

        // A single explanatory option: the list always says what it's waiting for, instead of
        // staying silently empty.
        var roomsMessage = function (text) {
            roomSelect.innerHTML = '';
            var option = document.createElement('option');
            option.value = '';
            option.textContent = text;
            roomSelect.appendChild(option);
        };
        // Line under the list (réservation form): what the list shows / why a room went away.
        var roomHint = form.querySelector('[data-room-hint]');
        // Warnings (« La chambre N°3 — … n'est pas libre pour cette arrivée ») also open a
        // SweetAlert pop-up (client request, 2026-12-10), once per message: changing another field
        // that gives the same answer doesn't pop it again. The line stays under the list.
        var lastAlert = '';
        var hint = function (text, warning, title) {
            if (!roomHint) {
                return;
            }
            roomHint.textContent = text || '';
            roomHint.hidden = !text;
            roomHint.classList.toggle('text-danger', !!warning);

            if (!warning || !text) {
                lastAlert = '';
                return;
            }
            if (text === lastAlert || !window.Swal || typeof window.Swal.fire !== 'function') {
                return;
            }
            lastAlert = text;
            window.Swal.fire({
                icon: 'warning',
                title: title || 'Chambre indisponible',
                text: text, // plain text, never HTML (the room label comes from the server)
                confirmButtonText: 'Compris',
                confirmButtonColor: getComputedStyle(document.documentElement).getPropertyValue('--ek-primary').trim() || '#24396b',
                returnFocus: false,
            }).then(function () {
                roomSelect.focus();
            });
        };
        var requestSeq = 0;

        var refreshRooms = function () {
            var params = new URLSearchParams({
                pricing_mode: field('pricing_mode'),
                exclude_reservation_id: excludeId,
            });
            // Réservation form (client request, 2026-12-10): every room whose type offers the mode,
            // with its rates, listed at once; the arrival then keeps the free ones. The room type
            // follows from the room chosen.
            var withArrival = !!field('check_in') && !!(field('check_out') || field('duration'));
            if (withArrival) {
                params.set('check_in', field('check_in'));
                if (field('check_out')) {
                    params.set('check_out', field('check_out'));
                } else {
                    params.set('duration', field('duration'));
                }
            }

            var seq = ++requestSeq;
            fetch(url + '?' + params.toString(), { headers: { Accept: 'application/json' } })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json();
                })
                .catch(function () {
                    if (seq === requestSeq) {
                        roomsMessage('Impossible de charger les chambres');
                        hint('Vérifiez l\'arrivée et la durée, puis réessayez.', true, 'Chambres non chargées');
                    }
                    return null;
                })
                .then(function (rooms) {
                    // Only the latest request fills the list (an older, slower answer is ignored).
                    if (rooms === null || seq !== requestSeq) {
                        return;
                    }
                    // A form sent back with errors: the room it had (once, on the first load).
                    var oldRoom = roomSelect.dataset.oldRoom || '';
                    delete roomSelect.dataset.oldRoom;
                    var currentValue = roomSelect.value || oldRoom;
                    var currentOption = roomSelect.value && roomSelect.selectedIndex >= 0 ? roomSelect.options[roomSelect.selectedIndex] : null;
                    var currentLabel = currentOption ? currentOption.textContent : 'choisie';
                    // Why the chosen room left the list: its type doesn't offer the mode now checked,
                    // or it isn't free for this arrival.
                    var checkedMode = form.querySelector('[name="pricing_mode"]:checked');
                    var modeLabel = checkedMode && form.querySelector('label[for="' + checkedMode.id + '"]');
                    var lostWhy = function () {
                        var modes = currentOption && currentOption.dataset.modes ? currentOption.dataset.modes.split(',') : null;
                        if (modes && checkedMode && modes.indexOf(checkedMode.value) === -1) {
                            return 'La chambre ' + currentLabel + ' ne propose pas le mode « ' + (modeLabel ? modeLabel.textContent.trim() : checkedMode.value) + ' » : choisissez-en une autre.';
                        }
                        return 'La chambre ' + currentLabel + ' n\'est pas libre pour cette arrivée : choisissez-en une autre.';
                    };

                    if (rooms.length === 0) {
                        roomsMessage(withArrival ? 'Aucune chambre libre à ces dates' : 'Aucune chambre pour ce mode'); // short: fits the list on phones
                        hint(currentOption ? lostWhy() : '', true);
                        roomSelect.dispatchEvent(new CustomEvent('rooms:refreshed'));
                        return;
                    }

                    // From an online booking request: pre-select a room of the requested type.
                    var preferredType = roomSelect.dataset.preferredType || '';
                    var preferred = !currentValue && preferredType && withArrival
                        ? rooms.find(function (room) { return String(room.room_type_id) === preferredType; })
                        : null;
                    var keeps = rooms.some(function (room) { return String(room.id) === currentValue; });
                    // A room chosen in the list (not just the one a sent-back form had) that left it.
                    var lost = !!currentValue && !keeps && (withArrival || !!currentOption);

                    roomSelect.innerHTML = '';
                    // Before the arrival (availability unknown) or when the chosen room was taken:
                    // nothing is picked for the user.
                    if (!withArrival || lost || !keeps) {
                        var placeholder = document.createElement('option');
                        placeholder.value = '';
                        placeholder.textContent = withArrival ? 'Choisissez une chambre libre' : 'Choisissez une chambre';
                        roomSelect.appendChild(placeholder);
                    }
                    rooms.forEach(function (room) {
                        var option = document.createElement('option');
                        option.value = room.id;
                        option.textContent = room.label;
                        option.dataset.rate = room.rate || '';
                        option.dataset.roomTypeId = room.room_type_id || '';
                        option.dataset.hint = room.rates || ''; // second line in the list (select-search.js)
                        option.dataset.modes = (room.modes || []).join(',');
                        if (String(room.id) === currentValue || (preferred && room.id === preferred.id)) {
                            option.selected = true;
                        }
                        roomSelect.appendChild(option);
                    });

                    if (lost) {
                        hint(lostWhy(), true);
                    } else if (!withArrival) {
                        hint('Saisissez la date et l\'heure d\'arrivée : seules les chambres libres resteront dans la liste.');
                    } else {
                        hint(rooms.length + (rooms.length > 1 ? ' chambres libres' : ' chambre libre') + ' pour cette arrivée.');
                    }

                    roomSelect.dispatchEvent(new CustomEvent('rooms:refreshed'));
                    if (preferred) {
                        roomSelect.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
        };

        triggers.forEach(function (trigger) {
            trigger.addEventListener('change', refreshRooms);
        });
        // On load (réservation form): the list with every room and its rates at once.
        if (roomSelect.hasAttribute('data-refresh-on-load')) {
            refreshRooms();
        }

        roomSelect.addEventListener('change', function () {
            var selected = roomSelect.options[roomSelect.selectedIndex];
            if (rateInput && selected && selected.dataset.rate) {
                setMoney(rateInput, parseFloat(selected.dataset.rate));
            }
        });
    }

    // --- End-of-stay alarm (departure time reached) ---
    // Rendered for staff who receive it (#checkoutAlerts: the Réception, never the Gérant). Polls
    // the feed, shows one card per overdue stay and RINGS CONTINUOUSLY (every few seconds) while
    // at least one of them isn't paused, until the stay is checked out or extended. « Couper 5
    // minutes » pauses one stay for everyone. Browsers only allow sound after a user interaction
    // with the page, so the audio context is unlocked on the first click/keypress.
    var alertsBox = document.getElementById('checkoutAlerts');
    var requestsBox = document.getElementById('requestAlerts');

    // Shared by the checkout alarm and the guest-request notification.
    var audioCtx = null;
    var baseTitle = document.title;

    var unlockAudio = function () {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) {
            return;
        }
        audioCtx = audioCtx || new Ctx();
        if (audioCtx.state === 'suspended') {
            audioCtx.resume();
        }
    };
    if (alertsBox || requestsBox) {
        document.addEventListener('click', unlockAudio);
        document.addEventListener('keydown', unlockAudio);
    }

    // pattern: list of [offset s, frequency Hz]; default = the checkout alarm's triple beep.
    var ring = function (pattern) {
        if (!audioCtx || audioCtx.state !== 'running') {
            return false;
        }
        (pattern || [[0, 880], [0.35, 880], [0.7, 880]]).forEach(function (beep) {
            var offset = beep[0];
            var osc = audioCtx.createOscillator();
            var gain = audioCtx.createGain();
            osc.type = pattern ? 'sine' : 'square';
            osc.frequency.value = beep[1];
            gain.gain.setValueAtTime(0.15, audioCtx.currentTime + offset);
            gain.gain.exponentialRampToValueAtTime(0.001, audioCtx.currentTime + offset + 0.25);
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.start(audioCtx.currentTime + offset);
            osc.stop(audioCtx.currentTime + offset + 0.3);
        });
        return true;
    };

    var el = function (tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text; // never innerHTML: guest names come from user input
        }
        return node;
    };

    if (alertsBox && window.fetch) {
        var POLL_MS = 15000;
        var RING_EVERY_MS = 4000;
        var ringing = false;  // at least one overdue stay isn't paused
        var unlockButton = null;

        var overdueLabel = function (minutes) {
            if (minutes < 1) {
                return "à l'instant";
            }
            if (minutes < 60) {
                return 'depuis ' + minutes + ' min';
            }
            return 'depuis ' + Math.floor(minutes / 60) + ' h ' + pad(minutes % 60);
        };

        var updateTitle = function (count) {
            document.title = count ? '(' + count + ') Fin de séjour — ' + baseTitle : baseTitle;
        };

        // Continuous ringing: one triple beep every RING_EVERY_MS while `ringing`.
        var ringTick = function () {
            if (!ringing) {
                return;
            }
            if (ring()) {
                if (unlockButton) {
                    unlockButton.remove();
                    unlockButton = null;
                }
            } else if (!unlockButton) {
                unlockButton = el('button', 'btn btn-sm btn-warning checkout-alerts__unlock', "🔔 Cliquez ici pour activer le son de l'alarme");
                unlockButton.type = 'button';
                unlockButton.addEventListener('click', function () {
                    unlockAudio();
                    setTimeout(ringTick, 50);
                });
                alertsBox.insertBefore(unlockButton, alertsBox.firstChild);
            }
        };

        var snooze = function (alert, button) {
            button.disabled = true;
            if (!alert.snooze_url) { // demo card: nothing stored server-side
                var resume = new Date(Date.now() + 5 * 60000);
                alert.snoozed_until = pad(resume.getHours()) + 'h' + pad(resume.getMinutes());
                render(currentAlerts);
                return;
            }
            fetch(alert.snooze_url, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': alertsBox.dataset.csrf, Accept: 'application/json' },
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (data) {
                if (data) {
                    alert.snoozed_until = data.snoozed_until;
                    render(currentAlerts);
                }
                button.disabled = false;
            }).catch(function () { button.disabled = false; });
        };

        var currentAlerts = [];
        var render = function (alerts) {
            currentAlerts = alerts;
            Array.prototype.slice.call(alertsBox.querySelectorAll('.checkout-alert')).forEach(function (card) { card.remove(); });

            alerts.forEach(function (alert) {
                var card = el('div', 'checkout-alert' + (alert.snoozed_until ? ' is-snoozed' : ''));
                card.setAttribute('role', 'alert');
                card.appendChild(el('div', 'checkout-alert__title',
                    'Fin de séjour — Chambre N°' + alert.room + (alert.room_type ? ' (' + alert.room_type + ')' : '')));

                var details = el('p', 'checkout-alert__details');
                [
                    'Client : ' + (alert.guest || '—') + (alert.phone ? ' — ' + alert.phone : ''),
                    alert.mode + ' : ' + alert.billing,
                    'Arrivée : ' + alert.check_in,
                    'Sortie prévue : ' + alert.check_out + ' (' + overdueLabel(alert.overdue_minutes) + ')',
                ].forEach(function (line, i) {
                    if (i) {
                        details.appendChild(document.createElement('br'));
                    }
                    details.appendChild(document.createTextNode(line));
                });
                card.appendChild(details);

                if (alert.snoozed_until) {
                    card.appendChild(el('div', 'checkout-alert__snoozed', '🔕 Sonnerie coupée jusqu\'à ' + alert.snoozed_until));
                }

                var actions = el('div', 'checkout-alert__actions');
                if (alert.checkout_action) {
                    // A real form, confirmed through the same pop-up as the affectation page's « Sortie »
                    // (data-confirm, see the SweetAlert block); the check-out comes back to this page.
                    var checkoutForm = el('form');
                    checkoutForm.method = 'POST';
                    checkoutForm.action = alert.checkout_action;
                    checkoutForm.dataset.confirmTitle = 'Sortie — chambre N°' + alert.room;
                    checkoutForm.dataset.confirm = (alert.remaining ? 'Attention : il reste ' + alert.remaining + ' FCFA à encaisser. ' : '')
                        + 'Confirmer le départ du client ? La chambre redeviendra libre.';
                    checkoutForm.dataset.confirmButton = 'Oui, valider la sortie';
                    if (alert.remaining) {
                        checkoutForm.setAttribute('data-confirm-danger', '');
                    }
                    var token = el('input');
                    token.type = 'hidden';
                    token.name = '_token';
                    token.value = alertsBox.dataset.csrf;
                    var checkout = el('button', 'btn btn-sm btn-danger', 'Valider la sortie');
                    checkout.type = 'submit';
                    checkoutForm.append(token, checkout);
                    if (window.ekBindConfirm) {
                        window.ekBindConfirm(checkoutForm);
                    } else {
                        checkoutForm.addEventListener('submit', function (event) {
                            if (!window.confirm(checkoutForm.dataset.confirm)) {
                                event.preventDefault();
                            }
                        });
                    }
                    actions.appendChild(checkoutForm);
                } else if (alert.checkout_url) {
                    var checkoutLink = el('a', 'btn btn-sm btn-danger', 'Valider la sortie');
                    checkoutLink.href = alert.checkout_url;
                    actions.appendChild(checkoutLink);
                }
                if (alert.extend_url) {
                    var extend = el('a', 'btn btn-sm btn-outline-primary', 'Prolonger');
                    extend.href = alert.extend_url;
                    actions.appendChild(extend);
                }
                if (!alert.snoozed_until) {
                    var pause = el('button', 'btn btn-sm btn-outline-secondary', 'Couper 5 minutes');
                    pause.type = 'button';
                    pause.addEventListener('click', function () { snooze(alert, pause); });
                    actions.appendChild(pause);
                }
                card.appendChild(actions);

                alertsBox.appendChild(card);
            });

            ringing = alerts.some(function (alert) { return !alert.snoozed_until; });
            if (!ringing && unlockButton) {
                unlockButton.remove();
                unlockButton = null;
            }
            updateTitle(alerts.length);
            ringTick();
        };

        var poll = function () {
            fetch(alertsBox.dataset.feedUrl, { headers: { Accept: 'application/json' } })
                .then(function (response) { return response.ok ? response.json() : null; })
                .then(function (alerts) {
                    if (alerts) {
                        render(alerts);
                    }
                })
                .catch(function () { /* network hiccup: retry on next tick */ });
        };

        setInterval(ringTick, RING_EVERY_MS);

        // Demo: add ?demo-alarme to any admin URL to display a sample alarm (no data is created
        // or changed; real polling is paused on that page so the sample stays on screen).
        if (new URLSearchParams(window.location.search).has('demo-alarme')) {
            var now = new Date();
            var out = new Date(now.getTime() - 15 * 60000);
            var inAt = new Date(out.getTime() - 6 * 3600000);
            var stamp = function (d) {
                return pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + pad(d.getHours()) + 'h' + pad(d.getMinutes());
            };
            render([{
                id: 0,
                room: '201 · DÉMO',
                room_type: 'Chambre Deluxe',
                guest: 'Client de démonstration',
                phone: '07 00 00 00 00',
                mode: 'Journée (6 h)',
                billing: '1 journée × 25 000 FCFA',
                check_in: stamp(inAt),
                check_out: stamp(out),
                overdue_minutes: 15,
                snoozed_until: null,
                checkout_url: null,
                extend_url: null,
                snooze_url: null,
            }]);
        } else {
            poll();
            setInterval(poll, POLL_MS);
        }
    }

    // --- Guest requests (sent from their phone, /demande) ---
    // Rendered for staff who can handle them (#requestAlerts in the layout). Polls the feed,
    // keeps the sidebar counter up to date, shows a card per pending request and chimes once
    // for each new one. "Masquer" hides a card on this browser only (the request stays pending).
    if (requestsBox && window.fetch) {
        var REQUEST_POLL_MS = 15000;
        var HIDDEN_KEY = 'ek.hiddenRequests';
        var SEEN_KEY = 'ek.seenRequests';
        var counter = document.querySelector('[data-request-count]');

        var readIds = function (key) {
            try {
                return JSON.parse(window.localStorage.getItem(key) || '[]');
            } catch (e) {
                return [];
            }
        };
        var writeIds = function (key, ids) {
            try {
                window.localStorage.setItem(key, JSON.stringify(ids.slice(-200)));
            } catch (e) { /* storage unavailable: cards simply come back */ }
        };

        var renderRequests = function (items) {
            if (counter) {
                counter.textContent = String(items.length);
                counter.hidden = items.length === 0;
            }

            var hidden = readIds(HIDDEN_KEY);
            var seen = readIds(SEEN_KEY);
            var fresh = false;
            requestsBox.innerHTML = '';

            items.forEach(function (item) {
                if (seen.indexOf(item.id) === -1) {
                    fresh = true;
                    seen.push(item.id);
                }
                if (hidden.indexOf(item.id) !== -1) {
                    return;
                }

                var card = el('div', 'request-alert');
                card.setAttribute('role', 'status');
                card.appendChild(el('div', 'request-alert__title',
                    'Demande client N°' + item.id + ' — Chambre N°' + item.room + (item.room_type ? ' (' + item.room_type + ')' : '')));

                var details = el('p', 'request-alert__details');
                [
                    item.guest + (item.phone ? ' — ' + item.phone : ''),
                    item.mode + ' : ' + item.billing + ' = ' + item.total,
                    'Envoyée à ' + item.sent_at + ' · chambre retenue jusqu\'à ' + item.expires_at,
                ].forEach(function (line, i) {
                    if (i) {
                        details.appendChild(document.createElement('br'));
                    }
                    details.appendChild(document.createTextNode(line));
                });
                card.appendChild(details);

                var actions = el('div', 'd-flex gap-2');
                var open = el('a', 'btn btn-sm btn-primary', 'Traiter');
                open.href = item.open_url;
                actions.appendChild(open);
                var hide = el('button', 'btn btn-sm btn-outline-secondary', 'Masquer');
                hide.type = 'button';
                hide.addEventListener('click', function () {
                    var ids = readIds(HIDDEN_KEY);
                    ids.push(item.id);
                    writeIds(HIDDEN_KEY, ids);
                    card.remove();
                });
                actions.appendChild(hide);
                card.appendChild(actions);

                requestsBox.appendChild(card);
            });

            writeIds(SEEN_KEY, seen);
            if (fresh) {
                ring([[0, 660], [0.18, 880], [0.36, 1100]]);
            }
            if (!document.title.match(/^\(\d+\) Départ/)) {
                document.title = items.length ? '(' + items.length + ') Demande client — ' + baseTitle : baseTitle;
            }
        };

        var pollRequests = function () {
            fetch(requestsBox.dataset.feedUrl, { headers: { Accept: 'application/json' } })
                .then(function (response) { return response.ok ? response.json() : null; })
                .then(function (items) {
                    if (items) {
                        renderRequests(items);
                    }
                })
                .catch(function () { /* network hiccup: retry on next tick */ });
        };

        pollRequests();
        setInterval(pollRequests, REQUEST_POLL_MS);
    }

    // --- Receipt preview, opened right after an affectation / a réservation (#receiptModal) ---
    // The ticket is printed from its own frame, so only the ticket goes to the printer.
    var receiptModal = document.getElementById('receiptModal');
    // Phones print nothing (client request): the preview, useless without its print button, isn't opened there.
    var onPhone = !!(window.matchMedia && window.matchMedia('(max-width: 860px)').matches);
    if (receiptModal && window.bootstrap && !onPhone) {
        var receiptFrame = receiptModal.querySelector('[data-receipt-frame]');
        receiptModal.querySelector('[data-receipt-print]').addEventListener('click', function () {
            if (receiptFrame && receiptFrame.contentWindow) {
                receiptFrame.contentWindow.focus();
                receiptFrame.contentWindow.print();
            }
        });
        window.bootstrap.Modal.getOrCreateInstance(receiptModal).show();
    }

    // --- Chart tooltips (dashboard) ---
    // Any element with data-tip shows its text in a floating tooltip on hover and keyboard
    // focus. Text only (textContent): values never pass through innerHTML.
    var tipTargets = document.querySelectorAll('[data-tip]');

    if (tipTargets.length) {
        var tip = document.createElement('div');
        tip.className = 'chart-tip';
        tip.setAttribute('role', 'tooltip');
        document.body.appendChild(tip);

        var placeTip = function (x, y) {
            var rect = tip.getBoundingClientRect();
            var left = Math.min(window.innerWidth - rect.width - 8, Math.max(8, x - rect.width / 2));
            var top = y - rect.height - 12;
            tip.style.left = left + 'px';
            tip.style.top = (top < 8 ? y + 16 : top) + 'px';
        };

        tipTargets.forEach(function (target) {
            var show = function () {
                tip.textContent = target.getAttribute('data-tip');
                tip.classList.add('is-visible');
            };
            var hide = function () { tip.classList.remove('is-visible'); };

            target.addEventListener('pointerenter', show);
            target.addEventListener('pointermove', function (event) { placeTip(event.clientX, event.clientY); });
            target.addEventListener('pointerleave', hide);
            target.addEventListener('focus', function () {
                show();
                var box = target.getBoundingClientRect();
                placeTip(box.left + box.width / 2, box.top);
            });
            target.addEventListener('blur', hide);
        });
    }

    // --- Payment lines ("encaissement", mixed payment = several lines) ---
    // resources/views/admin/payments/_lines.blade.php. Lines post as payments[i][field]; the
    // summary compares the total with data-due (the server re-checks: never above what is due).
    var setupPaymentLines = function (box) {
        var list = box.querySelector('[data-lines]');
        var template = box.querySelector('[data-line-template]');
        var addButton = box.querySelector('[data-add-line]');
        var fillButton = box.querySelector('[data-fill-due]');
        var summary = box.querySelector('[data-payment-summary]');
        var required = box.dataset.required === '1';
        var mustPayFull = box.dataset.full === '1';
        var receivedRequired = box.dataset.receivedRequired === '1';
        // Réservation deposit: same pre-fill, but the cashier may lower it or empty it (no deposit).
        var prefillDue = mustPayFull || box.dataset.prefill === '1';
        var amountTouched = false; // in "full"/"prefill" mode the first line follows the due amount until edited
        var methodCount = template.content.querySelectorAll('option').length;
        // One shared « Montant reçu » field (at the desk) instead of one per line: methods are
        // distinct, so it belongs to the single cash line, whose hidden "received" it fills.
        var sharedBox = box.querySelector('[data-received-shared-box]');
        var sharedInput = sharedBox ? sharedBox.querySelector('[data-received-shared]') : null;
        var sharedChange = sharedBox ? sharedBox.querySelector('[data-change-shared]') : null;
        var cashLine = function () {
            return lines().filter(function (line) { return line.querySelector('[data-field="method"]').value === 'especes'; })[0] || null;
        };

        var lines = function () { return Array.prototype.slice.call(list.querySelectorAll('[data-line]')); };
        var due = function () { return box.dataset.due === '' ? null : parseFloat(box.dataset.due) || 0; };
        var total = function () {
            return lines().reduce(function (sum, line) {
                return sum + moneyValue(line.querySelector('[data-field="amount"]'));
            }, 0);
        };

        var reindex = function () {
            lines().forEach(function (line, i) {
                line.querySelectorAll('[data-field]').forEach(function (field) {
                    field.name = 'payments[' + i + '][' + field.dataset.field + ']';
                });
                var amount = line.querySelector('[data-field="amount"]');
                amount.required = required && i === 0;
            });
            var count = lines().length;
            addButton.disabled = count >= methodCount;
            lines().forEach(function (line) {
                line.querySelector('[data-remove-line]').hidden = count === 1;
            });
        };

        var syncMethods = function () {
            var selects = lines().map(function (line) { return line.querySelector('[data-field="method"]'); });
            selects.forEach(function (select) {
                var takenElsewhere = selects
                    .filter(function (other) { return other !== select; })
                    .map(function (other) { return other.value; });
                Array.prototype.forEach.call(select.options, function (option) {
                    option.disabled = takenElsewhere.indexOf(option.value) !== -1;
                });
            });
        };

        // Cash lines show "Reçu" and the change to give back (the server recomputes it).
        var changeTotal = function () {
            return lines().reduce(function (sum, line) {
                var isCash = line.querySelector('[data-field="method"]').value === 'especes';
                var cashBox = line.querySelector('[data-cash-only]');
                var changeBox = line.querySelector('[data-change]');
                var amount = moneyValue(line.querySelector('[data-field="amount"]'));
                var receivedInput = line.querySelector('[data-field="received"]');
                cashBox.hidden = !isCash;
                receivedInput.required = isCash && receivedRequired && amount > 0;
                if (!isCash) {
                    receivedInput.value = '';
                    changeBox.textContent = '';
                    changeBox.className = 'payment-line__change';
                    return sum;
                }
                if (amount === 0) { // nothing to cash on this line yet: no change to announce
                    changeBox.textContent = '';
                    changeBox.className = 'payment-line__change';
                    return sum;
                }
                var received = receivedInput.value === '' ? amount : moneyValue(receivedInput);
                var change = received - amount;
                // Red: not enough received (is-error) or change to hand back (is-change, client request).
                changeBox.className = 'payment-line__change' + (change < 0 ? ' is-error' : (change > 0 ? ' is-change' : ''));
                changeBox.textContent = receivedInput.value === '' || amount === 0
                    ? ''
                    : (change < 0 ? 'Montant reçu insuffisant (manque ' + formatAmount(-change) + ')' : 'Monnaie à rendre : ' + formatAmount(change));
                return sum + Math.max(0, change);
            }, 0);
        };

        var update = function () {
            syncMethods();
            if (sharedBox) {
                var cash = cashLine();
                if (cash) {
                    cash.querySelector('[data-field="received"]').value = sharedInput.value;
                }
            }
            var change = changeTotal();
            if (sharedBox) {
                var cashNow = cashLine();
                var cashAmount = cashNow ? moneyValue(cashNow.querySelector('[data-field="amount"]')) : 0;
                sharedBox.hidden = !cashNow;
                sharedInput.required = !!cashNow && receivedRequired && cashAmount > 0;
                if (!cashNow) {
                    sharedInput.value = '';
                }
                var lineChange = cashNow ? cashNow.querySelector('[data-change]') : null;
                sharedChange.textContent = lineChange ? lineChange.textContent : '';
                sharedChange.className = lineChange ? lineChange.className : 'payment-line__change';
            }
            var paid = total();
            var owed = due();
            summary.className = 'payment-lines__summary';
            if (owed === null) {
                summary.textContent = paid > 0 ? 'Encaissé : ' + formatAmount(paid) : '';
            } else if (paid > owed + 0.001) {
                summary.classList.add('is-error');
                summary.textContent = 'Encaissé : ' + formatAmount(paid) + ' — dépasse le reste dû (' + formatAmount(owed) + ')';
            } else if (paid > 0 && Math.abs(paid - owed) < 0.001) {
                summary.classList.add('is-ok');
                summary.textContent = 'Encaissé : ' + formatAmount(paid) + ' — facture soldée';
            } else if (mustPayFull && owed > 0) {
                summary.classList.add('is-error');
                summary.textContent = 'Encaissé : ' + formatAmount(paid) + ' — il manque ' + formatAmount(owed - paid) + ' (paiement total obligatoire)';
            } else {
                summary.textContent = 'Encaissé : ' + formatAmount(paid) + ' · Reste dû : ' + formatAmount(Math.max(0, owed - paid));
            }
            if (change > 0 && summary.textContent) {
                var changeNote = document.createElement('span');
                changeNote.className = 'payment-lines__change-note';
                changeNote.textContent = ' — monnaie à rendre : ' + formatAmount(change);
                summary.appendChild(changeNote);
            }
            fillButton.hidden = owed === null || owed <= 0;
        };

        var unusedMethod = function () {
            var used = lines().map(function (line) { return line.querySelector('[data-field="method"]').value; });
            var options = template.content.querySelectorAll('option');
            for (var i = 0; i < options.length; i++) {
                if (used.indexOf(options[i].value) === -1) {
                    return options[i].value;
                }
            }
            return options[0].value;
        };

        var bindLine = function (line) {
            line.querySelector('[data-field="amount"]').addEventListener('input', function () {
                amountTouched = true;
                update();
            });
            line.querySelector('[data-field="received"]').addEventListener('input', update);
            line.querySelector('[data-field="method"]').addEventListener('change', update);
            line.querySelector('[data-remove-line]').addEventListener('click', function () {
                line.remove();
                reindex();
                update();
            });
        };

        var addLine = function () {
            var method = unusedMethod();
            var fragment = template.content.cloneNode(true);
            var line = fragment.querySelector('[data-line]');
            line.querySelector('[data-field="method"]').value = method;
            list.appendChild(fragment);
            bindLine(line);
            reindex();
            update();
            return line;
        };

        lines().forEach(bindLine);
        // After a failed submission the typed deposit comes back: keep it, don't overwrite it.
        if (!mustPayFull && prefillDue && (lines().length > 1 || lines()[0].querySelector('[data-field="amount"]').value !== '')) {
            amountTouched = true;
        }
        if (sharedInput) {
            // After a failed submission, the cash line's posted value comes back in its hidden input.
            var restoredCash = cashLine();
            if (restoredCash) {
                sharedInput.value = restoredCash.querySelector('[data-field="received"]').value;
            }
            sharedInput.addEventListener('input', update);
        }
        // A new mode starts with what is left to pay (client request, 2026-12-10): due minus the
        // lines already typed. Selected, so the cashier types over it to cash less; empty when the
        // due amount is unknown or already covered.
        addButton.addEventListener('click', function () {
            var owed = due();
            var remaining = owed === null ? 0 : Math.max(0, owed - total());
            var amount = addLine().querySelector('[data-field="amount"]');
            if (remaining > 0.001) {
                setMoney(amount, remaining);
                update();
            }
            amount.focus();
            amount.select();
        });
        fillButton.addEventListener('click', function () {
            var owed = due() || 0;
            var others = lines().slice(1).reduce(function (sum, line) {
                return sum + moneyValue(line.querySelector('[data-field="amount"]'));
            }, 0);
            setMoney(lines()[0].querySelector('[data-field="amount"]'), Math.max(0, owed - others));
            update();
        });

        box.paymentLines = {
            setDue: function (value) {
                box.dataset.due = String(value);
                // Affectation (and réservation deposit): pre-fill the single line with the total until the cashier edits it.
                if (prefillDue && !amountTouched && lines().length === 1) {
                    setMoney(lines()[0].querySelector('[data-field="amount"]'), value > 0 ? value : '');
                }
                update();
            },
            reset: function () {
                lines().forEach(function (line, i) {
                    if (i > 0) {
                        line.remove();
                    }
                });
                var first = lines()[0];
                first.querySelector('[data-field="method"]').selectedIndex = 0;
                first.querySelector('[data-field="amount"]').value = '';
                first.querySelector('[data-field="received"]').value = '';
                if (sharedInput) {
                    sharedInput.value = '';
                }
                amountTouched = false;
                reindex();
                update();
            },
        };

        reindex();
        update();
    };

    document.querySelectorAll('[data-payment-lines]').forEach(setupPaymentLines);

    // Stay extension (affectation page, #prolonger): « + N » units of the same formula. The new
    // departure, total and supplement come precomputed from the server (data-quotes, same rules
    // as the model); the optional encaissement is capped at what will then be due. Display only.
    document.querySelectorAll('[data-extend-form]').forEach(function (form) {
        var extraInput = form.querySelector('[data-extend-extra]');
        var preview = form.querySelector('[data-extend-preview]');
        var payments = form.querySelector('[data-payment-lines]');
        var paid = parseFloat(form.dataset.paid) || 0;
        var quotes = {};
        try {
            quotes = JSON.parse(form.dataset.quotes) || {};
        } catch (e) {
            quotes = {};
        }

        var refresh = function () {
            var extra = parseInt(extraInput.value, 10) || 0;
            var quote = quotes[String(extra)];
            if (!quote) {
                preview.textContent = extra > 0
                    ? 'Nouvelle sortie et supplément calculés à l\'enregistrement.'
                    : 'Indiquez la durée à ajouter.';
                if (payments && payments.paymentLines) {
                    payments.paymentLines.setDue('');
                }
                return;
            }
            var due = Math.max(0, quote.total - paid);
            preview.textContent = 'Nouvelle sortie : ' + quote.end + ' — Supplément : ';
            var amount = document.createElement('span');
            amount.className = 'assign-pay__amount';
            amount.textContent = formatAmount(quote.supplement);
            preview.appendChild(amount);
            preview.appendChild(document.createTextNode(' · Reste dû après prolongation : ' + formatAmount(due)));
            if (payments && payments.paymentLines) {
                payments.paymentLines.setDue(due);
            }
        };

        extraInput.addEventListener('input', refresh);
        refresh();
    });

    // Standalone stay form (guest request validation): show the total and pre-fill the payment
    // with it, keeping the request's mode, duration and rate (or the re-submitted ones).
    if (stayForm && !assignModal) {
        refreshStayPreview();
    }

    // --- Reopen the assignment modal after a failed submission (input + errors kept) ---
    if (assignModal && assignModal.dataset.reopenRoom) {
        var reopenCard = document.querySelector('[data-assign-room][data-room-id="' + assignModal.dataset.reopenRoom + '"]');
        if (reopenCard) {
            openAssignModal(reopenCard, true);
            var firstInvalid = assignModal.querySelector('.is-invalid');
            if (firstInvalid) {
                assignModal.addEventListener('shown.bs.modal', function () { firstInvalid.focus(); }, { once: true });
            }
        }
    }

    // --- Arriving from the home page's « Chambres disponibles » (?affecter=ID): open that room's modal ---
    if (assignModal && !assignModal.dataset.reopenRoom && window.URLSearchParams) {
        var params = new URLSearchParams(window.location.search);
        var wantedRoom = params.get('affecter');
        if (wantedRoom) {
            params.delete('affecter');
            var query = params.toString();
            history.replaceState(null, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash);
            var wantedCard = document.querySelector('[data-assign-room][data-room-id="' + wantedRoom.replace(/\D/g, '') + '"]');
            if (wantedCard) {
                openAssignModal(wantedCard, false);
            }
        }
    }

    // --- Room board tabs: one state (Occupées, Libres…) at a time ---
    // Opening tab: the URL hash (#disponible…) if valid, else the tab holding a room whose
    // assignment just failed, else "Libres", else the first non-empty state. The choice is
    // kept in the hash so a reload (e.g. after an assignment) comes back to the same tab.
    var roomTabBar = document.querySelector('[data-room-tabs]');

    if (roomTabBar) {
        var roomTabs = Array.prototype.slice.call(roomTabBar.querySelectorAll('[data-room-tab]'));
        var roomPanels = document.querySelectorAll('[data-room-panel]');
        var enabledTabs = roomTabs.filter(function (tab) { return !tab.disabled; });

        var activateRoomTab = function (state, focus) {
            roomTabs.forEach(function (tab) {
                var selected = tab.dataset.roomTab === state;
                tab.classList.toggle('is-active', selected);
                tab.setAttribute('aria-selected', selected ? 'true' : 'false');
                tab.tabIndex = selected ? 0 : -1;
                if (selected && focus) {
                    tab.focus();
                }
            });
            Array.prototype.forEach.call(roomPanels, function (panel) {
                panel.hidden = panel.dataset.roomPanel !== state;
            });
            document.querySelectorAll('[data-room-tab-only]').forEach(function (el) {
                el.hidden = el.dataset.roomTabOnly !== state;
            });
            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', '#' + state);
            }
        };

        var isEnabledState = function (state) {
            return enabledTabs.some(function (tab) { return tab.dataset.roomTab === state; });
        };

        var initialState = window.location.hash.replace('#', '');
        if (!isEnabledState(initialState)) {
            initialState = null;
            var reopenId = assignModal ? assignModal.dataset.reopenRoom : '';
            var reopenPanel = reopenId
                ? document.querySelector('[data-room-panel] [data-room-id="' + reopenId + '"]')
                : null;
            if (reopenPanel) {
                initialState = reopenPanel.closest('[data-room-panel]').dataset.roomPanel;
            } else if (isEnabledState('disponible')) {
                initialState = 'disponible';
            } else if (enabledTabs.length) {
                initialState = enabledTabs[0].dataset.roomTab;
            }
        }

        if (initialState) {
            document.body.classList.add('room-tabs-ready');
            activateRoomTab(initialState, false);
        }

        roomTabs.forEach(function (tab) {
            tab.addEventListener('click', function () { activateRoomTab(tab.dataset.roomTab, false); });
            tab.addEventListener('keydown', function (event) {
                if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') {
                    return;
                }
                event.preventDefault();
                var index = enabledTabs.indexOf(tab);
                var next = enabledTabs[(index + (event.key === 'ArrowRight' ? 1 : enabledTabs.length - 1)) % enabledTabs.length];
                activateRoomTab(next.dataset.roomTab, true);
            });
        });
    }

    // --- Réservation form: four pricing modes ([data-booking-form], reservations/_form) ---
    // The arrival is typed as a date + a time (two mandatory fields, empty on a new booking); the
    // hidden check_in (date + time) feeds the room list and the preview, which mirrors
    // PricingMode (the server recomputes everything) and drives the deposit's "due".
    var bookingForm = document.querySelector('[data-booking-form]');

    if (bookingForm) {
        var bookingConfig = {
            nightFrom: bookingForm.dataset.nightFrom,
            nightUntil: bookingForm.dataset.nightUntil,
            dayHours: parseInt(bookingForm.dataset.dayHours, 10),
            stayHours: parseInt(bookingForm.dataset.stayHours, 10),
        };
        var bookingCheckIn = bookingForm.querySelector('[data-check-in-input]');
        var arrivalDate = bookingForm.querySelector('[data-arrival-date]');
        var arrivalTime = bookingForm.querySelector('[data-arrival-time]');
        var syncCheckIn = function () {
            bookingCheckIn.value = arrivalDate.value && arrivalTime.value ? arrivalDate.value + 'T' + arrivalTime.value : '';
        };
        // Capture phase: check_in is up to date before the room list ([data-availability-trigger])
        // and the preview read it.
        ['input', 'change'].forEach(function (type) {
            bookingForm.addEventListener(type, function (event) {
                if (event.target === arrivalDate || event.target === arrivalTime) {
                    syncCheckIn();
                }
            }, true);
        });
        syncCheckIn();
        var bookingDuration = bookingForm.querySelector('[data-booking-duration]');
        var bookingRate = bookingForm.querySelector('[data-booking-rate]');
        var bookingPreview = bookingForm.querySelector('[data-booking-preview]');
        var bookingRoom = bookingForm.querySelector('[data-room-select]');
        var bookingDeposit = bookingForm.querySelector('[data-payment-lines]');
        var rateIsStale = false;

        var bookingUnits = {
            heure: { name: 'heures', rate: '/ heure' },
            journee: { name: 'journées (' + bookingConfig.dayHours + ' h)', rate: '/ journée' },
            nuitee: { name: 'nuits', rate: '/ nuit' },
            sejour: { name: 'périodes de ' + bookingConfig.stayHours + ' h', rate: '/ ' + bookingConfig.stayHours + ' h' },
        };
        // The chosen room type's séjour rule (data-stay-until on its option: « 12:00 » or empty).
        var bookingStayUntil = function () {
            var select = bookingForm.querySelector('[data-booking-type]');
            var option = select && select.value !== '' ? select.options[select.selectedIndex] : null;
            return option ? (option.dataset.stayUntil || '') : '';
        };

        var bookingMode = function () {
            var checked = bookingForm.querySelector('[data-booking-mode]:checked');
            return checked ? checked.value : 'nuitee';
        };

        var switchArrivalInput = function (mode) {
            var nightHint = bookingForm.querySelector('[data-night-hint]');
            if (nightHint) {
                nightHint.hidden = mode !== 'nuitee';
            }
        };

        var refreshBooking = function () {
            var mode = bookingMode();
            bookingConfig.stayUntil = bookingStayUntil();
            var unit = mode === 'sejour' && bookingConfig.stayUntil
                ? { name: 'séjours (sortie à ' + clockLabel(bookingConfig.stayUntil) + ')', rate: '/ séjour' }
                : bookingUnits[mode];
            bookingForm.querySelector('[data-booking-duration-label]').textContent = 'Nombre de ' + unit.name;
            bookingForm.querySelector('[data-booking-rate-unit]').textContent = unit.rate;
            applyStayLabel(bookingForm, bookingConfig.stayUntil, bookingConfig.stayHours);

            var duration = Math.max(1, parseInt(bookingDuration.value, 10) || 1);
            var rate = moneyValue(bookingRate);
            var subtotal = rate * duration;
            var tooHigh = discountTooHigh(bookingForm, subtotal);
            var discount = tooHigh ? 0 : discountAmount(bookingForm, subtotal);
            // Taxes: a booking being edited keeps its own while its formula doesn't change.
            var taxRules = bookingForm.dataset.taxKeptMode === mode
                ? parseRules(bookingForm.dataset.taxKept)
                : parseRules(bookingForm.dataset.taxRules);
            var tax = taxAmount(taxRules, mode, subtotal - discount, duration, occupantsIn(bookingForm));
            var total = subtotal - discount + tax;

            if (bookingCheckIn.value) {
                var start = new Date(bookingCheckIn.value);
                renderTotal(bookingPreview, 'Arrivée : ' + formatDateTime(start)
                    + ' — Départ prévu : ' + formatDateTime(departureFor(mode, start, duration, bookingConfig))
                    + ' — ', subtotal, discount, tooHigh, tax);
            } else {
                bookingPreview.textContent = "Renseignez la date et l'heure d'arrivée.";
            }

            if (bookingDeposit && bookingDeposit.paymentLines) {
                // Editing: only what is left after the deposits already cashed (data-deposit-paid).
                var depositPaid = bookingForm.querySelector('[data-deposit-paid]');
                bookingDeposit.paymentLines.setDue(Math.max(0, total - (depositPaid ? parseFloat(depositPaid.dataset.depositPaid) || 0 : 0)));
            }

            var typeSelect = bookingForm.querySelector('[data-booking-type]');
            var typeOption = typeSelect && typeSelect.value !== '' ? typeSelect.options[typeSelect.selectedIndex] : null;
            var checkedMode = bookingForm.querySelector('[data-booking-mode]:checked');
            renderPerksHint(bookingForm.querySelector('[data-perks-hint]'), typeOption, checkedMode && !checkedMode.disabled ? checkedMode.value : null);
        };

        bookingForm.querySelectorAll('[data-booking-mode]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                switchArrivalInput(radio.value);
                rateIsStale = true; // the room's rate for the new mode arrives with the room list
                refreshBooking();
            });
        });

        // The room type follows from the room chosen (client request, 2026-12-10): admin.js selects
        // it in the hidden [data-booking-type] (each type's séjour rule and perks, read above) and
        // shows its name. The modes are no longer hidden by the type: the room list follows the mode.
        var bookingType = bookingForm.querySelector('[data-booking-type]');
        var bookingTypeName = bookingForm.querySelector('[data-booking-type-name]');
        var syncRoomType = function () {
            if (!bookingType || !bookingRoom) {
                return;
            }
            var room = bookingRoom.selectedIndex >= 0 ? bookingRoom.options[bookingRoom.selectedIndex] : null;
            var typeId = room && room.value !== '' ? (room.dataset.roomTypeId || '') : '';
            var known = Array.prototype.some.call(bookingType.options, function (option) { return option.value === typeId; });
            bookingType.value = known ? typeId : '';
            if (bookingTypeName) {
                bookingTypeName.value = bookingType.value !== '' ? bookingType.options[bookingType.selectedIndex].textContent : '';
            }
        };
        bindDiscount(bookingForm, refreshBooking);

        [arrivalDate, arrivalTime, bookingDuration, bookingRate].forEach(function (input) {
            input.addEventListener('input', refreshBooking);
            input.addEventListener('change', refreshBooking);
        });
        bookingForm.querySelectorAll('[name="adults"], [name="children"]').forEach(function (input) {
            input.addEventListener('input', refreshBooking);
        });
        if (bookingRoom) {
            bookingRoom.addEventListener('change', function () {
                syncRoomType();
                refreshBooking();
            });
            bookingRoom.addEventListener('rooms:refreshed', function () {
                syncRoomType();
                var selected = bookingRoom.options[bookingRoom.selectedIndex];
                // The rate follows the new mode, or fills an empty field (type chosen before the
                // arrival: the list first comes without a room picked). It stays « stale » until a
                // room with a rate is actually picked, so an agreed rate isn't overwritten otherwise.
                if (selected && selected.dataset.rate && (rateIsStale || !moneyValue(bookingRate))) {
                    setMoney(bookingRate, parseFloat(selected.dataset.rate));
                    rateIsStale = false;
                }
                refreshBooking();
            });
        }

        refreshBooking();
    }

    // --- Filter bars: show the custom date range only for "Dates personnalisées" ---
    document.querySelectorAll('[data-filter-form]').forEach(function (form) {
        var period = form.querySelector('[data-period-select]');
        var dates = form.querySelector('[data-period-dates]');
        if (period && dates) {
            period.addEventListener('change', function () {
                dates.hidden = period.value !== 'personnalisee';
            });
        }
    });

    // --- Room photos ([data-image-uploader], rooms/_form): downsize in the browser, preview, limit ---
    // Picked files are re-encoded as JPEG (max 1600 px, which also strips EXIF/GPS data) so 5
    // phone photos fit the server's upload limits; the server re-validates everything.
    var MAX_PHOTO_SIDE = 1600;

    var loadWithImg = function (file) {
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.onload = function () { resolve(img); };
            img.onerror = reject;
            img.src = URL.createObjectURL(file);
        });
    };

    var downsizePhoto = function (file) {
        // createImageBitmap honours EXIF orientation; if it's missing, rejects (older Safari) or
        // doesn't answer within 4 s, fall back to an <img> (browsers apply EXIF there too).
        var load = window.createImageBitmap
            ? Promise.race([
                window.createImageBitmap(file, { imageOrientation: 'from-image' }),
                new Promise(function (resolve, reject) { setTimeout(reject, 4000); }),
            ]).catch(function () { return loadWithImg(file); })
            : loadWithImg(file);

        return load.then(function (bitmap) {
            var ratio = Math.min(1, MAX_PHOTO_SIDE / Math.max(bitmap.width, bitmap.height));
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * ratio);
            canvas.height = Math.round(bitmap.height * ratio);
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            return new Promise(function (resolve) {
                canvas.toBlob(function (blob) {
                    var name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                    resolve(new File([blob], name, { type: 'image/jpeg' }));
                }, 'image/jpeg', 0.85);
            });
        });
    };

    var lightbox = document.querySelector('[data-lightbox]');
    var openLightbox = function (src) {
        if (!lightbox) {
            return;
        }
        lightbox.querySelector('[data-lightbox-img]').src = src;
        lightbox.hidden = false;
    };
    if (lightbox) {
        var closeLightbox = function () { lightbox.hidden = true; };
        lightbox.addEventListener('click', function (event) {
            if (event.target === lightbox || event.target.hasAttribute('data-lightbox-close')) {
                closeLightbox();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !lightbox.hidden) {
                closeLightbox();
            }
        });
    }

    document.querySelectorAll('[data-image-uploader]').forEach(function (box) {
        var max = parseInt(box.dataset.max, 10) || 5;
        var limitLabel = box.dataset.limitLabel || 'par chambre';
        var input = box.querySelector('[data-photo-input]');
        var grid = box.querySelector('[data-photo-grid]');
        var addTile = box.querySelector('[data-add-tile]');
        var countBadge = box.querySelector('[data-photo-count]');
        var status = box.querySelector('[data-photo-status]');
        var picked = []; // [{file, url, tile}]

        var keptExisting = function () {
            return Array.prototype.filter.call(box.querySelectorAll('[data-remove-existing]'), function (cb) { return !cb.checked; }).length;
        };
        var total = function () { return keptExisting() + picked.length; };

        var syncInput = function () {
            var transfer = new DataTransfer();
            picked.forEach(function (item) { transfer.items.add(item.file); });
            input.files = transfer.files;
        };

        var refresh = function () {
            countBadge.textContent = total() + ' / ' + max + ' photos';
            addTile.hidden = total() >= max;
        };

        var addPicked = function (file) {
            var url = URL.createObjectURL(file);
            var tile = document.createElement('figure');
            tile.className = 'room-photo is-new';
            var img = document.createElement('img');
            img.src = url;
            img.alt = file.name;
            img.dataset.previewSrc = url;
            var badge = document.createElement('span');
            badge.className = 'room-photo__cover';
            badge.textContent = 'Nouvelle';
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'room-photo__remove';
            remove.setAttribute('aria-label', 'Retirer cette photo');
            remove.innerHTML = '<i class="far fa-times"></i>';
            tile.appendChild(img);
            tile.appendChild(badge);
            tile.appendChild(remove);
            grid.insertBefore(tile, addTile);

            var item = { file: file, url: url, tile: tile };
            picked.push(item);
            remove.addEventListener('click', function () {
                picked.splice(picked.indexOf(item), 1);
                URL.revokeObjectURL(url);
                tile.remove();
                syncInput();
                refresh();
            });
        };

        input.addEventListener('change', function () {
            var files = Array.prototype.slice.call(input.files);
            var room = max - total();
            var accepted = files.filter(function (f) { return /^image\/(jpeg|png|webp)$/.test(f.type); });
            var ignoredType = files.length - accepted.length;
            var ignoredCount = Math.max(0, accepted.length - room);
            accepted = accepted.slice(0, Math.max(0, room));

            status.textContent = accepted.length ? 'Préparation des photos…' : '';
            Promise.all(accepted.map(downsizePhoto)).then(function (ready) {
                ready.forEach(addPicked);
                syncInput();
                refresh();
                var notes = [];
                if (ignoredCount) {
                    notes.push(ignoredCount + ' photo(s) ignorée(s) : maximum ' + max + ' ' + limitLabel + '.');
                }
                if (ignoredType) {
                    notes.push(ignoredType + ' fichier(s) ignoré(s) : formats acceptés JPG, PNG, WebP.');
                }
                status.textContent = notes.join(' ');
            }).catch(function () {
                syncInput();
                status.textContent = "Une photo n'a pas pu être lue. Essayez un autre fichier.";
            });
        });

        box.querySelectorAll('[data-remove-existing]').forEach(function (cb) {
            cb.addEventListener('change', function () {
                if (!cb.checked && total() > max) {
                    cb.checked = true; // restoring it would exceed the limit
                    status.textContent = 'Retirez d\'abord une nouvelle photo : maximum ' + max + ' ' + limitLabel + '.';
                }
                cb.closest('[data-existing-photo]').classList.toggle('is-removed', cb.checked);
                refresh();
            });
            cb.closest('[data-existing-photo]').classList.toggle('is-removed', cb.checked);
        });

        grid.addEventListener('click', function (event) {
            var img = event.target.closest('img[data-preview-src]');
            if (img) {
                openLightbox(img.dataset.previewSrc);
            }
        });

        refresh();
    });
})();

// --- Tables as cards on phones ---
// Every list table of the application (a <table> with a <thead>, not marked .table-keep and not
// a "Voir les données" twin) gets .table-cards: under 768 px the CSS shows each row as a card,
// each cell labelled with its column's header (data-label). The title column (data-card-title on
// its <th>, else the first one) heads the card; « Actions » / unlabelled last columns become the
// card's buttons; a row made of one wide cell (group heading, "nothing yet") spans the card.
// Without JS the tables simply scroll sideways as before.
(function () {
    'use strict';

    // Run on the page's content at load, and again on a block replaced by the live search (window.ekTableCards).
    var cards = function (root) {
    root.querySelectorAll('table').forEach(function (table) {
        if (!table.tHead || table.classList.contains('table-keep') || table.classList.contains('table-cards') || table.closest('.dash-data, details')) {
            return;
        }

        var headers = [];
        var titleIndex = 0;
        Array.prototype.forEach.call(table.tHead.rows[table.tHead.rows.length - 1].cells, function (th) {
            for (var i = 0; i < (th.colSpan || 1); i++) {
                if (th.hasAttribute('data-card-title')) {
                    titleIndex = headers.length;
                }
                headers.push((th.textContent || '').replace(/\s+/g, ' ').trim());
            }
        });
        var last = headers.length - 1;

        Array.prototype.forEach.call(table.querySelectorAll('tbody tr, tfoot tr'), function (row) {
            var cells = row.cells;
            if (cells.length === 1 && (cells[0].colSpan || 1) > 1) {
                row.classList.add('row-full');
                return;
            }
            var column = 0;
            Array.prototype.forEach.call(cells, function (cell) {
                var label = headers[column] || '';
                if (!cell.hasAttribute('data-label')) {
                    cell.setAttribute('data-label', label);
                }
                if (column === titleIndex) {
                    cell.classList.add('cell-title');
                } else if (column === last && (label === '' || /^actions?$/i.test(label))) {
                    cell.classList.add('cell-actions');
                }
                var text = cell.textContent.replace(/\s+/g, '');
                if (column !== titleIndex && (text === '' || text === '—' || text === '-') && !cell.querySelector('img, input, select, button, a')) {
                    cell.classList.add('cell-empty');
                }
                column += cell.colSpan || 1;
            });
        });

        table.classList.add('table-cards');
    });

    // Editing grids (.table-stack: one form per line, e.g. catalogue, venues): they stay out of
    // the list cards (.table-keep) but get their labels to be stacked as forms when narrow.
    root.querySelectorAll('table.table-stack').forEach(function (table) {
        if (!table.tHead || table.classList.contains('table-stack-ready')) {
            return;
        }
        var headers = Array.prototype.map.call(table.tHead.rows[0].cells, function (th) {
            return (th.textContent || '').replace(/\s+/g, ' ').trim();
        });
        Array.prototype.forEach.call(table.tBodies[0] ? table.tBodies[0].rows : [], function (row) {
            if (row.cells.length === 1 && (row.cells[0].colSpan || 1) > 1) {
                row.classList.add('row-full');
                return;
            }
            Array.prototype.forEach.call(row.cells, function (cell, i) {
                if (!cell.hasAttribute('data-label')) {
                    cell.setAttribute('data-label', headers[i] || '');
                }
                if (i === row.cells.length - 1 && /^actions?$/i.test(headers[i] || '')) {
                    cell.classList.add('cell-actions');
                }
            });
        });
        table.classList.add('table-stack-ready');
    });
    };

    var content = document.querySelector('.admin-content');
    if (content) {
        cards(content);
    }
    window.ekTableCards = cards;
})();

// --- Instant filter of a sale's catalogue (client request, 2026-11-28) ---
// « Nouvelle vente »: typing in [data-sale-filter-input] keeps the items whose name holds every word
// (case and accents ignored), hides the empty categories, opens « Hors menu » when it holds a match.
// [Enter] never submits the sale from there; [Escape] clears the filter. The field isn't posted.
(function () {
    'use strict';

    var norm = function (text) {
        return String(text || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    };

    document.querySelectorAll('[data-sale-filter-input]').forEach(function (input) {
        var form = input.closest('form');
        var empty = form ? form.querySelector('[data-sale-filter-empty]') : null;
        if (!form) {
            return;
        }
        var apply = function () {
            var words = norm(input.value).split(/\s+/).filter(Boolean);
            var shown = 0;
            form.querySelectorAll('.sale-item').forEach(function (item) {
                var name = item.querySelector('.sale-item__name');
                var match = words.every(function (word) { return norm(name ? name.textContent : '').indexOf(word) !== -1; });
                item.hidden = !match;
                if (match) {
                    shown++;
                }
            });
            form.querySelectorAll('.sale-items').forEach(function (group) {
                var any = !!group.querySelector('.sale-item:not([hidden])');
                group.hidden = !any;
                var heading = group.previousElementSibling;
                if (heading && heading.tagName === 'H6') {
                    heading.hidden = !any;
                }
            });
            var offMenu = form.querySelector('.sale-off-menu');
            if (offMenu) {
                var anyOff = !!offMenu.querySelector('.sale-item:not([hidden])');
                if (words.length && anyOff) {
                    offMenu.open = true;
                }
                offMenu.hidden = words.length > 0 && !anyOff;
            }
            if (empty) {
                empty.hidden = !(words.length && shown === 0);
            }
        };
        input.addEventListener('input', apply);
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            } else if (event.key === 'Escape' && input.value !== '') {
                event.preventDefault();
                input.value = '';
                apply();
            }
        });
    });
})();

// --- Search as you type (client request, 2026-11-28: no « Rechercher » button to click) ---
// A search form marked data-live-search="#block, #other" fetches its page ~300 ms after the last key
// and swaps in the listed blocks (results, tabs and their counts) from the answer: no reload, so the
// field keeps its focus and caret and no key is lost. The address follows (history.replaceState),
// a request still running is cancelled by the next one, and the « Rechercher » button is hidden
// (kept for when this script doesn't run). On any failure the page is simply loaded.
(function () {
    'use strict';

    if (!window.fetch || !window.DOMParser || !window.URLSearchParams) {
        return;
    }

    document.querySelectorAll('form[data-live-search]').forEach(function (form) {
        var input = form.querySelector('input[name="q"]');
        var selectors = form.getAttribute('data-live-search').split(',').map(function (s) { return s.trim(); }).filter(Boolean);
        if (!input || !selectors.length) {
            return;
        }
        var button = form.querySelector('[type="submit"]');
        if (button) {
            button.hidden = true;
        }
        var timer = null;
        var controller = null;
        var last = input.value.trim();

        var urlFor = function () {
            var url = new URL(form.getAttribute('action') || window.location.href, window.location.href);
            var params = new URLSearchParams();
            new FormData(form).forEach(function (value, key) {
                if (String(value).trim() !== '') {
                    params.append(key, value);
                }
            });
            url.search = params.toString();
            return url;
        };

        var run = function () {
            var url = urlFor();
            if (controller) {
                controller.abort();
            }
            controller = window.AbortController ? new AbortController() : null;
            form.classList.add('is-searching');
            fetch(url.toString(), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: controller ? controller.signal : undefined })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.text();
                })
                .then(function (html) {
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var swapped = selectors.every(function (selector) {
                        var current = document.querySelector(selector);
                        var fresh = doc.querySelector(selector);
                        if (!current || !fresh) {
                            return false;
                        }
                        current.innerHTML = fresh.innerHTML;
                        if (window.ekTableCards) {
                            window.ekTableCards(current);
                        }
                        return true;
                    });
                    if (!swapped) {
                        window.location.href = url.toString();
                        return;
                    }
                    if (window.history && window.history.replaceState) {
                        window.history.replaceState(null, '', url.toString());
                    }
                    window.dispatchEvent(new Event('resize')); // cards where a table doesn't fit
                    form.classList.remove('is-searching');
                })
                .catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    window.location.href = url.toString();
                });
        };

        input.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                if (input.value.trim() === last) {
                    return;
                }
                last = input.value.trim();
                run();
            }, 300);
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            window.clearTimeout(timer);
            last = input.value.trim();
            run();
        });
    });
})();

// --- « Commandes » board refreshed every 15 s (client request, 2026-11-28) ---
// The notes change on other phones (another waitress, the réception): [data-orders-refresh] is
// fetched again and swapped in, unless the page is hidden or a field in it has the focus. An
// expired session answers the login page: nothing is swapped.
(function () {
    'use strict';

    var board = document.querySelector('[data-orders-refresh]');
    if (!board || !window.fetch || !window.DOMParser) {
        return;
    }
    window.setInterval(function () {
        var active = document.activeElement;
        if (document.hidden || (active && board.contains(active) && /^(INPUT|SELECT|TEXTAREA)$/.test(active.tagName))) {
            return;
        }
        fetch(window.location.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) { return response.ok ? response.text() : null; })
            .then(function (html) {
                var fresh = html ? new DOMParser().parseFromString(html, 'text/html').querySelector('[data-orders-refresh]') : null;
                if (fresh) {
                    board.innerHTML = fresh.innerHTML;
                }
            })
            .catch(function () {});
    }, 15000);
})();

// --- Cards only where a table doesn't fit (client request, 2026-11-28: every screen responsive) ---
// The switch follows the room each table actually has — the manager's sidebar takes 256 px, so a
// 1024 px tablet leaves ~700 px to a list — rather than the screen width: a list (.table-cards) or
// an editing grid (.table-stack-ready) becomes cards (.as-cards) when its table is wider than its
// box, or when the box is under 560 px (phones); two cards per line (.as-cards-2) from 640 px.
// Measured again on resize, on DataTables redraws (paging, search) and when a <details> opens.
(function () {
    'use strict';

    var selector = 'table.table-cards, table.table-stack-ready';
    var box = function (table) {
        // DataTables wraps the table: measure the cell that holds it, else the table's parent.
        return table.closest('.dt-layout-cell, .dt-layout-full, .table-responsive') || table.parentElement;
    };
    var measure = function () {
        var tables = Array.prototype.filter.call(document.querySelectorAll(selector), function (table) {
            return table.offsetParent !== null || table.classList.contains('as-cards');
        });
        // Write, then read everything, then write: one layout pass for all the tables.
        tables.forEach(function (table) { table.classList.remove('as-cards', 'as-cards-2'); });
        var decisions = tables.map(function (table) {
            var holder = box(table);
            var room = holder.clientWidth;
            if (room === 0) {
                return null;
            }
            return { cards: room < 560 || table.offsetWidth > room + 1, two: room >= 640 };
        });
        tables.forEach(function (table, i) {
            if (decisions[i] && decisions[i].cards) {
                table.classList.add('as-cards');
                if (decisions[i].two) {
                    table.classList.add('as-cards-2');
                }
            }
        });
    };

    var timer = null;
    var later = function () {
        window.clearTimeout(timer);
        timer = window.setTimeout(measure, 80);
    };

    measure();
    window.addEventListener('load', measure);
    window.addEventListener('resize', later);
    document.addEventListener('toggle', later, true);
    document.addEventListener('shown.bs.tab', later);
    if (window.jQuery) {
        window.jQuery(document).on('draw.dt init.dt', later);
    }
})();

// --- DataTables on every list table (client request, 2026-10-12) ---
// Same tables as the phone cards above (a <thead>, inside .admin-content), minus: .table-keep,
// the « Voir les données » twins (details / .dash-data), tables inside a form (DataTables' paging
// would drop hidden rows' fields) and inside a live-refreshed block (replaced every 15 s).
// - The server order is kept at first (order: []); clicking a header sorts. Amounts (« 25 000 F »),
//   French dates (« 05/10/2026 08h00 ») and « — » sort correctly; « Actions » / unlabelled columns don't sort.
// - Search box once there are more than 5 rows. Paging (25 per page) only when the page has no
//   server pagination: paginated lists keep their Laravel links (filters and totals cover every
//   page), DataTables then sorts and searches the rows shown.
// - A single « nothing yet » row becomes DataTables' empty message; group heading rows
//   (.table-group-row, e.g. rooms by state) are kept through RowGroup, sorting inside each group.
// Without jQuery/DataTables loaded the tables stay as they are.
(function () {
    'use strict';

    var $ = window.jQuery;
    if (!$ || !$.fn || !$.fn.dataTable) {
        return;
    }
    var DataTable = $.fn.dataTable;

    var textOf = function (data) {
        var html = typeof data === 'object' && data !== null ? (data.display || '') : String(data == null ? '' : data);
        var tmp = document.createElement('div');
        tmp.innerHTML = html;
        return (tmp.textContent || '').replace(/[\s  ]+/g, ' ').trim();
    };
    var isBlank = function (text) { return text === '' || text === '—' || text === '-'; };

    var numberRe = /^-?\d{1,3}(?: \d{3})*(?:,\d+)?(?: ?(?:F|FCFA|%|F CFA))?$|^-?\d+(?:,\d+)?(?: ?(?:F|FCFA|%))?$/;
    var dateRe = /^(\d{2})\/(\d{2})(?:\/(\d{4}))?(?:\s*(?:à\s*)?(\d{1,2})h(\d{2}))?/;

    DataTable.type('fr-num', {
        className: 'dt-type-numeric',
        detect: {
            allOf: function (d) { var t = textOf(d); return isBlank(t) || numberRe.test(t); },
            oneOf: function (d) { return numberRe.test(textOf(d)); },
        },
        order: {
            pre: function (d) {
                var t = textOf(d);
                if (isBlank(t)) { return -Infinity; }
                var n = parseFloat(t.replace(/[^\d,-]/g, '').replace(',', '.'));
                return isNaN(n) ? -Infinity : n;
            },
        },
    });

    DataTable.type('fr-date', {
        detect: {
            allOf: function (d) { var t = textOf(d); return isBlank(t) || dateRe.test(t); },
            oneOf: function (d) { return dateRe.test(textOf(d)); },
        },
        order: {
            pre: function (d) {
                var m = dateRe.exec(textOf(d));
                if (!m) { return -Infinity; }
                return Date.UTC(m[3] ? +m[3] : new Date().getFullYear(), +m[2] - 1, +m[1], m[4] ? +m[4] : 0, m[5] ? +m[5] : 0);
            },
        },
    });

    var language = {
        decimal: ',',
        thousands: ' ',
        emptyTable: 'Aucune donnée.',
        zeroRecords: 'Aucun résultat pour cette recherche.',
        info: '_START_ à _END_ sur _TOTAL_',
        infoEmpty: '0 résultat',
        infoFiltered: '(filtré sur _MAX_)',
        lengthMenu: '_MENU_ par page',
        search: '',
        searchPlaceholder: 'Rechercher…',
        loadingRecords: 'Chargement…',
        paginate: { first: '«', last: '»', next: '›', previous: '‹' },
        aria: { orderable: ' : trier par cette colonne', orderableReverse: ' : inverser le tri', orderableRemove: ' : retirer le tri' },
        entries: { _: 'lignes', 1: 'ligne' },
    };

    var serverPaged = !!document.querySelector('.admin-content .pagination');

    document.querySelectorAll('.admin-content table').forEach(function (table) {
        if (!table.tHead || !table.tBodies.length || table.classList.contains('table-keep')
            || table.closest('.dash-data, details, form, [data-live-block], [data-live-results], .modal')
            || table.querySelector('[rowspan]')) {
            return;
        }
        var body = table.tBodies[0];
        var headerRow = table.tHead.rows[table.tHead.rows.length - 1];
        var columnCount = 0;
        Array.prototype.forEach.call(headerRow.cells, function (th) { columnCount += th.colSpan || 1; });
        if (table.tHead.rows.length > 1 || columnCount !== headerRow.cells.length) {
            return; // complex headers: left alone
        }

        var rows = Array.prototype.slice.call(body.rows);
        var isWide = function (row) { return row.cells.length === 1 && (row.cells[0].colSpan || 1) > 1; };

        var isGroup = function (row) { return row.classList.contains('table-group-row') || isWide(row); };

        // Checked before touching anything: every data row must have one cell per column.
        var lonelyEmpty = rows.length === 1 && isWide(rows[0]);
        if (!lonelyEmpty && rows.some(function (row) { return !isGroup(row) && row.cells.length !== columnCount; })) {
            return; // rows with colspans: DataTables can't handle them
        }

        // « Nothing yet » row → empty message.
        var emptyText = null;
        if (lonelyEmpty) {
            emptyText = (rows[0].textContent || '').replace(/\s+/g, ' ').trim();
            body.removeChild(rows[0]);
            rows = [];
        }

        // Group heading rows → a hidden group column + RowGroup.
        var groups = [];
        var hasGroups = rows.some(isGroup);
        if (hasGroups) {
            var current = 0;
            var dataRows = [];
            rows.forEach(function (row) {
                if (isGroup(row)) {
                    groups.push(row.cells[0].innerHTML);
                    current = groups.length - 1;
                    body.removeChild(row);
                    return;
                }
                var cell = document.createElement('td');
                cell.textContent = String(current);
                row.appendChild(cell);
                dataRows.push(row);
            });
            headerRow.appendChild(document.createElement('th'));
            rows = dataRows;
        }

        var columnDefs = [];
        Array.prototype.forEach.call(headerRow.cells, function (cell, index) {
            var label = (cell.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
            if (hasGroups && index === columnCount) {
                return;
            }
            if (label === '' || label === 'actions' || label === 'action') {
                columnDefs.push({ targets: index, orderable: false, searchable: false });
            }
        });
        if (hasGroups) {
            columnDefs.push({ targets: columnCount, visible: false, searchable: false, type: 'num' });
        }

        var paging = !serverPaged && rows.length > 25;
        var searching = rows.length > 5;
        var options = {
            order: [],
            paging: paging,
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Tout']],
            searching: searching,
            info: paging,
            autoWidth: false,
            columnDefs: columnDefs,
            language: $.extend({}, language, emptyText ? { emptyTable: emptyText } : {},
                serverPaged ? { searchPlaceholder: 'Filtrer cette page…' } : {}),
            layout: {
                topStart: paging ? 'pageLength' : null,
                topEnd: searching ? 'search' : null,
                bottomStart: paging ? 'info' : null,
                bottomEnd: paging ? 'paging' : null,
            },
        };
        if (hasGroups) {
            options.orderFixed = { pre: [[columnCount, 'asc']] };
            options.rowGroup = {
                dataSrc: columnCount,
                className: 'table-group-row row-full',
                startRender: function (groupRows, group) {
                    return groups[parseInt(group, 10)] || '';
                },
            };
        }

        try {
            $(table).DataTable(options);
            table.classList.add('is-datatable');
        } catch (e) {
            if (window.console) { console.warn('DataTables', e); }
        }
    });
})();

// --- SweetAlert pop-ups (pages defining the Blade section "sweetalert", e.g. the réservations) ---
// #swalFlash carries the flashed status message and the validation errors (rendered as text,
// never as HTML). Forms with data-confirm ask through SweetAlert instead of window.confirm()
// (data-confirm-title, data-confirm-button, data-confirm-cancel, data-confirm-danger). Without SweetAlert loaded,
// the browser's confirm() is used.
(function () {
    'use strict';

    var Swal = window.Swal;
    var theme = {
        confirmButtonColor: getComputedStyle(document.documentElement).getPropertyValue('--ek-primary').trim() || '#24396b',
        cancelButtonText: 'Annuler',
        reverseButtons: true,
    };

    var flash = document.getElementById('swalFlash');
    if (flash && Swal) {
        var data = {};
        try {
            data = JSON.parse(flash.textContent || '{}');
        } catch (e) {
            data = {};
        }
        var receiptOpening = !!document.getElementById('receiptModal');

        if (data.errors && data.errors.length) {
            var list = document.createElement('ul');
            list.className = 'swal-error-list';
            data.errors.forEach(function (message) {
                var item = document.createElement('li');
                item.textContent = message;
                list.appendChild(item);
            });
            Swal.fire(Object.assign({}, theme, {
                icon: 'error',
                title: data.errors.length > 1 ? 'Veuillez corriger ces points' : 'Veuillez corriger ce point',
                html: list,
                confirmButtonText: 'Compris',
            }));
        } else if (data.status) {
            // A receipt preview may open right after a booking: a toast doesn't get in its way.
            Swal.fire({
                icon: 'success',
                title: data.status,
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: receiptOpening ? 4000 : 6000,
                timerProgressBar: true,
            });
        }
    }

    var bindConfirm = function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.confirmed === '1') {
                return;
            }
            event.preventDefault();
            var proceed = function () {
                form.dataset.confirmed = '1';
                if (!form.isConnected) {
                    // Re-rendered meanwhile (e.g. the alarm cards refresh every 15 s): send it anyway.
                    form.hidden = true;
                    document.body.appendChild(form);
                    form.submit();
                } else if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(event.submitter || undefined);
                } else {
                    form.submit();
                }
            };
            if (!Swal) {
                if (window.confirm(form.dataset.confirm)) {
                    proceed();
                }
                return;
            }
            var danger = form.hasAttribute('data-confirm-danger');
            Swal.fire(Object.assign({}, theme, {
                icon: danger ? 'warning' : 'question',
                title: form.dataset.confirmTitle || 'Confirmer',
                text: form.dataset.confirm,
                showCancelButton: true,
                confirmButtonText: form.dataset.confirmButton || 'Confirmer',
                cancelButtonText: form.dataset.confirmCancel || theme.cancelButtonText,
                confirmButtonColor: danger ? '#b53441' : theme.confirmButtonColor,
                focusCancel: danger,
            })).then(function (result) {
                if (result.isConfirmed) {
                    proceed();
                }
            });
        });
    };

    document.querySelectorAll('form[data-confirm]').forEach(bindConfirm);
    // For forms built later in the page (the end-of-stay alarm cards).
    window.ekBindConfirm = bindConfirm;
})();


// --- Live money (home page and figures dashboard) ---
// Blocks marked [data-live-block="my-cash|home-figures|staff-cash"] and numbers marked
// [data-live-value="…"] are refreshed from LiveFiguresController every 15 s while the tab is
// visible (and right away when it becomes visible again), so a payment recorded by another
// staff member shows up without reloading. The server re-renders each block with the same
// partial as the page and only sends what the user may see; a block is replaced only when its
// HTML changed (no flicker, focus kept elsewhere).
(function () {
    'use strict';

    var main = document.querySelector('main[data-live-url]');
    var blocks = document.querySelectorAll('[data-live-block]');
    var values = document.querySelectorAll('[data-live-value]');
    if (!main || !window.fetch || (!blocks.length && !values.length)) {
        return;
    }

    var LIVE_MS = 15000;
    var names = Array.prototype.map.call(blocks, function (block) { return block.dataset.liveBlock; });
    var url = main.dataset.liveUrl + '?blocs=' + encodeURIComponent(names.join(',')) + (values.length ? '&valeurs=1' : '');
    var busy = false;

    var refresh = function () {
        if (busy || document.hidden) {
            return;
        }
        busy = true;
        fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (response) { return response.ok ? response.json() : null; })
            .then(function (data) {
                if (!data) {
                    return;
                }
                blocks.forEach(function (block) {
                    var html = data.blocks ? data.blocks[block.dataset.liveBlock] : undefined;
                    if (typeof html === 'string' && block.innerHTML.trim() !== html.trim()) {
                        block.innerHTML = html; // server-rendered Blade partial (escaped there)
                        block.classList.remove('is-updated');
                        void block.offsetWidth; // restart the highlight animation
                        block.classList.add('is-updated');
                    }
                });
                values.forEach(function (node) {
                    var value = data.values ? data.values[node.dataset.liveValue] : undefined;
                    if (typeof value === 'string' && node.textContent !== value) {
                        node.textContent = value;
                    }
                });
            })
            .catch(function () { /* network hiccup: next tick */ })
            .then(function () { busy = false; });
    };

    setInterval(refresh, LIVE_MS);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            refresh();
        }
    });
})();

// « Recettes » lines: « Détails » copies the line's hidden, server-rendered detail into the shared
// #revenueLineModal (delegated: DataTables may redraw the rows). Nodes are cloned, never re-parsed.
(function () {
    var modal = document.getElementById('revenueLineModal');
    if (!modal || !window.bootstrap) {
        return;
    }
    var title = modal.querySelector('[data-line-title]');
    var body = modal.querySelector('[data-line-body]');

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-line-detail]');
        if (!button) {
            return;
        }
        var detail = button.parentElement.querySelector('.revenue-detail');
        if (!detail) {
            return;
        }
        title.textContent = button.dataset.title || 'Encaissement';
        body.replaceChildren.apply(body, Array.prototype.map.call(detail.childNodes, function (node) { return node.cloneNode(true); }));
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    });
})();

// Réservation form: « Remplacer par un nouveau client » (reservations/_form, [data-replace-client])
// — the booking's current client is no longer sent (guest_id disabled) and the new-client fields
// show, the phone becoming mandatory.
(function () {
    document.querySelectorAll('[data-replace-client]').forEach(function (box) {
        var form = box.closest('[data-client-form]');
        var guestId = form.querySelector('[data-current-client-id]');
        var fields = form.querySelector('[data-new-client]');
        var phone = form.querySelector('[data-new-client-phone]');
        // Editing: the current client's own fields, neither shown nor sent while replacing.
        var currentFields = form.querySelector('[data-current-client-fields]');
        var apply = function () {
            guestId.disabled = box.checked;
            fields.hidden = !box.checked;
            phone.required = box.checked;
            if (currentFields) {
                currentFields.hidden = box.checked;
                currentFields.querySelectorAll('[data-current-client-field]').forEach(function (field) {
                    field.disabled = box.checked;
                });
            }
        };
        box.addEventListener('change', apply);
        apply();
    });
})();

// Room board on phones: 5 rooms per page in each state tab (client request, 2026-11-10). Purely
// visual — every card stays in the page; wider screens show them all. A type heading (« Libres »)
// hides with its rooms when none of them is on the current page.
(function () {
    var panels = document.querySelectorAll('[data-room-panel]');
    if (!panels.length || !window.matchMedia) {
        return;
    }
    var perPage = 5;
    var phone = window.matchMedia('(max-width: 860px)');
    var reopenId = (document.getElementById('assignRoomModal') || {}).dataset;
    reopenId = reopenId ? reopenId.reopenRoom : '';

    Array.prototype.forEach.call(panels, function (panel) {
        var cards = Array.prototype.slice.call(panel.querySelectorAll('.room-card'));
        var pages = Math.ceil(cards.length / perPage);
        if (pages < 2) {
            return;
        }
        var boards = Array.prototype.slice.call(panel.querySelectorAll('.room-board'));
        var pager = document.createElement('nav');
        pager.className = 'room-pager';
        pager.setAttribute('aria-label', 'Pages des chambres');
        var prev = document.createElement('button');
        var next = document.createElement('button');
        var label = document.createElement('span');
        prev.type = next.type = 'button';
        prev.className = next.className = 'btn btn-outline-primary';
        prev.innerHTML = '<i class="far fa-chevron-left"></i> Précédent';
        next.innerHTML = 'Suivant <i class="far fa-chevron-right"></i>';
        label.className = 'room-pager__label';
        label.setAttribute('aria-live', 'polite');
        pager.append(prev, label, next);
        panel.appendChild(pager);

        var current = 0;
        var show = function (page, scroll) {
            current = Math.max(0, Math.min(pages - 1, page));
            var paged = phone.matches;
            cards.forEach(function (card, i) {
                card.classList.toggle('is-paged-out', paged && Math.floor(i / perPage) !== current);
            });
            boards.forEach(function (board) {
                var empty = paged && !board.querySelector('.room-card:not(.is-paged-out)');
                board.classList.toggle('is-paged-out', empty);
                var heading = board.previousElementSibling;
                if (heading && heading.classList.contains('room-type-heading')) {
                    heading.classList.toggle('is-paged-out', empty);
                }
            });
            pager.hidden = !paged;
            label.textContent = 'Page ' + (current + 1) + ' / ' + pages;
            prev.disabled = current === 0;
            next.disabled = current === pages - 1;
            if (scroll) {
                panel.scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
        };

        prev.addEventListener('click', function () { show(current - 1, true); });
        next.addEventListener('click', function () { show(current + 1, true); });
        if (phone.addEventListener) {
            phone.addEventListener('change', function () { show(current, false); });
        }
        // Start on the page of a room whose assignment modal reopens.
        var start = reopenId ? cards.findIndex(function (card) { return card.dataset.roomId === reopenId; }) : -1;
        show(start > 0 ? Math.floor(start / perPage) : 0, false);
    });
})();

// Ticked lines + one action for many (Gérant: « Supprimer la sélection » on the affectations list;
// corbeille « Restaurer » / « Supprimer définitivement »). `form[data-bulk-form]` is the form the
// checkboxes post with (`input[data-bulk-item][form=…]`, kept in the table so DataTables and the
// phone cards still apply); `[data-bulk-open="#modal"]` opens a confirmation modal listing the
// ticked lines (data-label, via textContent) and their total (data-amount); a line's own button
// (`[data-bulk-row]`) ticks only that line first. The server re-checks everything.
(function () {
    document.querySelectorAll('form[data-bulk-form]').forEach(function (form) {
        var id = form.id;
        var items = function () {
            return Array.prototype.slice.call(document.querySelectorAll('input[data-bulk-item][form="' + id + '"]'));
        };
        var checked = function () {
            return items().filter(function (input) { return input.checked; });
        };
        var all = form.querySelector('[data-bulk-all]');
        var status = form.querySelector('[data-bulk-status]');
        var fcfa = function (n) {
            return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' FCFA';
        };

        var refresh = function () {
            var list = items();
            var n = checked().length;
            form.querySelectorAll('[data-bulk-open]').forEach(function (button) { button.disabled = n === 0; });
            form.querySelectorAll('[data-bulk-n]').forEach(function (el) { el.textContent = String(n); });
            if (status) {
                status.textContent = n === 0 ? 'Aucune ligne cochée' : (n === 1 ? '1 ligne cochée' : n + ' lignes cochées');
            }
            if (all) {
                all.checked = list.length > 0 && n === list.length;
                all.indeterminate = n > 0 && n < list.length;
            }
            form.classList.toggle('is-active', n > 0);
            list.forEach(function (input) {
                var row = input.closest('tr');
                if (row) {
                    row.classList.toggle('is-selected', input.checked);
                }
            });
        };

        var openModal = function (selector) {
            var modal = selector ? document.querySelector(selector) : null;
            if (!modal || !window.bootstrap) {
                return;
            }
            var lines = checked();
            var total = lines.reduce(function (sum, input) { return sum + (parseFloat(input.dataset.amount) || 0); }, 0);
            modal.querySelectorAll('[data-bulk-n]').forEach(function (el) { el.textContent = String(lines.length); });
            modal.querySelectorAll('[data-bulk-total]').forEach(function (el) { el.textContent = fcfa(total); });
            modal.querySelectorAll('[data-bulk-list]').forEach(function (ul) {
                ul.textContent = '';
                lines.forEach(function (input) {
                    var li = document.createElement('li');
                    li.textContent = input.dataset.label || input.value;
                    ul.appendChild(li);
                });
            });
            window.bootstrap.Modal.getOrCreateInstance(modal).show();
        };

        document.addEventListener('change', function (event) {
            var target = event.target;
            if (target === all) {
                items().forEach(function (input) { input.checked = all.checked; });
                refresh();
            } else if (target.matches && target.matches('input[data-bulk-item]') && target.getAttribute('form') === id) {
                refresh();
            }
        });

        document.addEventListener('click', function (event) {
            var button = event.target.closest ? event.target.closest('[data-bulk-open]') : null;
            if (!button) {
                return;
            }
            var rowId = button.getAttribute('data-bulk-row');
            if (rowId !== null) {
                if (button.getAttribute('data-bulk-form-id') !== id) {
                    return;
                }
                items().forEach(function (input) { input.checked = input.value === rowId; });
                refresh();
            } else if (!form.contains(button)) {
                return;
            }
            if (checked().length > 0) {
                openModal(button.getAttribute('data-bulk-open'));
            }
        });

        // Never submit an empty selection (e.g. Enter in the reason field with nothing ticked).
        form.addEventListener('submit', function (event) {
            if (checked().length === 0) {
                event.preventDefault();
            }
        });

        // DataTables may redraw rows (sorting, search): keep the counter right.
        if (window.jQuery) {
            window.jQuery(document).on('draw.dt', refresh);
        }
        refresh();
    });
})();

// « Dépenses » (V2): the mandatory receipt. Phone photos are often 3–6 Mo while the server takes
// 2 Mo: an image is re-encoded in the browser (JPEG, ≤ 1600 px, which also drops EXIF/GPS) and
// put back in the file input; a PDF over 2 Mo is flagged at once. The server checks everything again.
(function () {
    'use strict';

    var MAX = 2 * 1024 * 1024;
    document.querySelectorAll('input[data-receipt-input]').forEach(function (input) {
        var form = input.form;
        var status = form ? form.querySelector('[data-receipt-status]') : null;
        var preview = form ? form.querySelector('[data-receipt-preview]') : null;
        var previewUrl = null;
        var say = function (text, bad) {
            if (status) {
                status.textContent = text;
                status.className = 'small mt-1 ' + (bad ? 'text-danger' : 'text-muted');
            }
        };
        var show = function (file) {
            if (!preview) {
                return;
            }
            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
                previewUrl = null;
            }
            if (file && /^image\//.test(file.type)) {
                previewUrl = URL.createObjectURL(file);
                preview.src = previewUrl;
                preview.hidden = false;
            } else {
                preview.hidden = true;
                preview.removeAttribute('src');
            }
        };
        var size = function (bytes) {
            return (bytes / 1024 / 1024).toFixed(1).replace('.', ',') + ' Mo';
        };
        var replace = function (file) {
            try {
                var dt = new DataTransfer();
                dt.items.add(file);
                input.files = dt.files;
                return true;
            } catch (e) {
                return false;
            }
        };
        var shrink = function (file) {
            return new Promise(function (resolve, reject) {
                var img = new Image();
                var url = URL.createObjectURL(file);
                img.onload = function () {
                    URL.revokeObjectURL(url);
                    var scale = Math.min(1, 1600 / Math.max(img.naturalWidth, img.naturalHeight));
                    var canvas = document.createElement('canvas');
                    canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
                    canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
                    canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                    canvas.toBlob(function (blob) {
                        blob ? resolve(new File([blob], 'justificatif.jpg', { type: 'image/jpeg' })) : reject(new Error('encode'));
                    }, 'image/jpeg', 0.82);
                };
                img.onerror = function () {
                    URL.revokeObjectURL(url);
                    reject(new Error('decode'));
                };
                img.src = url;
            });
        };

        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            show(null);
            if (!file) {
                say('', false);
                return;
            }
            if (file.type === 'application/pdf') {
                say(file.size > MAX ? 'Ce PDF fait ' + size(file.size) + ' : 2 Mo au maximum.' : 'PDF prêt (' + size(file.size) + ').', file.size > MAX);
                return;
            }
            if (!/^image\//.test(file.type)) {
                say('Choisissez une photo (JPG, PNG, WebP) ou un PDF.', true);
                return;
            }
            if (file.size <= MAX && file.type !== 'image/heic') {
                say('Photo prête (' + size(file.size) + ').', false);
                show(file);
                return;
            }
            say('Réduction de la photo…', false);
            shrink(file).then(function (small) {
                if (small.size <= MAX && replace(small)) {
                    say('Photo réduite et prête (' + size(small.size) + ').', false);
                    show(small);
                } else {
                    say('Photo trop lourde (' + size(file.size) + ') : 2 Mo au maximum. Reprenez-la de plus loin ou envoyez un PDF.', true);
                }
            }).catch(function () {
                say('Cette photo ne peut pas être lue ici : prenez-la en JPG ou envoyez un PDF.', true);
            });
        });
    });
})();

// « Planning » (V2): a click on a free spot of a room's line opens the existing screens —
// the réservation form pre-filled (room, date, time) for a future slot, or the board's
// assignment modal for a room free right now. Display only: those screens re-check everything.
(function () {
    'use strict';

    var box = document.querySelector('[data-planning]');
    if (!box) {
        return;
    }
    var start = parseInt(box.dataset.start, 10);
    var end = parseInt(box.dataset.end, 10);
    var now = parseInt(box.dataset.now, 10);
    var offset = parseInt(box.dataset.offset || '0', 10); // server time zone, in seconds
    var view = box.dataset.view;
    var dayStart = parseInt(box.dataset.dayStart || '21600', 10); // business day start, seconds after midnight
    var bookUrl = box.dataset.bookUrl;
    var assignUrl = box.dataset.assignUrl;
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    // Date / time as the server sees them (its own time zone, whatever the browser's).
    var parts = function (ts) {
        var d = new Date((ts + offset) * 1000);
        return { date: d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()), time: pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) };
    };
    var nextHour = function (ts) { return Math.ceil((ts + 60) / 3600) * 3600; };

    // Open on the « now » line when the timeline is wider than the screen (phones, day view).
    var nowLine = box.querySelector('.plan-now');
    if (nowLine && box.scrollWidth > box.clientWidth) {
        var roomCol = box.querySelector('.plan-room');
        box.scrollLeft = Math.max(0, nowLine.offsetLeft + (roomCol ? roomCol.offsetWidth : 0) - box.clientWidth / 3);
    }

    box.addEventListener('click', function (event) {
        var track = event.target.closest('[data-plan-track]');
        if (!track || event.target.closest('.plan-block') || track.hasAttribute('data-out')) {
            return;
        }
        var rect = track.getBoundingClientRect();
        var ratio = Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width));
        var at = start + ratio * (end - start);
        // The clicked column: one hour (Jour) or one business day (Semaine / Mois).
        var step = view === 'jour' ? 3600 : 86400;
        var colStart = start + Math.floor((at - start) / step) * step;
        var colEnd = colStart + step;

        if (colStart <= now && now < colEnd && track.hasAttribute('data-free-now') && assignUrl) {
            window.location.href = assignUrl + '?affecter=' + encodeURIComponent(track.dataset.room) + '#disponible';
            return;
        }
        if (colEnd <= now || !bookUrl) {
            return;
        }
        // Future slot: the hour clicked (Jour), else 14:00 that day — never in the past.
        var arrival = view === 'jour' ? colStart : colStart + (14 * 3600 - dayStart);
        if (arrival <= now) {
            arrival = nextHour(now);
        }
        var p = parts(arrival);
        window.location.href = bookUrl + '?chambre=' + encodeURIComponent(track.dataset.room) + '&date=' + p.date + '&heure=' + encodeURIComponent(p.time);
    });
})();

// Folding menu groups (client request, 2026-11-24): « Site web » and « Configuration » in the
// sidebar (mode complet) and the « Plus » menu (mode simple). One group open at a time.
// - Computers with a mouse (hover + fine pointer, wider than 860 px): « fly-out » — the group's
//   links open in a panel right next to the menu on hover (to the right, or to the left when the
//   screen has no room), also on click / Enter / → ; Échap or ← closes it. The panel is
//   position: fixed (placed here), so neither the sidebar's nor the « Plus » menu's scrolling
//   clips it; the « Plus » menu stops scrolling while a panel is open (.has-flyout).
// - Phones / tablets (no hover): the group unfolds in place on tap, as before; the group of the
//   current page is rendered open by the server. Display only: every link stays as it was.
(function () {
    'use strict';

    var groups = Array.prototype.slice.call(document.querySelectorAll('[data-nav-group]'));
    if (!groups.length) {
        return;
    }

    var flyoutQuery = window.matchMedia ? window.matchMedia('(hover: hover) and (pointer: fine) and (min-width: 861px)') : null;
    var flyout = false;
    var closeTimer = null;
    var CLOSE_DELAY = 300; // lets the pointer cross the gap between the line and its panel

    var parts = function (group) {
        var toggle = group.querySelector('[data-nav-group-toggle]');
        var items = toggle ? document.getElementById(toggle.getAttribute('aria-controls')) : null;
        return { toggle: toggle, items: items };
    };
    var isOpen = function (group) {
        var p = parts(group);
        return !!p.toggle && p.toggle.getAttribute('aria-expanded') === 'true';
    };
    // The menu the group belongs to: the « Plus » dropdown or the sidebar.
    var menuOf = function (group) {
        return group.closest('.simple-nav__menu') || group.closest('.admin-sidebar') || group.parentElement;
    };

    // Fly-out panel: right next to the menu, to the right when it fits, otherwise to the left;
    // kept inside the screen vertically. Fixed coordinates are corrected by the panel's real
    // containing block (a transformed / filtered ancestor, e.g. the « Plus » menu).
    var place = function (group) {
        var p = parts(group);
        var items = p.items;
        var menuBox = menuOf(group).getBoundingClientRect();
        var lineBox = p.toggle.getBoundingClientRect();
        var gap = 6;
        var margin = 8;

        items.style.left = '0px';
        items.style.top = '0px';
        var origin = items.getBoundingClientRect();
        var width = items.offsetWidth;
        var height = items.offsetHeight;

        var left = menuBox.right + gap;
        if (left + width > window.innerWidth - margin && menuBox.left - gap - width >= margin) {
            left = menuBox.left - gap - width;
        }
        var top = Math.max(margin, Math.min(lineBox.top - 8, window.innerHeight - margin - height));

        items.style.left = (left - origin.left) + 'px';
        items.style.top = (top - origin.top) + 'px';
        items.dataset.side = left < menuBox.left ? 'left' : 'right';
    };

    var setOpen = function (group, open) {
        var p = parts(group);
        if (!p.toggle || !p.items) {
            return;
        }
        p.toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        p.items.hidden = !open;
        if (flyout) {
            var menu = group.closest('.simple-nav__menu');
            if (open) {
                if (menu) {
                    menu.classList.add('has-flyout');
                }
                place(group);
            } else {
                p.items.style.left = '';
                p.items.style.top = '';
                if (menu && !groups.some(function (g) { return g !== group && isOpen(g) && g.closest('.simple-nav__menu') === menu; })) {
                    menu.classList.remove('has-flyout');
                }
            }
        }
    };

    var closeSiblings = function (group) {
        if (!group.parentElement) {
            return;
        }
        Array.prototype.forEach.call(group.parentElement.children, function (other) {
            if (other !== group && other.hasAttribute('data-nav-group')) {
                setOpen(other, false);
            }
        });
    };
    var open = function (group) {
        clearTimeout(closeTimer);
        closeSiblings(group);
        if (!isOpen(group)) {
            setOpen(group, true);
        }
    };
    var closeAll = function () {
        clearTimeout(closeTimer);
        groups.forEach(function (group) {
            if (isOpen(group)) {
                setOpen(group, false);
            }
        });
    };

    // Switching between the two behaviours (window resized, mouse plugged…).
    var applyMode = function () {
        var wanted = !!(flyoutQuery && flyoutQuery.matches);
        if (wanted === flyout && document.documentElement.hasAttribute('data-nav-mode')) {
            return;
        }
        if (wanted) {
            // A panel never floats open on its own: all closed, the current page's line stays marked.
            closeAll();
            flyout = true;
        } else {
            closeAll();
            flyout = false;
            groups.forEach(function (group) {
                if (parts(group).toggle.classList.contains('is-current')) {
                    setOpen(group, true);
                }
            });
        }
        document.documentElement.setAttribute('data-nav-mode', flyout ? 'flyout' : 'fold');
        document.documentElement.classList.toggle('nav-flyout', flyout);
    };

    groups.forEach(function (group) {
        var p = parts(group);
        if (!p.toggle || !p.items) {
            return;
        }

        p.toggle.addEventListener('click', function (event) {
            // Inside the « Plus » dropdown, opening a group must not close the menu.
            event.stopPropagation();
            if (flyout) {
                open(group); // hover already opened it: a click never closes it by surprise
                return;
            }
            var opening = !isOpen(group);
            if (opening) {
                closeSiblings(group);
            }
            setOpen(group, opening);
        });

        // The panel stays a DOM child of its group: leaving the group = leaving line and panel.
        group.addEventListener('mouseenter', function () {
            if (flyout) {
                open(group);
            }
        });
        group.addEventListener('mouseleave', function () {
            if (flyout) {
                clearTimeout(closeTimer);
                closeTimer = setTimeout(function () { setOpen(group, false); }, CLOSE_DELAY);
            }
        });

        group.addEventListener('keydown', function (event) {
            if (!flyout) {
                return;
            }
            if (event.key === 'ArrowRight' && event.target === p.toggle) {
                event.preventDefault();
                open(group);
                var first = p.items.querySelector('a');
                if (first) {
                    first.focus();
                }
            }
        });
    });

    // Échap / ← inside an open panel: closes that panel only and returns to its line. Listened on
    // window in the capture phase, before Bootstrap's own (delegated, capture) Échap handler,
    // which would otherwise close the whole « Plus » menu.
    window.addEventListener('keydown', function (event) {
        if (!flyout || (event.key !== 'Escape' && event.key !== 'ArrowLeft')) {
            return;
        }
        var group = groups.filter(function (g) { return isOpen(g) && parts(g).items.contains(event.target); })[0];
        if (!group) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        setOpen(group, false);
        parts(group).toggle.focus();
    }, true);

    // Panels follow their menu: closed when the « Plus » menu closes, the page / sidebar
    // scrolls or the window is resized.
    document.addEventListener('hide.bs.dropdown', function () {
        if (flyout) {
            closeAll();
        }
    });
    var closeOnMove = function (event) {
        if (!flyout) {
            return;
        }
        // Scrolling inside an open panel itself is fine.
        if (event && event.target && event.target.nodeType === 1 && groups.some(function (g) { return parts(g).items && parts(g).items.contains(event.target); })) {
            return;
        }
        closeAll();
    };
    window.addEventListener('scroll', closeOnMove, true);
    window.addEventListener('resize', function () {
        closeOnMove();
        applyMode();
    });
    if (flyoutQuery && flyoutQuery.addEventListener) {
        flyoutQuery.addEventListener('change', applyMode);
    }
    // The current page's group is the one the server rendered open: remembered once, so it is
    // unfolded again in the « fold » mode (phones) and its line marked in the fly-out mode.
    groups.forEach(function (group) {
        if (isOpen(group)) {
            parts(group).toggle.classList.add('is-current');
        }
    });
    applyMode();
})();

// Log-out of the receptionist on duty (client request, 2026-11-25): « Terminer aussi votre service ? »
// — yes: her period ends (the next receptionist takes the service when she logs in); no: she only
// logs out and stays on duty. Sent as end_duty (AuthController@logout). Without SweetAlert: confirm().
(function () {
    'use strict';

    document.querySelectorAll('form[data-logout-duty]').forEach(function (form) {
        var field = form.querySelector('[data-end-duty]');
        form.addEventListener('submit', function (event) {
            if (form.dataset.answered === '1' || !field) {
                return;
            }
            event.preventDefault();
            var send = function (endDuty) {
                field.value = endDuty ? '1' : '0';
                form.dataset.answered = '1';
                form.submit();
            };
            if (window.Swal && typeof window.Swal.fire === 'function') {
                window.Swal.fire({
                    title: 'Terminer aussi votre service ?',
                    text: 'Si vous partez, terminez votre service : la prochaine réceptionniste le prendra à sa connexion.',
                    icon: 'question',
                    showDenyButton: true,
                    showCancelButton: true,
                    confirmButtonText: 'Oui, terminer mon service',
                    denyButtonText: 'Non, me déconnecter seulement',
                    cancelButtonText: 'Annuler',
                }).then(function (result) {
                    if (result.isConfirmed) {
                        send(true);
                    } else if (result.isDenied) {
                        send(false);
                    }
                });
                return;
            }
            send(window.confirm('Terminer aussi votre service ?\n\nOK : terminer mon service et me déconnecter.\nAnnuler : me déconnecter seulement.'));
        });
    });
})();

// Sale of a service (restaurant, beach & pool — sales/create, form[data-sale-form]): − / + buttons,
// live total (catalogue prices × quantities − discount) pre-filling the encaissement, and the
// encaissement hidden and not sent when the sale is charged to a room. Display only: the server
// computes the total from the catalogue and re-checks everything.
(function () {
    'use strict';

    var form = document.querySelector('form[data-sale-form]');
    if (!form) {
        return;
    }
    var qtys = Array.prototype.slice.call(form.querySelectorAll('[data-sale-qty]'));
    var discountInput = form.querySelector('[data-sale-discount]');
    var totalBox = form.querySelector('[data-sale-total]');
    var room = form.querySelector('[data-sale-room]');
    var payment = form.querySelector('[data-sale-payment]');
    var roomNote = form.querySelector('[data-sale-room-note]');
    var lines = payment ? payment.querySelector('[data-payment-lines]') : null;
    var number = function (value) { return parseInt(String(value || '').replace(/\D/g, ''), 10) || 0; };
    var fcfa = function (value) { return String(Math.round(value)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' F'; };

    var refresh = function () {
        // One sale per service (an order round may mix restaurant and bar): taxes per service.
        var byService = {};
        qtys.forEach(function (input) {
            var key = input.dataset.department || '';
            byService[key] = (byService[key] || 0) + Math.max(0, number(input.value)) * (parseFloat(input.dataset.price) || 0);
        });
        var subtotal = Object.keys(byService).reduce(function (sum, key) { return sum + byService[key]; }, 0);
        var discount = Math.min(number(discountInput ? discountInput.value : 0), subtotal);
        var tax = 0;
        if (window.ekTaxes) {
            var rules = {};
            try { rules = JSON.parse(form.dataset.taxRules || '{}') || {}; } catch (e) { rules = {}; }
            Object.keys(byService).forEach(function (key) {
                // The discount only exists on a single-service sale.
                var net = byService[key] - (discountInput ? discount : 0);
                tax += window.ekTaxes.amount(Array.isArray(rules[key]) ? rules[key] : [], null, net, 1, 1);
            });
        }
        var total = subtotal - discount + tax;
        totalBox.textContent = 'Total : ' + fcfa(total)
            + (discount > 0 ? ' (remise de ' + fcfa(discount) + ' déduite)' : '')
            + (tax > 0 ? ' (dont taxes ' + fcfa(tax) + ')' : '');

        var charged = room && room.value !== '';
        if (payment) {
            payment.hidden = charged;
            payment.querySelectorAll('input, select, button').forEach(function (field) { field.disabled = charged; });
        }
        if (roomNote) {
            roomNote.hidden = !charged;
        }
        if (lines && lines.paymentLines && !charged) {
            lines.paymentLines.setDue(total);
        }
    };

    form.addEventListener('click', function (event) {
        var button = event.target.closest('[data-qty-step]');
        if (!button) {
            return;
        }
        var input = button.parentElement.querySelector('[data-sale-qty]');
        var max = parseInt(input.max, 10) || 999;
        input.value = Math.min(max, Math.max(0, number(input.value) + parseInt(button.dataset.qtyStep, 10)));
        refresh();
    });
    qtys.forEach(function (input) { input.addEventListener('input', refresh); });
    if (discountInput) {
        discountInput.addEventListener('input', refresh);
    }
    if (room) {
        room.addEventListener('change', refresh);
    }
    refresh();
})();

// Room booking (meetings & events — events/form, form[data-event-form]): the venue's rate for the
// chosen formula, its capacity, − / + on the services and the live total (pre-filling nothing:
// the deposit is typed). Display only: the server prices everything and re-checks the capacity.
(function () {
    'use strict';

    var form = document.querySelector('form[data-event-form]');
    if (!form) {
        return;
    }
    var venue = form.querySelector('[data-event-venue]');
    var rateHint = form.querySelector('[data-event-rate]');
    var participants = form.querySelector('[data-event-participants]');
    var capacityHint = form.querySelector('[data-event-capacity]');
    var discountInput = form.querySelector('[data-event-discount]');
    var totalBox = form.querySelector('[data-event-total]');
    var lines = form.querySelector('[data-payment-lines]');
    var qtys = Array.prototype.slice.call(form.querySelectorAll('[data-event-qty]'));
    var number = function (value) { return parseInt(String(value || '').replace(/\D/g, ''), 10) || 0; };
    var fcfa = function (value) { return String(Math.round(value)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' F'; };

    var refresh = function () {
        var option = venue && venue.value !== '' ? venue.options[venue.selectedIndex] : null;
        var formula = form.querySelector('[data-event-formula]:checked');
        var rate = option ? parseFloat(formula && formula.value === 'journee' ? option.dataset.day : option.dataset.half) || 0 : 0;
        rateHint.textContent = option ? 'Salle : ' + fcfa(rate) : '';

        var capacity = option ? parseInt(option.dataset.capacity, 10) || 0 : 0;
        var tooMany = capacity > 0 && number(participants.value) > capacity;
        capacityHint.textContent = capacity ? (tooMany ? 'Trop de participants : ' + capacity + ' au plus dans cette salle.' : 'Capacité : ' + capacity + ' personnes.') : '';
        capacityHint.classList.toggle('text-danger', tooMany);

        var services = qtys.reduce(function (sum, input) { return sum + Math.max(0, number(input.value)) * (parseFloat(input.dataset.price) || 0); }, 0);
        var subtotal = rate + services;
        var discount = Math.min(number(discountInput ? discountInput.value : 0), subtotal);
        var tax = window.ekTaxes ? window.ekTaxes.amount(window.ekTaxes.parse(form.dataset.taxRules), null, subtotal - discount, 1, 1) : 0;
        totalBox.textContent = 'Total : ' + fcfa(subtotal - discount + tax)
            + (discount > 0 ? ' (remise de ' + fcfa(discount) + ' déduite)' : '')
            + (tax > 0 ? ' (dont taxes ' + fcfa(tax) + ')' : '');
        if (lines && lines.paymentLines) {
            lines.paymentLines.setDue(subtotal - discount + tax);
        }
    };

    form.addEventListener('click', function (event) {
        var button = event.target.closest('[data-qty-step]');
        if (!button) {
            return;
        }
        var input = button.parentElement.querySelector('[data-event-qty]');
        input.value = Math.min(parseInt(input.max, 10) || 999, Math.max(0, number(input.value) + parseInt(button.dataset.qtyStep, 10)));
        refresh();
    });
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    refresh();
})();


// Group booking (reservation-groups/create, form[data-group-form] — client request, 2026-12-14):
// the company picker, the lines « room type × number of rooms » (add / remove, re-indexed), and a
// live check of the free rooms (GET data-availability-url, read only: nothing is held) showing the
// rooms that would be given, the shortages, the total and the capacity warning. Everything is
// re-checked and re-picked by the server when the form is sent. Text only (textContent).
(function () {
    'use strict';

    var form = document.querySelector('form[data-group-form]');
    if (!form) {
        return;
    }
    var list = form.querySelector('[data-group-lines]');
    var template = form.querySelector('[data-group-line-template]');
    var result = form.querySelector('[data-group-result]');
    var totalBox = form.querySelector('[data-group-total]');
    var partialBox = form.querySelector('[data-accept-partial-box]');
    var payments = form.querySelector('[data-payment-lines]');
    var unitLabels = {};
    try { unitLabels = JSON.parse(form.dataset.unitLabels || '{}'); } catch (e) { unitLabels = {}; }
    var fcfa = function (value) { return String(Math.round(value)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' FCFA'; };
    var lines = function () { return Array.prototype.slice.call(list.querySelectorAll('[data-group-line]')); };
    var mode = function () {
        var checked = form.querySelector('[data-group-mode]:checked');
        return checked ? checked.value : '';
    };

    // Company: an existing one or a new one — the other part is hidden and not posted.
    var applyCompany = function () {
        var choice = form.querySelector('[data-company-choice]:checked');
        var isNew = choice && choice.value === 'new';
        [['[data-company-existing]', !isNew], ['[data-company-new]', isNew]].forEach(function (pair) {
            var box = form.querySelector(pair[0]);
            if (!box) {
                return;
            }
            box.hidden = !pair[1];
            box.querySelectorAll('input, select').forEach(function (field) { field.disabled = !pair[1]; });
        });
    };
    form.querySelectorAll('[data-company-choice]').forEach(function (radio) { radio.addEventListener('change', applyCompany); });

    var reindex = function () {
        lines().forEach(function (line, i) {
            line.querySelectorAll('[data-field]').forEach(function (field) {
                field.name = 'lines[' + i + '][' + field.dataset.field + ']';
            });
            line.querySelector('[data-remove-group-line]').hidden = lines().length === 1;
        });
    };

    // Types that don't offer the mode can't be chosen; the duration label follows the mode.
    var applyMode = function () {
        var current = mode();
        lines().forEach(function (line) {
            var select = line.querySelector('[data-field="room_type_id"]');
            Array.prototype.forEach.call(select.options, function (option) {
                if (option.value !== '') {
                    option.disabled = option.dataset[current] !== '1';
                }
            });
            if (select.selectedIndex > 0 && select.options[select.selectedIndex].disabled) {
                select.value = '';
            }
            var unit = line.querySelector('[data-group-unit]');
            if (unit && unitLabels[current]) {
                unit.textContent = unitLabels[current];
            }
        });
    };

    var add = function () {
        var last = lines()[lines().length - 1];
        var fragment = template.content.cloneNode(true);
        var line = fragment.querySelector('[data-group-line]');
        // A starting point: the previous line's arrival and duration (people coming later change them).
        if (last) {
            ['arrival_date', 'arrival_time', 'duration'].forEach(function (field) {
                line.querySelector('[data-field="' + field + '"]').value = last.querySelector('[data-field="' + field + '"]').value;
            });
        }
        list.appendChild(fragment);
        reindex();
        applyMode();
        schedule();
    };
    form.querySelector('[data-add-group-line]').addEventListener('click', add);
    list.addEventListener('click', function (event) {
        var button = event.target.closest('[data-remove-group-line]');
        if (button && lines().length > 1) {
            button.closest('[data-group-line]').remove();
            reindex();
            schedule();
        }
    });

    var el = function (tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    };

    var setTotal = function (total, taxes) {
        totalBox.textContent = total === null ? '—' : 'Total estimé : ' + fcfa(total) + (taxes > 0 ? ' (dont taxes ' + fcfa(taxes) + ')' : '');
        if (payments && payments.paymentLines) {
            payments.paymentLines.setDue(total === null ? '' : total);
        }
    };

    var render = function (data) {
        result.textContent = '';
        var shortage = data.shortages && data.shortages.length > 0;
        var table = el('div', 'group-check__lines');
        data.lines.forEach(function (line) {
            var row = el('div', 'group-check__line' + (line.booked < line.requested ? ' is-short' : ''));
            row.appendChild(el('strong', '', line.type + ' : ' + line.booked + ' / ' + line.requested + ' chambre' + (line.requested > 1 ? 's' : '')));
            row.appendChild(el('span', 'text-muted', ' — ' + line.arrival + ' → ' + line.departure + ' (' + line.duration + ') — ' + fcfa(line.amount)));
            if (line.rooms.length) {
                row.appendChild(el('div', 'small', 'Chambres : ' + line.rooms.join(', ')));
            }
            table.appendChild(row);
        });
        result.appendChild(table);
        result.appendChild(el('div', 'fw-semibold mt-2', data.rooms + ' chambre' + (data.rooms > 1 ? 's' : '') + ' sur ' + data.requested + ' demandée' + (data.requested > 1 ? 's' : '')
            + (data.capacity ? ' · capacité ' + data.capacity + ' adulte' + (data.capacity > 1 ? 's' : '') : '')));
        (data.shortages || []).forEach(function (text) { result.appendChild(el('div', 'text-danger small', text)); });
        (data.warnings || []).forEach(function (text) { result.appendChild(el('div', 'text-warning-emphasis small', '⚠ ' + text)); });
        partialBox.hidden = !shortage;
        setTotal(data.rooms > 0 ? data.total : null, data.taxes || 0);
    };

    var renderErrors = function (errors) {
        result.textContent = '';
        errors.forEach(function (text) { result.appendChild(el('div', 'text-muted small', text)); });
        setTotal(null);
    };

    // Only the latest answer is shown (a slower earlier one is ignored).
    var counter = 0;
    var hint = result.innerHTML;
    var incomplete = function () {
        return !mode() || lines().some(function (line) {
            return ['room_type_id', 'quantity', 'arrival_date', 'arrival_time', 'duration'].some(function (field) {
                return line.querySelector('[data-field="' + field + '"]').value === '';
            });
        });
    };
    var check = function () {
        var ticket = ++counter;
        // Nothing to ask the server until every line has its type, number, arrival and duration.
        if (incomplete()) {
            result.innerHTML = hint; // the server-rendered hint (static text)
            partialBox.hidden = !form.querySelector('[name="accept_partial"]').checked;
            setTotal(null);
            return;
        }
        var params = new URLSearchParams();
        new FormData(form).forEach(function (value, key) {
            if (key === 'pricing_mode' || key === 'expected_people' || key === 'discount_percent' || key.indexOf('lines[') === 0) {
                params.append(key, value);
            }
        });
        fetch(form.dataset.availabilityUrl + '?' + params.toString(), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (response) {
                return response.json().then(function (body) { return { ok: response.ok, body: body }; });
            })
            .then(function (answer) {
                if (ticket !== counter) {
                    return;
                }
                if (answer.ok) {
                    render(answer.body);
                } else {
                    renderErrors(answer.body && answer.body.errors ? answer.body.errors : ['Vérification impossible pour le moment.']);
                }
            })
            .catch(function () {
                if (ticket === counter) {
                    renderErrors(['Vérification impossible pour le moment (connexion).']);
                }
            });
    };
    var timer = null;
    var schedule = function () {
        window.clearTimeout(timer);
        timer = window.setTimeout(check, 350);
    };

    form.addEventListener('change', function (event) {
        if (event.target.matches('[data-group-mode]')) {
            applyMode();
        }
        if (!event.target.closest('[data-payment-lines]') && !event.target.matches('[name="accept_partial"]')) {
            schedule();
        }
    });
    form.addEventListener('input', function (event) {
        if (event.target.closest('[data-group-lines]') || event.target.matches('#expected_people, [data-group-discount]')) {
            schedule();
        }
    });

    applyCompany();
    reindex();
    applyMode();
    schedule();
})();

// Group booking, step 2 (reservation-groups/show, [data-attribute-modal] — client request
// 2026-12-15): « Attribuer » on a room opens the attribution window with that room chosen;
// « Accueillir un salarié » opens it on the first room ready. Reopened after a refused
// attribution (data-reopen), or from an « Attribuer » link elsewhere (?attribuer=ID).
(function () {
    'use strict';

    var modal = document.querySelector('[data-attribute-modal]');
    if (!modal || !window.bootstrap) {
        return;
    }
    var select = modal.querySelector('[data-attribute-room]');
    var instance = window.bootstrap.Modal.getOrCreateInstance(modal);
    var open = function (reservationId) {
        if (reservationId && select.querySelector('option[value="' + String(parseInt(reservationId, 10)) + '"]')) {
            select.value = String(parseInt(reservationId, 10));
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        instance.show();
    };

    document.querySelectorAll('[data-attribute-open]').forEach(function (button) {
        button.addEventListener('click', function () { open(button.dataset.attributeOpen); });
    });
    modal.addEventListener('shown.bs.modal', function () {
        var name = modal.querySelector('#attribute-last-name');
        if (name) {
            name.focus();
        }
    });
    if (modal.hasAttribute('data-reopen')) {
        open(modal.dataset.reopen);
    }
})();

/* Group bookings: employees expected but not arrived yet — silent alert (no sound). One card per
   group from /admin/alertes/arrivees-groupes, polled every 60 s while the tab is visible. « Masquer »
   remembers, in this browser, which late rooms were seen: the card comes back only when another
   room of the group becomes late. Everything is written with textContent. */
(function () {
    var box = document.getElementById('groupArrivalAlerts');
    if (!box || !box.dataset.feedUrl || !window.fetch) {
        return;
    }
    var KEY = 'ek.hiddenGroupArrivals';
    var hidden = {};
    try {
        hidden = JSON.parse(window.localStorage.getItem(KEY) || '{}') || {};
    } catch (e) {
        hidden = {};
    }
    var save = function () {
        try {
            window.localStorage.setItem(KEY, JSON.stringify(hidden));
        } catch (e) { /* private mode: hidden for this page only */ }
    };
    var node = function (tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined) { n.textContent = text; }
        return n;
    };
    var isHidden = function (group) {
        var seen = hidden[String(group.id)];
        if (!Array.isArray(seen)) { return false; }
        return (group.rooms || []).every(function (id) { return seen.indexOf(id) !== -1; });
    };
    var render = function (groups) {
        var live = {};
        groups.forEach(function (g) { live[String(g.id)] = true; });
        // Forget groups no longer late, so the storage doesn't grow forever.
        Object.keys(hidden).forEach(function (id) { if (!live[id]) { delete hidden[id]; } });
        save();

        box.textContent = '';
        // The group page already says it (banner + badges): no card for the group shown.
        var here = window.location.pathname.replace(/\/+$/, '');
        var shown = function (g) {
            try { return new URL(g.url, window.location.href).pathname.replace(/\/+$/, '') === here; } catch (e) { return false; }
        };
        var visible = groups.filter(function (g) { return !isHidden(g) && !shown(g); });
        // Phones / installed app: several groups make one summary card, so the screen stays usable.
        var phone = window.matchMedia && window.matchMedia('(max-width: 860px)').matches;
        if (phone && visible.length > 1) {
            var total = visible.reduce(function (sum, g) { return sum + (Number(g.late) || 0); }, 0);
            var summary = node('div', 'group-arrival-alert');
            summary.setAttribute('role', 'status');
            summary.appendChild(node('div', 'group-arrival-alert__title', 'Salariés non arrivés'));
            summary.appendChild(node('p', 'group-arrival-alert__details',
                total + (total > 1 ? ' salariés attendus non arrivés' : ' salarié attendu non arrivé')
                + ' · ' + visible.length + ' groupes.'));
            var row = node('div', 'd-flex gap-2 flex-wrap');
            if (box.dataset.groupsUrl) {
                var all = node('a', 'btn btn-sm btn-danger', 'Voir les groupes');
                all.href = box.dataset.groupsUrl;
                row.appendChild(all);
            }
            var hideAll = node('button', 'btn btn-sm btn-outline-danger', 'Masquer');
            hideAll.type = 'button';
            hideAll.addEventListener('click', function () {
                visible.forEach(function (g) { hidden[String(g.id)] = (g.rooms || []).slice(); });
                save();
                summary.remove();
            });
            row.appendChild(hideAll);
            summary.appendChild(row);
            box.appendChild(summary);
            return;
        }
        visible.forEach(function (g) {
            var card = node('div', 'group-arrival-alert');
            card.setAttribute('role', 'status');
            card.appendChild(node('div', 'group-arrival-alert__title', (g.company || 'Groupe') + ' — ' + g.reference));
            var n = Number(g.late) || 0;
            card.appendChild(node('p', 'group-arrival-alert__details',
                n + (n > 1 ? ' salariés attendus non arrivés' : ' salarié attendu non arrivé')
                + ' (arrivée prévue le ' + g.since + ').'));
            var actions = node('div', 'd-flex gap-2 flex-wrap');
            var link = node('a', 'btn btn-sm btn-danger', 'Voir le groupe');
            if (/^(https?:)?\//.test(String(g.url || ''))) { link.href = g.url; }
            actions.appendChild(link);
            var hide = node('button', 'btn btn-sm btn-outline-danger', 'Masquer');
            hide.type = 'button';
            hide.addEventListener('click', function () {
                hidden[String(g.id)] = (g.rooms || []).slice();
                save();
                card.remove();
            });
            actions.appendChild(hide);
            card.appendChild(actions);
            box.appendChild(card);
        });
    };
    var busy = false;
    var poll = function () {
        if (busy || document.hidden) { return; }
        busy = true;
        fetch(box.dataset.feedUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) { if (Array.isArray(data)) { render(data); } })
            .catch(function () { /* offline: try again later */ })
            .then(function () { busy = false; });
    };
    poll();
    window.setInterval(poll, 60000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
})();

/* Configuration → Taxes et frais: the fixed amount's base only shows for « Montant fixe », and the
   unit follows the calculation (% / FCFA). Display only. */
(function () {
    document.querySelectorAll('form[data-tax-form]').forEach(function (form) {
        var base = form.querySelector('[data-tax-base]');
        var unit = form.querySelector('[data-tax-unit]');
        var refresh = function () {
            var checked = form.querySelector('[data-tax-calculation]:checked');
            var fixed = checked && checked.value === 'montant';
            if (base) { base.hidden = !fixed; }
            if (unit) { unit.textContent = fixed ? 'FCFA' : '%'; }
        };
        form.querySelectorAll('[data-tax-calculation]').forEach(function (radio) { radio.addEventListener('change', refresh); });
        refresh();
    });
})();
