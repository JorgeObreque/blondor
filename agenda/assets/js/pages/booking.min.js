/* ----------------------------------------------------------------------------
 * Blondor - Reserva pública, móvil primero
 *
 * Reemplaza el asistente de 4 pasos de Easy!Appointments por el flujo de Fresha y Booksy:
 *   1. Servicio: lista por familia con duración y precio; un toque elige y avanza. Los servicios que se cobran
 *      según el largo muestran el precio de cada largo y preguntan «¿Qué largo tienes?» con una infografía.
 *   2. Día y hora: tira de días (los sin horas aparecen apagados) y horas agrupadas en mañana, tarde y noche.
 *   3. Tus datos y confirmar: resumen de la cita, formulario corto y un solo botón.
 * La profesional solo se pregunta cuando más de una hace el servicio. El botón «atrás» del teléfono vuelve un paso.
 * ---------------------------------------------------------------------------- */

/**
 * Booking page.
 *
 * This module implements the functionality of the booking page.
 */
App.Pages.Booking = (function () {
    const $page = $('#booking-page');
    const $title = $('#bk-title');
    const $count = $('#bk-count');
    const $back = $('#bk-back');
    const $services = $('#bk-services');
    const $search = $('#bk-search');
    const $pickedService = $('#bk-picked-service');
    const $providers = $('#bk-providers');
    const $providerChips = $('#bk-provider-chips');
    const $monthLabel = $('#bk-month-label');
    const $days = $('#bk-days');
    const $slots = $('#bk-slots');
    const $summary = $('#bk-summary');
    const $payment = $('#bk-payment');
    const $form = $('#bk-form');
    const $bar = $('#bk-bar');
    const $barText = $('#bk-bar-text');
    const $next = $('#bk-next');
    const $barAdd = $('#bk-bar-add');
    const $toast = $('#bk-toast');
    const $lengths = $('#bk-lengths');
    const $lengthChips = $('#bk-length-chips');
    const $lengthSheet = $('#bk-length-sheet');
    const $lengthOptions = $('#bk-length-options');
    const $visit = $('#bk-visit');
    const $addSheet = $('#bk-add-sheet');
    const $addList = $('#bk-add-list');
    const $addSearch = $('#bk-add-search');
    const moment = window.moment;
    const HairLength = App.Utils.HairLength;
    const VisitPricing = App.Utils.VisitPricing;

    const STEPS = ['service', 'time', 'details', 'payment'];
    const ANY_PROVIDER = 'any-provider';
    const STORAGE_KEY = 'blondor.booking.customer';

    /**
     * Families group the services as clients look for them; the first match wins (same rules as /precios).
     */
    const FAMILIES = [
        {key: 'promo', label: 'Promociones', test: /^promo/},
        {key: 'color', label: 'Color y mechas', test: /color|balay|babyl|mechas|visos|contouring|canas|decolor/},
        {key: 'corte', label: 'Cortes', test: /^corte\b/},
        {key: 'tratamiento', label: 'Tratamientos', test: /botox|olaplex|k18|ampolla|total mask|hidratante/},
        {key: 'alisado', label: 'Alisado', test: /alisado/},
        {key: 'peinado', label: 'Peinados', test: /brushing|peinado|ondas/},
        {key: 'permanente', label: 'Permanente', test: /^permanente/},
        {key: 'masaje', label: 'Masajes', test: /masaje/},
        {key: 'manos', label: 'Manos y pies', test: /manos|pies|manicure|pedicur/},
        {key: 'depilacion', label: 'Depilación', test: /depilaci|rebaje|cejas/},
        {key: 'facial', label: 'Facial', test: /facial/},
        {key: 'otros', label: 'Otros', test: /./},
    ];

    const DAY_SHORT = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
    const DAY_LONG = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    const MONTHS = [
        'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
        'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre',
    ];

    const manageMode = Boolean(vars('manage_mode'));
    const appointmentData = vars('appointment_data');
    const appointmentId = manageMode && appointmentData ? appointmentData.id : null;

    const isOn = (value) => value === true || value === 1 || value === '1';

    /**
     * Blondor: una visita con varios servicios (10% dcto. en cortes y masajes, ver Visit_pricing). Una cita ya pagada no cambia
     * sus servicios desde aquí: solo la hora.
     */
    const MULTI_ONLINE = isOn(vars('multi_service_online'));
    const MULTI_PERCENT = Number(vars('multi_service_discount_percent')) || 0;
    const APPOINTMENT_PAID = manageMode && isOn(vars('appointment_is_paid'));

    /**
     * Blondor: visitas que llegan desde un asistente de IA (igual que en blondor.cl, site/assets/js/site.js). Los asistentes
     * marcan sus enlaces con utm_source (ChatGPT pone utm_source=chatgpt.com) o se ven en la página de origen. No
     * hay código de anuncio, así que se anota un origen propio (AI-CHATGPT, …) para contarlas en el embudo.
     */
    const AI_SOURCES = [
        {code: 'AI-CHATGPT', test: /(^|\.)(chatgpt\.com|chat\.openai\.com)$/},
        {code: 'AI-PERPLEXITY', test: /(^|\.)perplexity\.ai$/},
        {code: 'AI-GEMINI', test: /(^|\.)gemini\.google\.com$/},
        {code: 'AI-COPILOT', test: /(^|\.)copilot\.microsoft\.com$/},
        {code: 'AI-CLAUDE', test: /(^|\.)claude\.ai$/},
    ];

    function aiSource() {
        const hosts = [];

        try {
            hosts.push(String(new URLSearchParams(window.location.search).get('utm_source') || '').toLowerCase());
            hosts.push(document.referrer ? new URL(document.referrer).hostname.toLowerCase() : '');
        } catch (error) {
            // Enlace u origen raro: no se anota nada.
        }

        for (const host of hosts) {
            const source = AI_SOURCES.find((item) => item.test.test(host));

            if (source) {
                return source.code;
            }
        }

        return null;
    }

    /**
     * Blondor: origen de la reserva (?ref=ADS:CMP-XXXXXX-ABCD que pone blondor.cl o el anuncio). Si no viene en el
     * enlace, se usa la cookie bl_ref de .blondor.cl (la clienta hizo clic en el anuncio y volvió otro día). Gana el
     * último clic y dura 7 días, igual que en el sitio. Solo mide: el servidor lo valida y no cambia ningún monto.
     */
    const ATTRIBUTION = manageMode ? null : captureAttribution();

    function captureAttribution() {
        const pattern = /^[A-Z0-9][A-Z0-9:_-]{1,47}$/;
        const clean = (value) => {
            const code = String(value || '').trim().toUpperCase();

            return pattern.test(code) ? code : null;
        };

        let fromUrl = null;

        try {
            fromUrl = clean(new URLSearchParams(window.location.search).get('ref'));
        } catch (error) {
            fromUrl = null;
        }

        // Sin código en el enlace: si llegó desde un asistente de IA (ChatGPT, …), ese es su origen.
        fromUrl = fromUrl || aiSource();

        if (fromUrl) {
            const domain = window.location.hostname.endsWith('blondor.cl') ? '; Domain=.blondor.cl' : '';
            const secure = window.location.protocol === 'https:' ? '; Secure' : '';

            document.cookie = 'bl_ref=' + encodeURIComponent(fromUrl) + '; Max-Age=604800; Path=/; SameSite=Lax'
                + domain + secure;

            return fromUrl;
        }

        const match = document.cookie.match(/(?:^|;\s*)bl_ref=([^;]*)/);

        try {
            return match ? clean(decodeURIComponent(match[1])) : null;
        } catch (error) {
            return null;
        }
    }

    /**
     * Blondor: recorrido de la visita (sin datos personales), para ver en qué paso se van las clientas. Usa la cookie
     * bl_sid de .blondor.cl que también pone el sitio (vence tras 30 minutos sin actividad). Las reagendas no cuentan.
     */
    function visitId() {
        const match = document.cookie.match(/(?:^|;\s*)bl_sid=([a-z0-9]{16,40})/);
        let id = match ? match[1] : '';

        if (!id) {
            const bytes = new Uint8Array(12);
            window.crypto.getRandomValues(bytes);
            id = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
        }

        const domain = window.location.hostname.endsWith('blondor.cl') ? '; Domain=.blondor.cl' : '';
        const secure = window.location.protocol === 'https:' ? '; Secure' : '';

        document.cookie = 'bl_sid=' + id + '; Max-Age=1800; Path=/; SameSite=Lax' + domain + secure;

        return id;
    }

    function track(step) {
        if (manageMode) {
            return;
        }

        try {
            navigator.sendBeacon(
                App.Utils.Url.siteUrl('funnel/track'),
                JSON.stringify({session: visitId(), step, ref: ATTRIBUTION, service: state.serviceId || null}),
            );
        } catch (error) {
            // Medir nunca debe romper la reserva.
        }
    }

    /**
     * Llegar a un paso significa que se completó el anterior.
     */
    const STEP_DONE = {time: 'service', details: 'time', payment: 'details'};

    const providers = (vars('available_providers') || []).map((provider) => ({
        ...provider,
        id: Number(provider.id),
        services: (provider.services || []).map(Number),
    }));

    const services = (vars('available_services') || [])
        .map((service) => ({
            ...service,
            id: Number(service.id),
            duration: Number(service.duration) || 30,
            // Blondor: el tiempo real en el salón (un color dura ~4 h aunque la agenda bloquee 1 h 30).
            client_duration: Number(service.client_duration) || null,
            price: Number(service.price) || 0,
            is_promo: isOn(service.is_promo),
            // Blondor: primary (color, alisado, botox), cut, massage or none: decides the 10% dcto. of a visit.
            visit_role: service.visit_role || 'none',
            variants: (service.variants || []).map((variant) => ({
                ...variant,
                price: Number(variant.price) || 0,
                duration: Number(variant.duration) || null,
            })),
        }))
        .filter((service) => providersFor(service.id).length > 0);

    const state = {
        step: 'service',
        depth: 0,
        keyword: '',
        serviceId: null,
        extras: [], // Blondor: los otros servicios de la visita, en el orden en que se eligieron.
        hairLength: null, // Uno por visita.
        providerId: null,
        date: null,
        time: null,
        unavailable: {}, // "service|length|provider" → {"YYYY-MM": Set of Y-m-d}
        hours: {}, // "service|length|provider|date" → ["HH:mm"]
        loadingMonths: false,
        saving: false,
        deleteArmed: false,
        // Blondor: la reserva con pago (paso 4).
        booking: null, // Lo que devuelve el servidor al apartar el horario.
        paymentMode: null,
        paying: false,
        idempotencyKey: null,
        idempotencySignature: null,
        paymentKey: null,
        paymentSignature: null,
    };

    let toastTimer = null;

    // Helpers ---------------------------------------------------------------------------------------------------

    function esc(value) {
        return App.Utils.String.escapeHtml(String(value ?? ''));
    }

    function normalize(text) {
        return String(text || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .trim();
    }

    /**
     * "MECHAS CON PAPEL" → "Mechas con papel", "color raiz" → "Color raiz".
     */
    function displayName(service) {
        const name = String(service.name || '').trim().replace(/\s+/g, ' ');
        const lower = name === name.toUpperCase() ? name.toLowerCase() : name;

        return lower.charAt(0).toUpperCase() + lower.slice(1);
    }

    function money(value) {
        return '$' + Math.round(value).toLocaleString('es-CL');
    }

    function priceText(service) {
        if (!(service.price > 0)) {
            return '';
        }

        if (service.visit) {
            return (service.visit.price_exact ? '' : 'desde ') + money(service.price);
        }

        return (service.price_type === 'from' && !service.hair_length ? 'desde ' : '') + money(service.price);
    }

    function durationText(total) {
        if (total < 60) {
            return total + ' min';
        }

        const hours = Math.floor(total / 60);
        const minutes = total % 60;

        return hours + ' h' + (minutes ? ' ' + minutes + ' min' : '');
    }

    /**
     * The time the client really spends at the salon: the service's real duration when it has one ("aprox. 4 h"),
     * otherwise the booked duration. The booked duration keeps blocking the agenda.
     */
    function clientDurationText(item, minutes = item.duration) {
        // A visit of several services: "Más de 3 horas", the longest service (they may overlap at the salon).
        if (item.visit && item.visit.lines.length > 1) {
            return moreThanText(Math.max(...item.visit.lines.map((line) => line.client_duration)));
        }

        if (item.client_duration) {
            return 'aprox. ' + durationText(Math.max(item.client_duration, minutes));
        }

        return durationText(minutes);
    }

    /**
     * "Más de 3 horas", "Más de 1 hora", "Más de 1 h 20 min", "Más de 45 min".
     */
    function moreThanText(total) {
        if (total >= 60 && total % 60 === 0) {
            return 'Más de ' + total / 60 + (total === 60 ? ' hora' : ' horas');
        }

        return 'Más de ' + durationText(total);
    }

    function timeText(hhmm) {
        if (vars('time_format') !== 'regular') {
            return hhmm;
        }

        const [hours, minutes] = hhmm.split(':').map(Number);
        const suffix = hours < 12 ? 'a. m.' : 'p. m.';

        return (hours % 12 || 12) + ':' + String(minutes).padStart(2, '0') + ' ' + suffix;
    }

    function dateLong(date) {
        const day = moment(date);

        return DAY_LONG[day.day()] + ' ' + day.date() + ' de ' + MONTHS[day.month()];
    }

    function dateShort(date) {
        const day = moment(date);

        return DAY_SHORT[day.day()] + ' ' + day.date() + ' ' + MONTHS[day.month()].slice(0, 3);
    }

    function service(id) {
        return services.find((item) => item.id === Number(id));
    }

    /**
     * The services of the visit: the main one first, then the added ones.
     */
    function visitIds() {
        return [state.serviceId, ...state.extras].filter(Boolean);
    }

    function isVisit() {
        return visitIds().length > 1;
    }

    /**
     * A service as it is booked: with the price and duration of the visit's hair length.
     */
    function bookedItem(id, length = state.hairLength) {
        const item = service(id);
        const variant = item && item.variants.find((entry) => entry.hair_length === length);

        if (!variant) {
            return item;
        }

        return {
            ...item,
            hair_length: variant.hair_length,
            price: variant.price,
            duration: variant.duration || item.duration,
        };
    }

    /**
     * The price of the visit with the rule of the server (10% off each service that is not a promotion).
     */
    function visitQuote(length = state.hairLength) {
        const items = visitIds()
            .map((id) => bookedItem(id, length))
            .filter(Boolean)
            .map((item) => ({
                id: item.id,
                name: displayName(item),
                price: item.price,
                duration: item.duration,
                price_type: item.price_type,
                is_promo: item.is_promo,
                visit_role: item.visit_role,
                hair_length: item.hair_length || null,
                has_variants: item.variants.length > 0,
                client_duration: item.client_duration,
            }));

        return VisitPricing.quote(items, MULTI_PERCENT);
    }

    /**
     * The chosen visit as it is booked. One service: the service with the price and duration of the chosen hair
     * length. Several: the main service carrying the whole visit (names, total with discount, summed durations).
     */
    function booked(length = state.hairLength) {
        const main = bookedItem(state.serviceId, length);

        if (!main || !isVisit()) {
            return main;
        }

        const quote = visitQuote(length);

        return {
            ...main,
            name: quote.label,
            price: quote.total,
            duration: quote.duration,
            client_duration: quote.client_duration,
            price_type: quote.price_exact ? 'fixed' : 'from',
            hair_length: visitLengths().includes(length) ? length : null,
            is_promo: false,
            visit: quote,
        };
    }

    /**
     * "Balayage · Largo", "Promo corte + Botox capilar · Largo"
     */
    function bookedName() {
        const item = booked();
        const length = HairLength.label(item.hair_length);

        return displayName(item) + (length ? ' · ' + length : '');
    }

    /**
     * "Ahorras $5.000": the 10% of the visit plus the saving of its promotions (empty when there is none).
     */
    function savingText() {
        if (!isVisit()) {
            return promoSaving();
        }

        let saving = visitQuote().discount_total;
        let from = false;

        visitIds().forEach((id) => {
            const offer = promoOffer(bookedItem(id));

            if (offer && offer.saving) {
                saving += offer.saving;
                from = from || offer.regular.from;
            }
        });

        return saving > 0 ? 'Ahorras ' + (from ? 'desde ' : '') + money(saving) : '';
    }

    function providersFor(serviceId) {
        return providers.filter((provider) => provider.services.includes(Number(serviceId)));
    }

    /**
     * The professionals who do every service of the visit.
     */
    function providersForVisit(ids = visitIds()) {
        return providers.filter((provider) => ids.every((id) => provider.services.includes(Number(id))));
    }

    /**
     * The hair lengths the visit can be booked with: those that every service priced by length offers.
     */
    function visitLengths(ids = visitIds()) {
        const priced = ids.map(service).filter((item) => item && item.variants.length);

        if (!priced.length) {
            return [];
        }

        return priced[0].variants
            .map((variant) => variant.hair_length)
            .filter((length) => priced.every((item) => item.variants.some((variant) => variant.hair_length === length)));
    }

    function familyOf(item) {
        // Blondor: a service marked as promotion goes with the promotions, whatever its name says.
        if (item.is_promo) {
            return FAMILIES.find((family) => family.key === 'promo');
        }

        const name = normalize(item.name);

        return FAMILIES.find((family) => family.test.test(name));
    }

    function availabilityKey() {
        return visitIds().join(',') + '|' + (state.hairLength || '') + '|' + state.providerId;
    }

    /**
     * Provider used to ask for hours: the chosen one, or the only one that does the service(s).
     */
    function defaultProviderId(serviceIds) {
        const candidates = providersForVisit([].concat(serviceIds));

        if (candidates.length === 1) {
            return candidates[0].id;
        }

        return vars('display_any_provider') === '1' ? ANY_PROVIDER : candidates[0]?.id ?? null;
    }

    function providerName(providerId) {
        const provider = providers.find((item) => item.id === Number(providerId));

        if (!provider) {
            return '';
        }

        const first = String(provider.first_name || '').trim();

        return first.charAt(0).toUpperCase() + first.slice(1);
    }

    function showToast(message, isError = true) {
        clearTimeout(toastTimer);
        $toast.text(message).toggleClass('bk-toast--error', isError).prop('hidden', false);
        toastTimer = setTimeout(() => $toast.prop('hidden', true), 5000);
    }

    function readSavedCustomer() {
        try {
            return JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');
        } catch (error) {
            return null;
        }
    }

    function writeSavedCustomer(customer) {
        try {
            if (customer) {
                localStorage.setItem(STORAGE_KEY, JSON.stringify(customer));
            } else {
                localStorage.removeItem(STORAGE_KEY);
            }
        } catch (error) {
            // Private mode or blocked storage: the booking works the same without it.
        }
    }

    /**
     * Services priced by hair length need one before choosing a time.
     */
    function lengthReady() {
        if (!service(state.serviceId)) {
            return true;
        }

        const lengths = visitLengths();

        return !visitIds().some((id) => service(id)?.variants.length) || lengths.includes(state.hairLength);
    }

    // Navigation ------------------------------------------------------------------------------------------------

    const TITLES = {
        service: 'Elige tu servicio',
        time: 'Elige día y hora',
        details: manageMode ? 'Revisa y guarda' : 'Tus datos',
        payment: 'Paga tu reserva',
    };

    function render(step) {
        state.step = step;

        const index = STEPS.indexOf(step);

        $page.attr('data-step', step);
        $page.find('.bk-step').each((i, el) => {
            el.hidden = el.dataset.step !== step;
        });
        $title.text(TITLES[step]);
        $count.text('Paso ' + (index + 1) + ' de ' + STEPS.length);
        $back.prop('hidden', index === 0);

        if (step === 'service') {
            renderServices();
        } else if (step === 'time') {
            renderTimeStep();
        } else if (step === 'payment') {
            renderPayment();
        } else {
            renderSummary();
        }

        renderBar();
        window.scrollTo(0, 0);

        if (STEP_DONE[step]) {
            track(STEP_DONE[step]);
        }
    }

    function goTo(step) {
        state.depth += 1;
        history.pushState({bkStep: step, depth: state.depth}, '');
        render(step);
    }

    function goBack() {
        if (state.depth > 0) {
            history.back();
            return;
        }

        // Entered on a later step (link with ?service=…): go back inside the page.
        const previous = STEPS[Math.max(0, STEPS.indexOf(state.step) - 1)];
        history.replaceState({bkStep: previous, depth: 0}, '');
        render(previous);
    }

    function renderBar() {
        if (state.step === 'service') {
            $bar.prop('hidden', true);
            return;
        }

        $bar.prop('hidden', false);

        const canAdd = state.step === 'time' && canAddService();

        $barAdd
            .prop('hidden', !canAdd)
            .find('small')
            .text(visitIds().some((id) => service(id)?.is_promo) || !MULTI_PERCENT ? '' : 'Corte o masaje −' + MULTI_PERCENT + '%');
        $bar.toggleClass('bk-bar--add', canAdd);

        if (state.step === 'time') {
            const ready = Boolean(state.date && state.time);

            $barText.html(
                ready
                    ? `<strong>${esc(dateShort(state.date))} · ${esc(timeText(state.time))}</strong>
                       ${savingText()
                           ? `<span class="bk-bar__promo">${isVisit() ? esc(priceText(booked())) : 'Promo'} · ${esc(savingText())}</span>`
                           : `<span>${esc(bookedName())}</span>`}`
                    : '<span>Elige una hora para continuar</span>',
            );
            $next.text('Continuar').prop('disabled', !ready);
            return;
        }

        const price = priceText(booked());

        if (state.step === 'payment') {
            const booking = state.booking || {};
            const options = booking.options || [];

            const selectedOption = options.find((option) => option.mode === state.paymentMode);

            $barText.html(
                selectedOption
                    ? `<span>Pagas ahora</span><strong>${esc(money(selectedOption.amount))}</strong>`
                    : `<strong>${esc(bookedName())}</strong>`,
            );
            $next.text(
                state.paying
                    ? 'Vamos al pago…'
                    : (booking.payment_required ? 'Continuar a Webpay' : 'Guardar cambios'),
            );
            $next.prop('disabled', state.paying || (!options.length && booking.payment_required !== false));
            return;
        }

        $barText.html(
            price ? `<span>Total</span><strong>${esc(price)}</strong>` : `<strong>${esc(bookedName())}</strong>`,
        );
        $next.text(state.saving ? 'Guardando…' : manageMode ? 'Guardar cambios' : 'Continuar a pagar');
        $next.prop('disabled', state.saving);
    }

    /**
     * The total of the booking: exact when the server knows it, "desde" when it does not.
     */
    function totalOf(booking) {
        if (booking.total === null || booking.total === undefined) {
            return 0;
        }

        return Number(booking.total) || 0;
    }

    // Step 1: service -------------------------------------------------------------------------------------------

    function serviceRow(item) {
        const price = priceText(item);
        const description = String(item.description || '').trim();

        if (item.variants.length) {
            return variantRow(item, description);
        }

        return `
            <li>
                <button type="button" class="bk-svc ${item.id === state.serviceId ? 'is-selected' : ''}" data-service="${item.id}">
                    <span class="bk-svc__text">
                        <span class="bk-svc__name">${esc(displayName(item))}</span>
                        <span class="bk-svc__meta">${esc(clientDurationText(item))}</span>
                        ${description ? `<span class="bk-svc__desc">${esc(description)}</span>` : ''}
                    </span>
                    <span class="bk-svc__price">${price ? esc(price) : '<small>Precio a confirmar</small>'}</span>
                    <svg class="bk-svc__go" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </button>
            </li>`;
    }

    /**
     * A service priced by hair length: the price of each length, no "desde".
     */
    function variantRow(item, description) {
        const durations = [...new Set(item.variants.map((variant) => variant.duration || item.duration))];
        const meta = item.client_duration
            ? clientDurationText(item, Math.max(...durations))
            : durations.length > 1
            ? durationText(Math.min(...durations)) + ' a ' + durationText(Math.max(...durations))
            : durationText(durations[0]);

        return `
            <li>
                <button type="button" class="bk-svc bk-svc--variants ${item.id === state.serviceId ? 'is-selected' : ''}" data-service="${item.id}">
                    <span class="bk-svc__text">
                        <span class="bk-svc__name">${esc(displayName(item))}</span>
                        <span class="bk-svc__meta">${esc(meta)} · precio según tu largo</span>
                        ${description ? `<span class="bk-svc__desc">${esc(description)}</span>` : ''}
                        <span class="bk-svc__lengths">
                            ${item.variants
                                .map(
                                    (variant) => `
                                        <span class="bk-svc__length">
                                            <span>${esc(HairLength.label(variant.hair_length))}</span>
                                            <strong>${esc(money(variant.price))}</strong>
                                        </span>`,
                                )
                                .join('')}
                        </span>
                    </span>
                    <svg class="bk-svc__go" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </button>
            </li>`;
    }

    function renderServices() {
        const keyword = normalize(state.keyword);

        if (keyword) {
            const matches = services.filter((item) =>
                keyword
                    .split(/\s+/)
                    .every((word) => normalize(item.name).includes(word) || normalize(familyOf(item).label).includes(word)),
            );

            $services.html(
                matches.length
                    ? `<ul class="bk-list">${matches.map(serviceRow).join('')}</ul>`
                    : `<p class="bk-empty">No encontramos «${esc(state.keyword)}». Prueba con otra palabra o
                       <a href="${whatsappUrl('Hola, quiero reservar: ' + state.keyword)}" target="_blank" rel="noopener">escríbenos por WhatsApp</a>.</p>`,
            );
            return;
        }

        const popular = (vars('popular_service_ids') || []).map(service).filter(Boolean);

        const groups = FAMILIES.map((family) => ({
            family,
            items: services
                .filter((item) => familyOf(item) === family)
                .sort((a, b) => displayName(a).localeCompare(displayName(b), 'es')),
        })).filter((group) => group.items.length);

        const nav = groups
            .map((group) => `<a class="bk-chip" href="#bk-family-${group.family.key}">${esc(group.family.label)}</a>`)
            .join('');

        $services.html(`
            <nav class="bk-chips bk-chips--scroll" aria-label="Familias">${nav}</nav>
            ${popular.length
                ? `<section class="bk-group">
                       <h2 class="bk-group__title">Favoritos de nuestras clientas</h2>
                       <ul class="bk-list">${popular.map(serviceRow).join('')}</ul>
                   </section>`
                : ''}
            ${groups
                .map(
                    (group) => `
                        <section class="bk-group" id="bk-family-${group.family.key}">
                            <h2 class="bk-group__title">${esc(group.family.label)}</h2>
                            <ul class="bk-list">${group.items.map(serviceRow).join('')}</ul>
                        </section>`,
                )
                .join('')}
        `);
    }

    function selectService(id) {
        if (state.serviceId !== id) {
            state.serviceId = id;
            state.hairLength = null;

            // The added services stay when they still fit with the new one (same professional, same lengths).
            state.extras = state.extras.filter((extra) => extra !== id);

            if (!providersForVisit().length || (visitIds().filter((item) => service(item).variants.length).length && !visitLengths().length)) {
                state.extras = [];
            }

            state.providerId = defaultProviderId(visitIds());
            state.date = null;
            state.time = null;
        }

        if (!lengthReady()) {
            openLengthSheet(true);
            return;
        }

        goTo('time');
    }

    // Hair length -----------------------------------------------------------------------------------------------

    /**
     * "¿Qué largo tienes?": one card per length with its figure and price. Choosing one goes on to day and time.
     */
    const PROMO_DAYS = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados', 'domingos'];

    /**
     * The regular price of a promo (a promotion has a single price): the price of the service it discounts, the
     * shortest length's when that one is priced by length ("desde"). Null when the promo names no regular service.
     */
    function regularPrice(item) {
        const regular = item.is_promo && item.promo_regular_service_id ? service(item.promo_regular_service_id) : null;

        if (!regular) {
            return null;
        }

        const prices = regular.variants.map((variant) => variant.price).filter((price) => price > 0);

        return prices.length
            ? {price: Math.min(...prices), from: prices.length > 1}
            : {price: regular.price, from: regular.price_type === 'from'};
    }

    /**
     * The offer of a promo service, or null for a regular one: its days ("lunes a miércoles"), slots per day and, when it
     * names its regular service, the regular price, the discount and the saving.
     */
    function promoOffer(item) {
        if (!item || !item.is_promo) {
            return null;
        }

        const days = String(item.promo_weekdays || '')
            .split(',')
            .map(Number)
            .filter((day) => day >= 1 && day <= 7)
            .sort((a, b) => a - b);
        const consecutive = days.length > 2 && days.every((day, index) => !index || day === days[index - 1] + 1);
        const regular = regularPrice(item);
        const discounted = regular && item.price > 0 && regular.price > item.price;

        return {
            days: !days.length || days.length === 7
                ? ''
                : consecutive
                  ? PROMO_DAYS[days[0] - 1] + ' a ' + PROMO_DAYS[days[days.length - 1] - 1]
                  : days.map((day) => PROMO_DAYS[day - 1]).join(', '),
            quota: Number(item.promo_daily_quota) > 0 ? Number(item.promo_daily_quota) : 0,
            regular: discounted ? regular : null,
            percent: discounted ? Math.round((1 - item.price / regular.price) * 100) : 0,
            saving: discounted ? regular.price - item.price : 0,
        };
    }

    /**
     * "Ahorras $14.500" for a discounted promo (empty otherwise), repeated in the bar and the summary.
     */
    function promoSaving() {
        const offer = promoOffer(booked());

        return offer && offer.saving ? 'Ahorras ' + (offer.regular.from ? 'desde ' : '') + money(offer.saving) : '';
    }

    function renderPromo() {
        const item = bookedItem(state.serviceId);
        const offer = promoOffer(item);

        $('#bk-promo').prop('hidden', !offer);

        if (!offer) {
            return;
        }

        const conditions = [
            offer.days ? 'Solo ' + offer.days : '',
            offer.quota ? offer.quota + ' cupos por día' : '',
        ].filter(Boolean);

        $('#bk-promo').html(`
            <div class="bk-promo__tags">
                <span class="bk-promo__tag">Promoción</span>
                ${offer.percent ? `<span class="bk-promo__tag bk-promo__tag--off">${offer.percent}% dcto.</span>` : ''}
            </div>
            <p class="bk-promo__prices">
                ${offer.regular
                    ? `<s aria-label="Precio normal ${esc((offer.regular.from ? 'desde ' : '') + money(offer.regular.price))}">${esc(
                          money(offer.regular.price),
                      )}</s>`
                    : ''}
                <strong>${esc(money(item.price))}</strong>
            </p>
            ${offer.saving
                ? `<p class="bk-promo__saving">Ahorras ${offer.regular.from ? 'desde ' : ''}${esc(money(offer.saving))}
                       · precio único para todo largo</p>`
                : '<p class="bk-promo__saving">Precio único para todo largo</p>'}
            ${conditions.length ? `<p class="bk-promo__when">${esc(conditions.join(' · '))}</p>` : ''}
        `);
    }

    function openLengthSheet(open) {
        $('#bk-backdrop, #bk-length-sheet').prop('hidden', !open);
        $('body').toggleClass('bk-locked', open);

        if (!open) {
            return;
        }

        const priced = visitIds().map(service).filter((item) => item && item.variants.length);

        $('#bk-length-title').text('¿Qué largo tienes?');
        $('#bk-length-service').text(priced.map(displayName).join(' + '));
        $lengthOptions.html(
            visitLengths()
                .map((hairLength) => {
                    const length = HairLength.find(hairLength);
                    const visit = booked(hairLength);

                    return `
                        <button type="button" class="bk-length" role="radio" data-length="${hairLength}"
                                aria-checked="${hairLength === state.hairLength}">
                            <span class="bk-length__figure">${HairLength.figure(hairLength)}</span>
                            <span class="bk-length__name">${esc(length.label)}</span>
                            <span class="bk-length__hint">${esc(length.hint)}</span>
                            <strong class="bk-length__price">${esc(visit.visit ? priceText(visit) : money(visit.price))}</strong>
                            <span class="bk-length__time">${esc(clientDurationText(visit))}</span>
                        </button>`;
                })
                .join(''),
        );

        // Focus inside the dialog without looking like a choice was made.
        const $checked = $lengthSheet.find('[aria-checked="true"]');

        ($checked.length ? $checked : $('#bk-length-title').attr('tabindex', '-1')).trigger('focus');
    }

    function selectLength(length) {
        if (state.hairLength !== length) {
            state.hairLength = length;
            state.date = null;
            state.time = null;
        }

        openLengthSheet(false);

        if (state.step === 'time') {
            renderTimeStep();
            renderBar();
        } else {
            goTo('time');
        }
    }

    function renderLengths() {
        const lengths = visitLengths();

        $lengths.prop('hidden', !lengths.length);

        if (!lengths.length) {
            return;
        }

        $lengthChips.html(
            lengths
                .map(
                    (hairLength) => `
                        <button type="button" class="bk-chip" role="radio" data-length="${hairLength}"
                                aria-checked="${hairLength === state.hairLength}">
                            ${esc(HairLength.label(hairLength))} · ${esc(money(booked(hairLength).price))}
                        </button>`,
                )
                .join(''),
        );
    }

    // Step 2: day and time --------------------------------------------------------------------------------------

    function renderTimeStep() {
        const item = booked();
        const price = priceText(item);

        // With several services the list below replaces the chosen service (each one can be removed there).
        $pickedService.prop('hidden', isVisit());
        $pickedService
            .find('.bk-picked__text')
            .html(
                `<strong>${esc(bookedName())}</strong>
                 <span>${esc([clientDurationText(item), price].filter(Boolean).join(' · '))}</span>`,
            );

        renderPromo();
        renderVisit();
        renderLengths();
        renderProviders();

        if (!lengthReady()) {
            // A service priced by length was added: the hours depend on the length.
            $days.html('');
            $monthLabel.text('Elige tu largo para ver las horas');
            $slots.html('');
            return;
        }

        renderDays();
        loadAvailability();

        if (state.date) {
            loadHours();
        }
    }

    // Blondor: a visit with several services ----------------------------------------------------------------

    function canChangeServices() {
        return MULTI_ONLINE && !APPOINTMENT_PAID;
    }

    function hasPrice(item) {
        return item.price > 0 || item.variants.some((variant) => variant.price > 0);
    }

    /**
     * The services that can join the visit: not chosen yet, done by a professional who does all the others and, when
     * priced by length, with a length in common with the visit.
     */
    function addableServices() {
        const ids = visitIds();
        const pricedByLength = ids.some((id) => service(id)?.variants.length);

        return services.filter((item) => {
            if (ids.includes(item.id) || !hasPrice(item)) {
                return false;
            }

            // A visit is one person: one cut.
            if (!VisitPricing.canJoin(ids.map(service).filter(Boolean), item)) {
                return false;
            }

            if (!providersForVisit([...ids, item.id]).length) {
                return false;
            }

            return !pricedByLength || !item.variants.length || visitLengths([...ids, item.id]).length > 0;
        });
    }

    function linePriceText(line) {
        if (!(line.price > 0)) {
            return 'A confirmar';
        }

        return (line.price_exact ? '' : 'desde ') + money(line.price);
    }

    /**
     * The services of the visit as the browser prices them (same rule as the server).
     */
    function quoteLines() {
        return visitQuote().lines.map((line) => ({
            id: line.id_services,
            name: line.service_name,
            hair_length: line.hair_length,
            is_promo: line.is_promo,
            price_exact: line.price_exact,
            list_price: line.list_price,
            discount_percent: line.discount_percent,
            discount_amount: line.discount_amount,
            price: line.price,
        }));
    }

    /**
     * The services of the booking as the server priced them.
     */
    function serverLines(booking) {
        return (booking.lines || []).map((line) => ({
            id: line.service_id,
            name: displayName({name: line.name}),
            hair_length: line.hair_length,
            is_promo: line.is_promo,
            price_exact: line.price_exact,
            list_price: Number(line.list_price) || 0,
            discount_percent: Number(line.discount_percent) || 0,
            discount_amount: Number(line.discount_amount) || 0,
            price: line.price === null ? null : Number(line.price),
        }));
    }

    /**
     * Each service with its price (the list price struck when discounted), the discount and the total.
     */
    function breakdownHtml(lines, totalText, removable = false) {
        const list = lines.reduce((sum, line) => sum + (Number(line.list_price) || 0), 0);
        const discount = lines.reduce((sum, line) => sum + (Number(line.discount_amount) || 0), 0);
        const percent = Math.max(0, ...lines.map((line) => Number(line.discount_percent) || 0));

        return `
            <ul class="bk-visit__lines">
                ${lines
                    .map(
                        (line) => `
                            <li class="bk-visit__line">
                                <span class="bk-visit__name">
                                    ${esc(line.name)}
                                    <small>${esc([HairLength.label(line.hair_length), line.is_promo ? 'Promoción' : ''].filter(Boolean).join(' · '))}</small>
                                </span>
                                <span class="bk-visit__price">
                                    ${line.discount_amount ? `<s>${esc(money(line.list_price))}</s>` : ''}
                                    <strong>${esc(linePriceText(line))}</strong>
                                </span>
                                ${removable
                                    ? `<button type="button" class="bk-iconbtn bk-iconbtn--plain bk-visit__remove" data-remove="${line.id}"
                                               aria-label="Quitar ${esc(line.name)}">
                                           <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                                       </button>`
                                    : ''}
                            </li>`,
                    )
                    .join('')}
            </ul>
            <dl class="bk-visit__totals">
                ${discount
                    ? `<div><dt>Precio normal</dt><dd>${esc(money(list))}</dd></div>
                       <div class="bk-visit__discount"><dt>${esc(percent)}% dcto. en cortes y masajes</dt>
                           <dd>−${esc(money(discount))}</dd></div>`
                    : ''}
                <div class="bk-visit__total"><dt>Total</dt><dd>${esc(totalText)}</dd></div>
            </dl>
            ${!discount && lines.length > 1 && MULTI_PERCENT
                ? `<p class="bk-visit__note">${lines.some((line) => line.is_promo)
                      ? 'Con una promoción no se suman otros descuentos.'
                      : `El ${esc(MULTI_PERCENT)}% dcto. aplica a cortes y masajes cuando van con color, mechas, alisado o botox, o con otro corte o masaje.`}</p>`
                : ''}`;
    }

    /**
     * Whether another service can join the visit (10% off cuts and massages, see Visit_pricing). The button to add it
     * sits in the bottom bar, next to «Continuar», where the client looks.
     */
    function canAddService() {
        return canChangeServices() && visitIds().length < VisitPricing.MAX_SERVICES && addableServices().length > 0;
    }

    /**
     * The services of the visit with their prices (only with two or more).
     */
    function renderVisit() {
        $visit.prop('hidden', !isVisit());

        if (!isVisit()) {
            return;
        }

        $visit.html(`
            <p class="bk-label">Tu visita</p>
            ${breakdownHtml(quoteLines(), priceText(booked()), canChangeServices())}
            <p class="bk-visit__time">Duración: ${esc(clientDurationText(booked()).replace(/^Más/, 'más'))}</p>`);
    }

    function addRow(item) {
        const variant = item.variants.find((entry) => entry.hair_length === state.hairLength);
        const prices = item.variants.map((entry) => entry.price).filter((price) => price > 0);
        const price = variant
            ? money(variant.price)
            : prices.length
              ? 'desde ' + money(Math.min(...prices))
              : priceText(item);

        return `
            <li>
                <button type="button" class="bk-svc" data-add="${item.id}">
                    <span class="bk-svc__text">
                        <span class="bk-svc__name">${esc(displayName(item))}</span>
                        <span class="bk-svc__meta">${esc(clientDurationText(bookedItem(item.id)))}${item.variants.length && !variant ? ' · precio según tu largo' : ''}</span>
                    </span>
                    <span class="bk-svc__price">
                        ${esc(price)}
                        ${item.is_promo
                            ? '<small>Promoción</small>'
                            : addTag(item)}
                    </span>
                </button>
            </li>`;
    }

    /**
     * What adding a service does to the 10% dcto.: "−10%" when it gets it, "−10% a tu corte" when it gives it to the
     * services already chosen, nothing otherwise. Only the types matter, so the prices here are placeholders.
     */
    function addTag(item) {
        const roleItem = (entry) => ({id: entry.id, name: '', price: 1000, duration: 0, is_promo: entry.is_promo, visit_role: entry.visit_role});
        const current = visitIds().map(service).filter(Boolean).map(roleItem);
        const before = VisitPricing.quote(current, MULTI_PERCENT);
        const after = VisitPricing.quote([...current, roleItem(item)], MULTI_PERCENT);

        if (after.discount_total <= before.discount_total) {
            return '';
        }

        if (after.lines[after.lines.length - 1].discount_amount > 0) {
            return `<small class="bk-svc__off">−${esc(MULTI_PERCENT)}%</small>`;
        }

        const gaining = after.lines.filter((line, index) => line.discount_amount > 0 && !before.lines[index]?.discount_amount);
        const word = gaining.every((line) => line.visit_role === 'cut')
            ? 'tu corte'
            : gaining.every((line) => line.visit_role === 'massage')
              ? 'tu masaje'
              : 'tu corte y masaje';

        return `<small class="bk-svc__off">−${esc(MULTI_PERCENT)}% a ${word}</small>`;
    }

    function renderAddList() {
        const keyword = normalize($addSearch.val());
        const items = addableServices().filter(
            (item) =>
                !keyword ||
                keyword
                    .split(/\s+/)
                    .every((word) => normalize(item.name).includes(word) || normalize(familyOf(item).label).includes(word)),
        );

        if (!items.length) {
            $addList.html('<p class="bk-empty">No hay otro servicio con ese nombre para esta visita.</p>');
            return;
        }

        const groups = FAMILIES.map((family) => ({
            family,
            items: items
                .filter((item) => familyOf(item) === family)
                .sort((a, b) => displayName(a).localeCompare(displayName(b), 'es')),
        })).filter((group) => group.items.length);

        $addList.html(
            groups
                .map(
                    (group) => `
                        <section class="bk-group">
                            <h3 class="bk-group__title">${esc(group.family.label)}</h3>
                            <ul class="bk-list">${group.items.map(addRow).join('')}</ul>
                        </section>`,
                )
                .join(''),
        );
    }

    function openAddSheet(open) {
        $('#bk-backdrop').prop('hidden', !open);
        $addSheet.prop('hidden', !open);
        $('body').toggleClass('bk-locked', open);

        if (!open) {
            return;
        }

        $('#bk-add-eyebrow').text(
            visitIds().some((id) => service(id)?.is_promo)
                ? 'Con una promoción no se suman otros descuentos'
                : 'Cortes y masajes con ' + MULTI_PERCENT + '% dcto.',
        );
        $addSearch.val('');
        renderAddList();
        $('#bk-add-title').attr('tabindex', '-1').trigger('focus');
    }

    function addService(id) {
        if (!service(id) || visitIds().includes(id) || visitIds().length >= VisitPricing.MAX_SERVICES) {
            return;
        }

        state.extras.push(id);

        // The chosen professional has to do the new service too.
        if (state.providerId !== ANY_PROVIDER && !providersForVisit().some((provider) => provider.id === Number(state.providerId))) {
            state.providerId = defaultProviderId(visitIds());
        }

        openAddSheet(false);
        renderTimeStep();
        renderBar();

        if (!lengthReady()) {
            openLengthSheet(true);
        }
    }

    function removeService(id) {
        if (id === state.serviceId) {
            state.serviceId = state.extras.shift() || state.serviceId;
        } else {
            state.extras = state.extras.filter((extra) => extra !== id);
        }

        if (!visitLengths().length) {
            state.hairLength = null;
        }

        renderTimeStep();
        renderBar();
    }

    function renderProviders() {
        const candidates = providersForVisit();

        $providers.prop('hidden', candidates.length < 2);

        if (candidates.length < 2) {
            return;
        }

        const options = [];

        if (vars('display_any_provider') === '1') {
            options.push({id: ANY_PROVIDER, label: 'Sin preferencia'});
        }

        candidates.forEach((provider) => options.push({id: provider.id, label: providerName(provider.id)}));

        $providerChips.html(
            options
                .map(
                    (option) => `
                        <button type="button" class="bk-chip" role="radio" data-provider="${option.id}"
                                aria-checked="${String(option.id) === String(state.providerId)}">${esc(option.label)}</button>`,
                )
                .join(''),
        );
    }

    function bookingDays() {
        const days = [];
        const first = moment().startOf('day');
        const limit = Number(vars('future_booking_limit')) || 90;

        for (let i = 0; i <= limit; i++) {
            days.push(first.clone().add(i, 'days').format('YYYY-MM-DD'));
        }

        return days;
    }

    function isUnavailable(date) {
        const months = state.unavailable[availabilityKey()] || {};
        const month = months[date.slice(0, 7)];

        return month ? month.has(date) : null; // null: not loaded yet
    }

    function renderDays() {
        const html = bookingDays()
            .map((date) => {
                const unavailable = isUnavailable(date);
                const day = moment(date);
                const isFirstOfMonth = day.date() === 1;

                return `
                    ${isFirstOfMonth ? `<span class="bk-days__month">${esc(MONTHS[day.month()].slice(0, 3))}</span>` : ''}
                    <button type="button" class="bk-day ${unavailable === null ? 'is-loading' : ''}" role="radio"
                            data-date="${date}" aria-checked="${date === state.date}"
                            ${unavailable ? 'disabled aria-disabled="true"' : ''}
                            aria-label="${esc(dateLong(date))}${unavailable ? ', sin horas' : ''}">
                        <span class="bk-day__name">${esc(DAY_SHORT[day.day()])}</span>
                        <span class="bk-day__num">${day.date()}</span>
                    </button>`;
            })
            .join('');

        $days.html(html);
        $monthLabel.text(state.date ? capitalize(dateLong(state.date)) : 'Buscando horas disponibles…');

        const selected = $days.find('[aria-checked="true"]')[0];

        if (selected) {
            selected.scrollIntoView({block: 'nearest', inline: 'center'});
        }
    }

    function capitalize(text) {
        return text ? text.charAt(0).toUpperCase() + text.slice(1) : text;
    }

    /**
     * Load the unavailable days month by month, select the first day with free hours and keep loading the rest.
     */
    async function loadAvailability() {
        const key = availabilityKey();

        if (!state.providerId) {
            renderNoHours();
            return;
        }

        state.unavailable[key] = state.unavailable[key] || {};

        const months = [...new Set(bookingDays().map((date) => date.slice(0, 7)))];
        let failed = false;

        for (const month of months) {
            if (availabilityKey() !== key) {
                return; // The service or provider changed meanwhile.
            }

            if (!state.unavailable[key][month]) {
                try {
                    const dates = await App.Http.Booking.getUnavailableDates({
                        serviceId: state.serviceId,
                        services: isVisit() ? visitIds() : null,
                        hairLength: state.hairLength,
                        providerId: state.providerId,
                        date: month + '-01',
                        appointmentId,
                    });

                    state.unavailable[key][month] = new Set(dates);
                } catch (error) {
                    failed = true;
                    showToast(error.message);
                    break;
                }

                if (availabilityKey() !== key || state.step !== 'time') {
                    return;
                }

                renderDays();
            }

            if (state.date && state.date.startsWith(month) && isUnavailable(state.date)) {
                state.date = null;
                state.time = null;
            }

            if (!state.date) {
                const first = bookingDays().find((date) => date.startsWith(month) && isUnavailable(date) === false);

                if (first) {
                    selectDate(first);
                }
            }
        }

        if (!state.date && !failed) {
            renderNoHours();
        }
    }

    function selectDate(date) {
        state.date = date;
        state.time = null;
        renderDays();
        renderBar();
        loadHours();
    }

    async function loadHours() {
        const date = state.date;
        const key = availabilityKey() + '|' + date;

        if (!state.hours[key]) {
            $slots.html('<div class="bk-slots__loading"><span></span><span></span><span></span><span></span></div>');

            try {
                state.hours[key] = await App.Http.Booking.getAvailableHours({
                    serviceId: state.serviceId,
                    services: isVisit() ? visitIds() : null,
                    hairLength: state.hairLength,
                    providerId: state.providerId,
                    date,
                    duration: booked().duration,
                    appointmentId,
                });
            } catch (error) {
                $slots.html(`<p class="bk-empty">${esc(error.message)}</p>`);
                return;
            }
        }

        if (state.date !== date) {
            return;
        }

        renderSlots(state.hours[key]);
    }

    function renderSlots(hours) {
        if (state.time && !hours.includes(state.time)) {
            state.time = null;
            renderBar();
        }

        if (!hours.length) {
            $slots.html('<p class="bk-empty">Este día ya no quedan horas. Elige otro día.</p>');
            return;
        }

        const groups = [
            {label: 'Mañana', items: hours.filter((hhmm) => hhmm < '12:00')},
            {label: 'Tarde', items: hours.filter((hhmm) => hhmm >= '12:00' && hhmm < '18:00')},
            {label: 'Noche', items: hours.filter((hhmm) => hhmm >= '18:00')},
        ].filter((group) => group.items.length);

        $slots.html(
            groups
                .map(
                    (group) => `
                        <div class="bk-slots__group">
                            <p class="bk-label">${group.label}</p>
                            <div class="bk-slots__grid" role="radiogroup" aria-label="${group.label}">
                                ${group.items
                                    .map(
                                        (hhmm) => `
                                            <button type="button" class="bk-slot" role="radio" data-time="${hhmm}"
                                                    aria-checked="${hhmm === state.time}">${esc(timeText(hhmm))}</button>`,
                                    )
                                    .join('')}
                            </div>
                        </div>`,
                )
                .join(''),
        );
    }

    function renderNoHours() {
        $monthLabel.text('Sin horas disponibles');
        $slots.html(`
            <div class="bk-empty bk-empty--card">
                <strong>No quedan horas online para este servicio.</strong>
                <span>Escríbenos y te buscamos un espacio.</span>
                <a class="bk-secondary" href="${whatsappUrl('Hola, quiero reservar ' + bookedName())}"
                   target="_blank" rel="noopener">Escribir por WhatsApp</a>
            </div>`);
    }

    function whatsappUrl(text) {
        // Con origen (anuncio, bio, etc.) el código va en el mensaje para que la operadora lo copie en la cita.
        const message = ATTRIBUTION ? text + ' (ref: ' + ATTRIBUTION + ')' : text;

        return 'https://wa.me/' + $page.data('whatsapp') + '?text=' + encodeURIComponent(message);
    }

    // Step 3: details and confirmation --------------------------------------------------------------------------

    function renderSummary() {
        const item = booked();
        const price = priceText(item);
        const choseProvider = providersForVisit().length > 1 && state.providerId !== ANY_PROVIDER;

        $summary.html(`
            <p class="bk-summary__service">${esc(bookedName())}</p>
            <p class="bk-summary__when">${esc(capitalize(dateLong(state.date)))}, ${esc(timeText(state.time))}</p>
            ${isVisit() ? `<div class="bk-visit bk-visit--summary">${breakdownHtml(quoteLines(), price)}</div>` : ''}
            <ul class="bk-summary__facts">
                <li>${esc(clientDurationText(item))}</li>
                ${price && !isVisit() ? `<li>${esc(price)}${promoOffer(item) ? ' precio promo' : ''}</li>` : ''}
                ${savingText() ? `<li class="bk-summary__promo">${esc(savingText())}</li>` : ''}
                ${choseProvider ? `<li>Con ${esc(providerName(state.providerId))}</li>` : ''}
            </ul>
            <p class="bk-summary__where">${esc($page.data('address'))}</p>
            <button type="button" class="bk-summary__edit" data-goto="time">Cambiar día u hora</button>
        `);
    }

    function nationalPhone(value) {
        let digits = String(value || '').replace(/\D/g, '');
        if (digits.length === 13 && digits.startsWith('0056')) {
            digits = digits.slice(4);
        } else if (digits.length === 11 && digits.startsWith('56')) {
            digits = digits.slice(2);
        }
        return digits;
    }

    function fillCustomer() {
        const customer = manageMode ? vars('customer_data') : readSavedCustomer();
        const fields = {
            'first-name': 'first_name',
            'last-name': 'last_name',
            'phone-number': 'phone_number',
            'email': 'email',
            'address': 'address',
            'city': 'city',
            'zip-code': 'zip_code',
        };

        Object.entries(fields).forEach(([id, key]) => {
            const $input = $('#' + id);

            if ($input.length && customer && customer[key]) {
                $input.val(id === 'phone-number' ? nationalPhone(customer[key]) : customer[key]);
            }
        });

        if (manageMode && appointmentData && appointmentData.notes) {
            $('#notes').val(appointmentData.notes);
        }

        // Links can prefill the form (?first_name=…&phone=…), as in Easy!Appointments.
        const params = {first_name: 'first-name', last_name: 'last-name', email: 'email', phone: 'phone-number'};

        Object.entries(params).forEach(([param, id]) => {
            const value = App.Utils.Url.queryParam(param);

            if (value) {
                $('#' + id).val(id === 'phone-number' ? nationalPhone(value) : value);
            }
        });

        if (manageMode) {
            $('#bk-remember').closest('.bk-check').prop('hidden', true);
        }
    }

    function setFieldError($input, message) {
        const $error = $input.closest('.bk-field').find('.bk-field__error');

        $input.toggleClass('is-invalid', Boolean(message)).attr('aria-invalid', message ? 'true' : null);
        $error.text(message || '').prop('hidden', !message);
    }

    function validateForm() {
        let firstInvalid = null;

        $form.find('input, textarea').each((index, el) => {
            const $input = $(el);

            if (el.type === 'checkbox' || el.id === 'captcha-text') {
                return;
            }

            const value = String($input.val() || '').trim();
            let message = '';

            if (el.id === 'email' && (el.required || $input.hasClass('required')) && !value) {
                message = 'Necesitamos tu correo: es el medio oficial donde te llegan la confirmación y los recordatorios de tu hora.';
            } else if ((el.required || $input.hasClass('required')) && !value) {
                message = 'Completa este dato.';
            } else if (el.id === 'email' && value && !App.Utils.Validation.email(value)) {
                message = 'Revisa el correo, parece incompleto.';
            } else if (el.id === 'phone-number' && value && !/^\d{9}$/.test(value)) {
                message = 'Ingresa los 9 dígitos del teléfono, sin +56.';
            }

            setFieldError($input, message);

            if (message && !firstInvalid) {
                firstInvalid = el;
            }
        });

        ['#accept-to-terms-and-conditions', '#accept-to-privacy-policy'].forEach((selector) => {
            const $check = $(selector);
            const missing = $check.length && !$check.prop('checked');

            $check.closest('.bk-check').toggleClass('is-invalid', Boolean(missing));

            if (missing && !firstInvalid) {
                firstInvalid = $check[0];
            }
        });

        const $captcha = $('#captcha-text');

        if ($captcha.length) {
            const missing = !String($captcha.val() || '').trim();

            setFieldError($captcha, missing ? 'Escribe el código de la imagen.' : '');

            if (missing && !firstInvalid) {
                firstInvalid = $captcha[0];
            }
        }

        if (firstInvalid) {
            firstInvalid.focus({preventScroll: true});
            firstInvalid.scrollIntoView({block: 'center', behavior: 'smooth'});
        }

        return !firstInvalid;
    }

    function customerTimezone() {
        const browser = Intl.DateTimeFormat().resolvedOptions().timeZone;

        if (browser && moment.tz.zone(browser)) {
            return browser;
        }

        const provider = providers.find((item) => item.id === Number(state.providerId));

        return provider?.timezone || vars('default_timezone') || 'America/Santiago';
    }

    function postData() {
        const item = booked();
        const start = moment(state.date + ' ' + state.time, 'YYYY-MM-DD HH:mm');
        const value = (id) => String($('#' + id).val() ?? '').trim();

        const data = {
            customer: {
                first_name: value('first-name'),
                last_name: value('last-name'),
                email: value('email'),
                phone_number: value('phone-number') ? '+56' + nationalPhone(value('phone-number')) : '',
                address: value('address'),
                city: value('city'),
                zip_code: value('zip-code'),
                timezone: customerTimezone(),
                custom_field_1: value('custom-field-1'),
                custom_field_2: value('custom-field-2'),
                custom_field_3: value('custom-field-3'),
                custom_field_4: value('custom-field-4'),
                custom_field_5: value('custom-field-5'),
            },
            appointment: {
                start_datetime: start.format('YYYY-MM-DD HH:mm:ss'),
                end_datetime: start.clone().add(item.duration, 'minutes').format('YYYY-MM-DD HH:mm:ss'),
                notes: value('notes'),
                is_unavailability: false,
                id_users_provider: state.providerId,
                id_services: state.serviceId,
                hair_length: state.hairLength || '',
            },
            manage_mode: Number(manageMode),
        };

        // Blondor: a visit with several services (the main one first). A single service is sent as always.
        if (isVisit()) {
            data.appointment.services = visitIds();
        }

        if (manageMode) {
            data.appointment.id = appointmentData.id;
            data.customer.id = vars('customer_data').id;
            // Blondor: la capacidad de cambiar esta cita (no un id suelto).
            data.manage_token = vars('manage_token');
        } else {
            if (ATTRIBUTION) {
                data.attribution_code = ATTRIBUTION;
            }

            // Blondor: "¿Cómo nos conociste?" (opcional, solo reservas nuevas).
            data.heard_from = String($('#heard-from').val() || '');
        }

        return data;
    }

    /**
     * A random key, used to tie a booking (and its payment) to its content.
     */
    function randomKey() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }

        if (window.crypto && window.crypto.getRandomValues) {
            const bytes = new Uint8Array(16);

            window.crypto.getRandomValues(bytes);

            return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        }

        return Date.now().toString(36) + Math.random().toString(36).slice(2);
    }

    /**
     * What identifies the content of a booking: if it changes, the key changes too.
     */
    function bookingSignature(data) {
        return JSON.stringify([
            data.appointment.id_services || '',
            (data.appointment.services || []).join(','),
            data.appointment.hair_length || '',
            data.appointment.start_datetime || '',
            data.appointment.id_users_provider || '',
            data.appointment.id || '',
            String(data.customer.email || '').toLowerCase(),
        ]);
    }

    function idempotencyKey(data) {
        const signature = bookingSignature(data);

        if (state.idempotencySignature !== signature) {
            state.idempotencySignature = signature;
            state.idempotencyKey = randomKey();
        }

        return state.idempotencyKey;
    }

    function paymentKey() {
        const signature = state.paymentMode || '';

        if (state.paymentSignature !== signature) {
            state.paymentSignature = signature;
            state.paymentKey = randomKey();
        }

        return state.paymentKey;
    }

    async function submit() {
        if (state.saving || !validateForm()) {
            return;
        }

        const data = postData();
        const $captcha = $('#captcha-text');

        state.saving = true;
        renderBar();

        try {
            const response = await App.Http.Booking.prepareBooking(
                data,
                idempotencyKey(data),
                $captcha.length ? $captcha.val() : undefined,
            );

            if (response.captcha_verification === false) {
                setFieldError($captcha, 'El código no coincide. Prueba con el nuevo.');
                refreshCaptcha();
                return;
            }

            if (!response.hold_token) {
                showToast(response.message || 'No pudimos preparar tu reserva.');
                return;
            }

            state.booking = response;
            state.paymentMode = null;

            if (!manageMode) {
                const remember = $('#bk-remember').prop('checked');
                const {first_name, last_name, phone_number, email} = data.customer;

                writeSavedCustomer(remember ? {first_name, last_name, phone_number, email} : null);
            }

            goTo('payment');
        } catch (error) {
            showToast(error.message);

            // Someone else took the hour: show the fresh hours of that day.
            if (/disponible|apartado|pagando/i.test(error.message)) {
                delete state.hours[availabilityKey() + '|' + state.date];
                state.time = null;
                goTo('time');
            }

            refreshCaptcha();
        } finally {
            state.saving = false;
            renderBar();
        }
    }

    /**
     * The payment step: what to pay (abono o completo) and how much is left.
     */
    function renderPayment() {
        const booking = state.booking || {};
        const options = booking.options || [];

        if (booking.payment_required === false) {
            // Cita ya pagada: se cambia la hora sin cobrar otra vez.
            $payment.html(`
                <div class="bk-summary">
                    <p class="bk-summary__service">${esc(bookedName())}</p>
                    <p class="bk-summary__when">${esc(capitalize(dateLong(state.date)))}, ${esc(timeText(state.time))}</p>
                </div>
                <p class="bk-note">Esta cita ya está pagada: puedes cambiar la hora sin pagar de nuevo.</p>
            `);

            return;
        }

        if (!options.length) {
            $payment.html('<p class="bk-empty">No pudimos preparar tu reserva. Vuelve a intentarlo.</p>');

            return;
        }

        if (!state.paymentMode || !options.some((option) => option.mode === state.paymentMode)) {
            state.paymentMode = options[0].mode;
        }

        const total = booking.total === null || booking.total === undefined ? null : totalOf(booking);

        const totalText = total === null
            ? 'A confirmar en el salón'
            : (booking.total_is_exact ? money(total) : 'desde ' + money(total));

        // Blondor: with several services, each one as the server priced it.
        const lines = serverLines(booking);

        $payment.html(`
            <div class="bk-summary">
                <p class="bk-summary__service">${esc(bookedName())}</p>
                <p class="bk-summary__when">${esc(capitalize(dateLong(state.date)))}, ${esc(timeText(state.time))}</p>
                ${lines.length > 1
                    ? `<div class="bk-visit bk-visit--summary">${breakdownHtml(lines, totalText)}</div>`
                    : `<ul class="bk-summary__facts">
                           <li>Total del servicio: ${esc(totalText)}</li>
                       </ul>`}
            </div>

            <p class="bk-label">${options.length > 1 ? 'Cómo quieres pagar' : 'Tu pago'}</p>

            <div class="bk-options" id="bk-payment-options" role="radiogroup" aria-label="Forma de pago">
                ${options.map((option) => `
                    <button type="button" class="bk-option ${option.mode === state.paymentMode ? 'is-selected' : ''}"
                            role="radio" data-mode="${esc(option.mode)}"
                            aria-checked="${option.mode === state.paymentMode}">
                        <span class="bk-option__name">${esc(option.label)}</span>
                        <strong class="bk-option__amount">${esc(money(option.amount))}</strong>
                        <span class="bk-option__due">${esc(dueText(option))}</span>
                    </button>`).join('')}
            </div>

            <p class="bk-note">
                Pagas con Webpay (Transbank). Tu hora queda apartada mientras completas el pago.
            </p>
        `);
    }

    function dueText(option) {
        if (option.due === null || option.due === undefined) {
            return 'El saldo se confirma en el salón';
        }

        if (Number(option.due) > 0) {
            return 'Quedan ' + money(option.due) + ' para pagar en el salón';
        }

        return 'Queda todo pagado';
    }

    /**
     * Go to Webpay with the token of the transaction.
     */
    function submitToWebpay(payment) {
        const form = document.createElement('form');

        form.method = 'post';
        form.action = payment.url;

        const input = document.createElement('input');

        input.type = 'hidden';
        input.name = 'token_ws';
        input.value = payment.token;

        form.appendChild(input);
        document.body.appendChild(form);
        form.submit();
    }

    /**
     * Start the payment of the booking (or save the reschedule when it is already paid).
     */
    async function pay() {
        if (state.paying || !state.booking) {
            return;
        }

        const booking = state.booking;

        state.paying = true;
        renderBar();

        try {
            if (!booking.payment_required) {
                // Cita ya pagada que solo cambia de hora: no se cobra otra vez.
                const result = await App.Http.Booking.confirmBooking(booking.hold_token);

                const hash = result.appointment_hash || (appointmentData && appointmentData.hash);

                window.location.href = App.Utils.Url.siteUrl('booking_confirmation/of/' + hash);

                return;
            }

            track('webpay');

            const payment = await App.Http.Booking.checkoutBooking(
                booking.hold_token,
                state.paymentMode,
                paymentKey(),
            );

            submitToWebpay(payment);
        } catch (error) {
            showToast(error.message);

            state.paying = false;
            renderBar();
        }
    }

    /**
     * The client gave up the booking: the slot is freed.
     */
    function releaseHold() {
        const booking = state.booking;

        if (!booking || !booking.hold_token) {
            return;
        }

        state.booking = null;

        App.Http.Booking.releaseBooking(booking.hold_token).catch(() => {
            // The hold expires by itself if this fails.
        });
    }

    function refreshCaptcha() {
        $('#bk-captcha-img').attr('src', App.Utils.Url.siteUrl('captcha?' + Date.now()));
    }

    // Manage mode: cancel the appointment or delete the personal data ----------------------------------------

    function openCancelSheet(open) {
        $('#bk-backdrop, #bk-cancel-sheet').prop('hidden', !open);

        if (open) {
            $('#bk-cancel-reason').trigger('focus');
        }
    }

    function confirmCancel() {
        const $reason = $('#bk-cancel-reason');
        const reason = String($reason.val() || '').trim();

        setFieldError($reason, reason ? '' : 'Escribe el motivo para cancelar.');

        if (!reason) {
            return;
        }

        $('#hidden-cancellation-reason').val(reason);
        $('#cancel-appointment-form').trigger('submit');
    }

    async function deletePersonalData() {
        const $button = $('#bk-delete-data');

        if (!state.deleteArmed) {
            state.deleteArmed = true;
            $button.text('Toca otra vez para borrar tus datos');
            return;
        }

        try {
            await App.Http.Booking.deletePersonalInformation(vars('customer_token'));
            window.location.href = vars('base_url');
        } catch (error) {
            showToast(error.message);
        }
    }

    // Events ----------------------------------------------------------------------------------------------------

    function addEventListeners() {
        $back.on('click', goBack);

        window.addEventListener('popstate', (event) => {
            const step = event.state && event.state.bkStep;

            if (!step) {
                return;
            }

            state.depth = event.state.depth || 0;

            // Never show a step whose choices are missing (e.g. forward to "details" after changing the service).
            openLengthSheet(false);
            openAddSheet(false);

            // Leaving the payment step frees the slot that was being paid.
            if (step !== 'payment') {
                releaseHold();
            }

            if (step !== 'service' && (!state.serviceId || !lengthReady())) {
                render('service');
            } else if (step === 'details' && !state.time) {
                render('time');
            } else if (step === 'payment' && !state.booking) {
                render('details');
            } else {
                render(step);
            }
        });

        $search.on('input', () => {
            state.keyword = $search.val();
            renderServices();
        });

        $services.on('click', '[data-service]', (event) => {
            selectService(Number(event.currentTarget.dataset.service));
        });

        $services.on('click', 'a[href^="#bk-family-"]', (event) => {
            event.preventDefault();
            document.querySelector(event.currentTarget.getAttribute('href'))?.scrollIntoView({behavior: 'smooth'});
        });

        $pickedService.on('click', () => goBack());

        $visit.on('click', '[data-remove]', (event) => removeService(Number(event.currentTarget.dataset.remove)));
        $barAdd.on('click', () => openAddSheet(true));
        $addList.on('click', '[data-add]', (event) => addService(Number(event.currentTarget.dataset.add)));
        $addSearch.on('input', renderAddList);
        $('#bk-add-close').on('click', () => openAddSheet(false));

        $lengthOptions.on('click', '[data-length]', (event) => selectLength(event.currentTarget.dataset.length));
        $lengthChips.on('click', '[data-length]', (event) => selectLength(event.currentTarget.dataset.length));
        $('#bk-length-close').on('click', () => openLengthSheet(false));

        $providerChips.on('click', '[data-provider]', (event) => {
            const value = event.currentTarget.dataset.provider;

            state.providerId = value === ANY_PROVIDER ? ANY_PROVIDER : Number(value);
            state.date = null;
            state.time = null;
            renderTimeStep();
            renderBar();
        });

        $days.on('click', '.bk-day:not(:disabled)', (event) => {
            selectDate(event.currentTarget.dataset.date);
        });

        $slots.on('click', '[data-time]', (event) => {
            state.time = event.currentTarget.dataset.time;
            $slots.find('[data-time]').attr('aria-checked', 'false');
            $(event.currentTarget).attr('aria-checked', 'true');
            renderBar();
        });

        $summary.on('click', '[data-goto]', () => goBack());

        $payment.on('click', '[data-mode]', (event) => {
            state.paymentMode = event.currentTarget.dataset.mode;

            $payment.find('[data-mode]').attr('aria-checked', 'false');
            $(event.currentTarget).attr('aria-checked', 'true');
            renderPayment();
            renderBar();
        });

        $next.on('click', () => {
            if (state.step === 'time' && state.date && state.time) {
                goTo('details');
            } else if (state.step === 'details') {
                submit();
            } else if (state.step === 'payment') {
                pay();
            }
        });

        $form.on('submit', (event) => {
            event.preventDefault();
            submit();
        });

        $form.on('input', 'input, textarea', (event) => {
            if (event.target.id === 'phone-number') {
                event.target.value = nationalPhone(event.target.value).slice(0, 9);
            }
            if ($(event.target).hasClass('is-invalid')) {
                setFieldError($(event.target), '');
            }
        });

        $('#bk-captcha-refresh').on('click', refreshCaptcha);
        $('#bk-cancel-open').on('click', () => openCancelSheet(true));
        $('#bk-cancel-close').on('click', () => openCancelSheet(false));
        $('#bk-backdrop').on('click', () => {
            openCancelSheet(false);
            openLengthSheet(false);
            openAddSheet(false);
        });
        $('#bk-cancel-confirm').on('click', confirmCancel);
        $('#bk-delete-data').on('click', deletePersonalData);

        $(document).on('keydown', (event) => {
            if (event.key === 'Escape') {
                openCancelSheet(false);
                openLengthSheet(false);
                openAddSheet(false);
            }
        });
    }

    function initializeCookieNotice() {
        if (!Boolean(Number(vars('display_cookie_notice'))) || !window.cookieconsent) {
            return;
        }

        cookieconsent.initialise({
            palette: {
                popup: {background: '#ffffff', text: '#3f4b59'},
                button: {background: '#015288', text: '#ffffff'},
            },
            content: {
                message: lang('website_using_cookies_to_ensure_best_experience'),
                dismiss: 'OK',
            },
        });
    }

    /**
     * Initialize the module.
     */
    function initialize() {
        initializeCookieNotice();
        addEventListeners();
        fillCustomer();

        let step = 'service';

        if (manageMode && appointmentData) {
            const start = moment(appointmentData.start_datetime);

            state.serviceId = Number(appointmentData.id_services);
            state.extras = (vars('appointment_services') || [])
                .map(Number)
                .filter((id) => id !== state.serviceId && service(id));
            state.hairLength = appointmentData.hair_length || null;
            state.providerId = Number(appointmentData.id_users_provider);
            state.date = start.format('YYYY-MM-DD');
            state.time = start.format('HH:mm');
            step = service(state.serviceId) && lengthReady() ? 'time' : 'service';
        } else {
            // Links from blondor.cl open the chosen service directly (?service=62), optionally with a provider and,
            // for services priced by length, the length (?length=long).
            const linked = String(App.Utils.Url.queryParam('service') || '')
                .split(',')
                .map((id) => service(id))
                .filter(Boolean);
            const fromLink = linked[0];

            if (fromLink) {
                const length = App.Utils.Url.queryParam('length');

                state.serviceId = fromLink.id;

                // ?service=62,25: the other services join the visit while they fit (same professional and lengths).
                if (MULTI_ONLINE) {
                    linked.slice(1).forEach((item) => {
                        const ids = visitIds();

                        if (ids.length < VisitPricing.MAX_SERVICES && addableServices().some((entry) => entry.id === item.id)) {
                            state.extras.push(item.id);
                        }
                    });
                }

                state.hairLength = visitLengths().includes(length) ? length : null;
                state.providerId = defaultProviderId(visitIds());

                const providerParam = Number(App.Utils.Url.queryParam('provider'));

                if (providersForVisit().some((provider) => provider.id === providerParam)) {
                    state.providerId = providerParam;
                }

                step = lengthReady() ? 'time' : 'service';

                // A free hour tapped on a promo landing (?date=2026-11-20&time=18:30) comes already chosen; if it was
                // taken meanwhile, renderSlots() drops it and the client picks another one.
                const date = String(App.Utils.Url.queryParam('date') || '');
                const time = String(App.Utils.Url.queryParam('time') || '');

                if (step === 'time' && /^\d{4}-\d{2}-\d{2}$/.test(date) && date >= moment().format('YYYY-MM-DD')) {
                    state.date = date;
                    state.time = /^\d{2}:\d{2}$/.test(time) ? time : null;
                }
            }
        }

        track('agenda');

        history.replaceState({bkStep: step, depth: 0}, '');
        render(step);

        // A link to a service priced by length, without the length: ask it right away.
        if (step === 'service' && state.serviceId && !lengthReady()) {
            openLengthSheet(true);
        }
    }

    document.addEventListener('DOMContentLoaded', initialize);

    return {};
})();
