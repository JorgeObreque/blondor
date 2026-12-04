/* ----------------------------------------------------------------------------
 * Blondor - blondor.cl
 *
 * Los servicios y precios vienen de la agenda (public_catalog), así el sitio siempre muestra lo mismo que la
 * reserva. Cada servicio abre la reserva con ese servicio ya elegido (?service=ID). Los que se cobran según el largo
 * del pelo se despliegan en la misma fila con una tarjeta por largo (silueta y precio), y cada tarjeta abre la reserva
 * con ese largo elegido (&length=long).
 * ---------------------------------------------------------------------------- */

(function () {
    // En local el sitio corre en :8087 y la agenda en :8088 del mismo equipo (también por IP de la red, para probar
    // desde el celular); en producción, agenda.blondor.cl.
    const isLocal = location.port === '8087';
    const AGENDA = isLocal ? `http://${location.hostname}:8088` : document.body.dataset.agenda;
    const BOOK = AGENDA + '/index.php/booking';

    /**
     * Families shown on the site, in this order. Same matching rules as the agenda (/precios and the booking page).
     */
    const FAMILIES = [
        {key: 'color', label: 'Color y mechas', test: /color|balay|babyl|mechas|visos|contouring|canas|decolor/},
        {key: 'corte', label: 'Cortes', test: /^corte\b/},
        {key: 'tratamiento', label: 'Tratamientos', test: /botox|olaplex|k18|ampolla|total mask|hidratante|masaje/},
        {key: 'alisado', label: 'Alisado y peinados', test: /alisado|brushing|peinado|ondas|permanente/},
        {key: 'otros', label: 'Otros', test: /./},
    ];

    const PROMO = /^promo/;

    /**
     * A promotion: marked as such in the agenda («¿Es promoción?»), or named «Promo…».
     */
    function isPromo(service) {
        return Boolean(service.is_promo) || PROMO.test(normalize(service.name));
    }

    /**
     * The landing page of a promotion (the destination of its ads), when it has one.
     */
    const PROMO_PAGES = {62: 'promo-corte.html', 69: 'promo-balayage.html'};

    const PROMO_DAYS = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados', 'domingos'];

    /**
     * Same lengths as the agenda (App.Utils.HairLength in agenda/assets/js/utils/hair_length.js). "end" is where the
     * hair ends in the figure.
     */
    const LENGTHS = [
        {key: 'short', label: 'Corto', hint: 'Hasta el hombro', end: 40},
        {key: 'medium', label: 'Mediano', hint: 'Hasta el brasier', end: 58},
        {key: 'long', label: 'Largo', hint: 'Hasta la cintura', end: 76},
        {key: 'xlong', label: 'Extra largo', hint: 'Bajo la cintura', end: 97},
    ];

    function normalize(text) {
        return String(text || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .trim();
    }

    function esc(text) {
        return String(text ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'})[c]);
    }

    /**
     * "MECHAS CON PAPEL" → "Mechas con papel", "color raiz" → "Color raiz".
     */
    function displayName(name) {
        const clean = String(name || '').trim().replace(/\s+/g, ' ');
        const lower = clean === clean.toUpperCase() ? clean.toLowerCase() : clean;

        return lower.charAt(0).toUpperCase() + lower.slice(1);
    }

    function money(value) {
        return '$' + Math.round(value).toLocaleString('es-CL');
    }

    function duration(minutes) {
        if (minutes < 60) {
            return minutes + ' min';
        }

        const hours = Math.floor(minutes / 60);
        const rest = minutes % 60;

        return hours + ' h' + (rest ? ' ' + rest + ' min' : '');
    }

    /**
     * Origen de la visita (?ref=ADS:CMP-XXXXXX-ABCD en los anuncios, ?ref=IG-BIO en redes). Viaja a la agenda en cada
     * enlace de reserva y, de respaldo, en una cookie de .blondor.cl (la agenda está en otro subdominio y no ve el
     * localStorage del sitio). Gana el último clic y dura 7 días. Solo sirve para medir: nunca cambia un precio.
     */
    const REF_PATTERN = /^[A-Z0-9][A-Z0-9:_-]{1,47}$/;

    function cleanRef(value) {
        const ref = String(value || '').trim().toUpperCase();

        return REF_PATTERN.test(ref) ? ref : null;
    }

    /**
     * Visitas que llegan desde un asistente de IA (la clienta le preguntó y este recomendó Blondor). Los asistentes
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

    function captureRef() {
        // Un código de anuncio en el enlace manda; si no hay, cuenta el asistente de IA desde el que llegó.
        const fromUrl = cleanRef(new URLSearchParams(location.search).get('ref')) || aiSource();

        if (fromUrl) {
            const domain = location.hostname.endsWith('blondor.cl') ? '; Domain=.blondor.cl' : '';
            const secure = location.protocol === 'https:' ? '; Secure' : '';

            document.cookie = 'bl_ref=' + encodeURIComponent(fromUrl) + '; Max-Age=604800; Path=/; SameSite=Lax'
                + domain + secure;

            return fromUrl;
        }

        const match = document.cookie.match(/(?:^|;\s*)bl_ref=([^;]*)/);

        try {
            return match ? cleanRef(decodeURIComponent(match[1])) : null;
        } catch (error) {
            return null;
        }
    }

    const REF = captureRef();

    /**
     * Recorrido de la visita (sin datos personales): un identificador al azar en la cookie bl_sid de .blondor.cl que
     * comparten el sitio y la agenda y vence tras 30 minutos sin actividad. La agenda anota hasta qué paso llegó.
     */
    function visitId() {
        const match = document.cookie.match(/(?:^|;\s*)bl_sid=([a-z0-9]{16,40})/);
        let id = match ? match[1] : '';

        if (!id) {
            const bytes = new Uint8Array(12);
            crypto.getRandomValues(bytes);
            id = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
        }

        const domain = location.hostname.endsWith('blondor.cl') ? '; Domain=.blondor.cl' : '';
        const secure = location.protocol === 'https:' ? '; Secure' : '';

        document.cookie = 'bl_sid=' + id + '; Max-Age=1800; Path=/; SameSite=Lax' + domain + secure;

        return id;
    }

    function track(step) {
        try {
            navigator.sendBeacon(
                AGENDA + '/index.php/funnel/track',
                JSON.stringify({session: visitId(), step, ref: REF}),
            );
        } catch (error) {
            // Medir nunca debe romper la página.
        }
    }

    /**
     * Si la clienta prefiere escribir, el código viaja en el mensaje de WhatsApp para que la operadora lo copie en la
     * cita (Publicador lo busca en las notas). Sin origen el enlace queda igual.
     */
    function whatsappText(text) {
        return REF ? text + ' (ref: ' + REF + ')' : text;
    }

    function bookUrl(serviceId, length) {
        const params = new URLSearchParams();

        if (serviceId) {
            params.set('service', serviceId);

            if (length) {
                params.set('length', length);
            }
        }

        if (REF) {
            params.set('ref', REF);
        }

        const query = params.toString();

        return query ? BOOK + '?' + query : BOOK;
    }

    /**
     * Back view of a figure with the hair down to that length, and a line where it ends (same figure as the agenda).
     */
    function hairFigure(length) {
        const end = length.end;
        const spread = Math.min(5, (end - 40) / 12 + 1);

        return `
            <svg class="hair-figure" viewBox="0 0 80 120" aria-hidden="true">
                <path class="hair-figure__body"
                      d="M35 26h10v6c9 1 15 4 16 10l-3 20c-1 6-3 10-4 14 3 6 5 14 5 24l-1 20H22l-1-20c0-10 2-18 5-24-1-4-3-8-4-14l-3-20c1-6 7-9 16-10z"/>
                <path class="hair-figure__body" d="M62 40c4 2 5 7 5 13l1 34c0 4-5 4-5 0l-2-27z"/>
                <path class="hair-figure__body" d="M18 40c-4 2-5 7-5 13l-1 34c0 4 5 4 5 0l2-27z"/>
                <ellipse class="hair-figure__body" cx="40" cy="17" rx="10" ry="11"/>
                <path class="hair-figure__hair"
                      d="M29 21C28 2 52 2 51 21L${52 + spread} ${end - 5}Q40 ${end + 3} ${28 - spread} ${end - 5}Z"/>
                <path class="hair-figure__mark" d="M6 ${end}H74"/>
            </svg>`;
    }

    function linkBookingButtons() {
        document.querySelectorAll('[data-book]').forEach((link) => {
            link.href = bookUrl(link.dataset.book);
        });

        if (!REF) {
            return;
        }

        document.querySelectorAll('[data-wa]').forEach((link) => {
            try {
                const url = new URL(link.href);
                url.searchParams.set('text', whatsappText(url.searchParams.get('text') || ''));
                link.href = url.toString();
            } catch (error) {
                // Enlace raro: se deja como está.
            }
        });
    }

    /**
     * "Promo corte - masaje capilar - peinado" → "Corte, masaje capilar y peinado"; "Balayage promo (lun a mié)" →
     * "Balayage" (the days go below the price).
     */
    function promoTitle(name) {
        const clean = String(name || '')
            .replace(/\([^)]*\)/g, ' ')
            .replace(/\bpromo(ci[oó]n)?\b/gi, ' ')
            .replace(/\s+/g, ' ')
            .replace(/^[\s\-–]+|[\s\-–]+$/g, '');
        const parts = displayName(clean)
            .split(/\s+-\s+/)
            .map((part, index) => (index ? part.toLowerCase() : part));

        return parts.length > 1 ? parts.slice(0, -1).join(', ') + ' y ' + parts[parts.length - 1] : parts[0];
    }

    /**
     * "Solo lunes a miércoles · 3 cupos por día · Dura 3 h".
     */
    function promoFine(promo) {
        const days = (promo.promo_weekdays || []).map(Number).filter((day) => day >= 1 && day <= 7).sort((a, b) => a - b);
        const consecutive = days.length > 2 && days.every((day, index) => !index || day === days[index - 1] + 1);
        const daysText = !days.length || days.length === 7
            ? ''
            : 'Solo ' + (consecutive
                ? PROMO_DAYS[days[0] - 1] + ' a ' + PROMO_DAYS[days[days.length - 1] - 1]
                : days.map((day) => PROMO_DAYS[day - 1]).join(', ').replace(/, ([^,]*)$/, ' y $1'));

        return [
            daysText,
            promo.promo_daily_quota ? promo.promo_daily_quota + ' cupos por día' : '',
            'Dura ' + duration(promo.duration),
        ].filter(Boolean).join(' · ') + '.';
    }

    /**
     * The regular price of a promotion: the price of the service it discounts (the shortest length's when it is
     * priced by length). Null when the promotion names none or it is not cheaper.
     */
    function regularPrice(promo, services) {
        const regular = promo.promo_regular_service_id
            ? services.find((service) => service.id === promo.promo_regular_service_id)
            : null;

        if (!regular) {
            return null;
        }

        const prices = (regular.variants || []).map((variant) => Number(variant.price)).filter((price) => price > 0);
        const price = prices.length ? Math.min(...prices) : Number(regular.price);

        return price > promo.price ? {price, from: prices.length > 1 || regular.price_type === 'from'} : null;
    }

    function promoCard(promo, services) {
        const regular = regularPrice(promo, services);
        const page = PROMO_PAGES[promo.id];

        return `
            <article class="promo__card">
                <span class="promo__tag">Promoción</span>
                <h2>${esc(promoTitle(promo.name))}</h2>
                <div class="promo__price">
                    ${regular
                        ? `<s aria-label="Precio normal ${regular.from ? 'desde ' : ''}${esc(money(regular.price))}">${esc(money(regular.price))}</s>`
                        : ''}
                    <strong>${promo.price_type === 'from' ? 'desde ' : ''}${esc(money(promo.price))}</strong>
                </div>
                ${regular
                    ? `<p class="promo__saving">Ahorras ${regular.from ? 'desde ' : ''}${esc(money(regular.price - promo.price))}</p>`
                    : ''}
                <p class="promo__fine">${esc(promoFine(promo))}</p>
                <div class="promo__actions">
                    <a class="btn btn--blue" data-book="${promo.id}" href="${esc(bookUrl(promo.id))}">Reservar la promo</a>
                    ${page ? `<a class="promo__more" href="${page}">Ver detalles</a>` : ''}
                </div>
            </article>`;
    }

    /**
     * The promotion of every visit: two or more services together, a discount on each one that is not a promotion.
     */
    /**
     * The 10% dcto. of a visit: cuts and massages, with a color, highlights, straightening or botox, or together.
     * Same rule as the agenda (Visit_pricing).
     */
    function visitCard(rule) {
        const percent = esc(rule.percent);

        return `
            <article class="promo__card promo__card--visit">
                <span class="promo__tag">Combina y ahorra</span>
                <h2>Tu corte o masaje con ${percent}% dcto.</h2>
                <ul class="promo__rules">
                    <li><strong>Con color, mechas, alisado o botox:</strong> tu corte o masaje capilar lleva ${percent}% dcto.</li>
                    <li><strong>Corte + masaje capilar:</strong> ${percent}% dcto. en el total de los dos.</li>
                </ul>
                <p class="promo__fine">En la misma visita y para la misma persona. Al elegir la hora, toca «Agregar servicio». No se suma a otras promociones.</p>
                <div class="promo__actions">
                    <a class="btn btn--blue" href="${esc(bookUrl())}">Reservar</a>
                </div>
            </article>`;
    }

    /**
     * Promotions carousel: one card per promotion of the agenda (the featured one first, then the cheapest) and the
     * card of the visits with several services. Swipe on the phone; dots and arrows to move between the cards.
     */
    function renderPromo(services, rule) {
        const section = document.getElementById('promo');
        const track = document.getElementById('promo-track');
        const featured = Number(section.dataset.featured);
        const promos = services
            .filter((service) => isPromo(service) && service.price > 0)
            .sort((a, b) => (b.id === featured) - (a.id === featured) || a.price - b.price);

        const cards = promos.map((promo) => promoCard(promo, services));

        if (rule && rule.online && Number(rule.percent) > 0) {
            cards.push(visitCard(rule));
        }

        if (!cards.length) {
            section.hidden = true;
            return;
        }

        track.innerHTML = cards.join('');
        track.classList.toggle('promo__track--single', cards.length === 1);

        Array.from(track.children).forEach((card, index) => {
            card.setAttribute('role', 'group');
            card.setAttribute('aria-roledescription', 'diapositiva');
            card.setAttribute('aria-label', (index + 1) + ' de ' + cards.length);
        });

        setupPromoCarousel(cards.length);
    }

    function setupPromoCarousel(count) {
        const track = document.getElementById('promo-track');
        const nav = document.getElementById('promo-nav');
        const dots = document.getElementById('promo-dots');

        nav.hidden = count < 2;

        if (count < 2) {
            return;
        }

        dots.innerHTML = Array.from({length: count}, (item, index) =>
            `<button type="button" class="promo__dot" data-promo-index="${index}" aria-label="Promoción ${index + 1} de ${count}"></button>`,
        ).join('');

        const cards = () => Array.from(track.children);

        // The card whose left edge is closest to the start of the track.
        const current = () => {
            const left = track.getBoundingClientRect().left;
            let best = 0;
            let distance = Infinity;

            cards().forEach((card, index) => {
                const gap = Math.abs(card.getBoundingClientRect().left - left - parseFloat(getComputedStyle(track).paddingLeft));

                if (gap < distance) {
                    distance = gap;
                    best = index;
                }
            });

            return best;
        };

        const go = (index) => {
            const card = cards()[Math.max(0, Math.min(count - 1, index))];
            const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';

            track.scrollTo({left: card.offsetLeft - track.firstElementChild.offsetLeft, behavior});
        };

        const update = () => {
            const atEnd = track.scrollLeft + track.clientWidth >= track.scrollWidth - 4;
            // At the end the last card is the one in view, even when two cards fit side by side.
            const index = atEnd && track.scrollLeft > 4 ? count - 1 : current();

            dots.querySelectorAll('.promo__dot').forEach((dot, i) => {
                dot.setAttribute('aria-current', String(i === index));
            });

            nav.querySelector('[data-promo-step="-1"]').disabled = track.scrollLeft <= 4;
            nav.querySelector('[data-promo-step="1"]').disabled = atEnd;
        };

        let frame = null;

        track.addEventListener('scroll', () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(update);
        }, {passive: true});

        window.addEventListener('resize', update);

        dots.addEventListener('click', (event) => {
            const dot = event.target.closest('[data-promo-index]');

            if (dot) {
                go(Number(dot.dataset.promoIndex));
            }
        });

        nav.querySelectorAll('[data-promo-step]').forEach((button) => {
            button.addEventListener('click', () => go(current() + Number(button.dataset.promoStep)));
        });

        update();
    }

    /**
     * A service priced by hair length: the row looks like the others (price as set in the agenda, "desde" included)
     * and opens in place to choose the length, one card per length with its figure and price. Each card books with
     * that length.
     */
    function variantRow(service) {
        const durations = [...new Set(service.variants.map((variant) => variant.duration))];
        const meta = durations.length > 1
            ? duration(Math.min(...durations)) + ' a ' + duration(Math.max(...durations))
            : duration(durations[0]);
        const pickerId = 'svc-lengths-' + service.id;

        return `
            <li class="svc-item">
                <button type="button" class="svc svc--toggle" aria-expanded="false" aria-controls="${pickerId}">
                    <span class="svc__name">${esc(displayName(service.name))}</span>
                    <span class="svc__meta">${esc(meta)}</span>
                    <span class="svc__price">
                        ${service.price > 0 ? `<strong>${service.price_type === 'from' ? '<small>desde</small>' : ''}${esc(money(service.price))}</strong>` : ''}
                        <span class="svc__go">Elegir largo <span class="svc__chevron" aria-hidden="true">›</span></span>
                    </span>
                </button>
                <div class="svc__picker" id="${pickerId}">
                    <div class="svc__picker-inner">
                        <p class="svc__picker-lead">¿Qué largo tienes? Mídelo con el pelo suelto, por la espalda.</p>
                        <div class="svc__lengths">
                            ${service.variants
                                .map((variant) => {
                                    const length = LENGTHS.find((item) => item.key === variant.hair_length);

                                    return `
                                        <a class="svc__length" href="${esc(bookUrl(service.id, variant.hair_length))}" tabindex="-1"
                                           aria-label="Reservar ${esc(displayName(service.name))}, pelo ${esc(length.label.toLowerCase())}, ${esc(money(variant.price))}">
                                            ${hairFigure(length)}
                                            <strong>${esc(length.label)}</strong>
                                            <span>${esc(length.hint)}</span>
                                            <b>${esc(money(variant.price))}</b>
                                        </a>`;
                                })
                                .join('')}
                        </div>
                    </div>
                </div>
            </li>`;
    }

    /**
     * Open one service priced by length (and close the one that was open).
     */
    function toggleLengths(button) {
        const open = button.getAttribute('aria-expanded') !== 'true';

        document.querySelectorAll('.svc--toggle[aria-expanded="true"]').forEach((other) => {
            if (other !== button) {
                setExpanded(other, false);
            }
        });

        setExpanded(button, open);
    }

    function setExpanded(button, open) {
        button.setAttribute('aria-expanded', String(open));
        document.getElementById(button.getAttribute('aria-controls')).querySelectorAll('a').forEach((link) => {
            link.tabIndex = open ? 0 : -1;
        });
    }

    function serviceRow(service) {
        if ((service.variants || []).length) {
            return variantRow(service);
        }

        const price = service.price > 0
            ? `<strong>${service.price_type === 'from' ? '<small>desde</small>' : ''}${esc(money(service.price))}</strong>`
            : '<span class="svc__ask">Precio a confirmar</span>';

        return `
            <li>
                <a class="svc" href="${esc(bookUrl(service.id))}">
                    <span class="svc__name">${esc(displayName(service.name))}</span>
                    <span class="svc__meta">${esc(duration(service.duration))}</span>
                    <span class="svc__price">${price}<span class="svc__go">Reservar ›</span></span>
                </a>
            </li>`;
    }

    function renderServices(services) {
        const tabs = document.getElementById('tabs');
        const panels = document.getElementById('panels');

        const groups = FAMILIES.map((family) => ({
            family,
            items: services
                .filter((service) => !isPromo(service))
                .filter((service) => FAMILIES.find((candidate) => candidate.test.test(normalize(service.name))) === family)
                .sort((a, b) => displayName(a.name).localeCompare(displayName(b.name), 'es')),
        })).filter((group) => group.items.length);

        tabs.innerHTML = groups
            .map(
                (group, index) => `
                    <button class="tab" role="tab" id="tab-${group.family.key}" aria-controls="panel-${group.family.key}"
                            aria-selected="${index === 0}">${esc(group.family.label)}</button>`,
            )
            .join('');

        panels.innerHTML = groups
            .map(
                (group, index) => `
                    <div class="svc-panel" role="tabpanel" id="panel-${group.family.key}" aria-labelledby="tab-${group.family.key}" ${index ? 'hidden' : ''}>
                        <ul class="svc-list">${group.items.map(serviceRow).join('')}</ul>
                    </div>`,
            )
            .join('');

        panels.addEventListener('click', (event) => {
            const toggle = event.target.closest('.svc--toggle');

            if (toggle) {
                toggleLengths(toggle);
            }
        });

        tabs.addEventListener('click', (event) => {
            const tab = event.target.closest('.tab');

            if (!tab) {
                return;
            }

            tabs.querySelectorAll('.tab').forEach((item) => {
                const selected = item === tab;

                item.setAttribute('aria-selected', String(selected));
                document.getElementById(item.getAttribute('aria-controls')).hidden = !selected;
            });
        });
    }

    function renderFallback() {
        document.getElementById('panels').innerHTML = `
            <div class="svc-fallback">
                <p>No pudimos cargar la lista de precios. Puedes verlos al reservar.</p>
                <a class="btn btn--blue" href="${esc(bookUrl())}">Ver servicios y reservar</a>
            </div>`;
    }

    async function loadCatalog() {
        // Blondor: the promotion of the visits with several services (the carousel works without it).
        const visitRule = fetch(AGENDA + '/index.php/public_catalog/visit_rule', {credentials: 'omit'})
            .then((response) => (response.ok ? response.json() : null))
            .catch(() => null);

        try {
            const response = await fetch(AGENDA + '/index.php/public_catalog', {credentials: 'omit'});

            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            const services = await response.json();

            renderServices(services);
            renderPromo(services, await visitRule);
        } catch (error) {
            renderFallback();
        }
    }

    /**
     * Gift cards: the products slide away (right to left) and the form comes in with the chosen card; "Elegir otra"
     * slides back. The form posts to the agenda, which sends the buyer to Webpay.
     */
    function setupGiftCards() {
        const slider = document.getElementById('gc-slider');

        if (!slider) {
            return;
        }

        const MIN = 10000;
        const MAX = 500000;
        const SLIDE_MS = 450;
        const form = document.getElementById('gc-form');
        const productsPane = document.getElementById('gc-pane-products');
        const formPane = document.getElementById('gc-pane-form');
        const other = document.getElementById('gc-other');
        const otherInput = document.getElementById('gc-other-amount');
        const amount = document.getElementById('gc-amount');
        const selectedAmount = document.getElementById('gc-selected-amount');
        const pay = document.getElementById('gc-pay');
        const error = document.getElementById('gc-error');
        let selected = '30000';
        let lastProduct = null;

        form.action = AGENDA + '/index.php/gift_cards/checkout';

        function currentAmount() {
            return selected === 'other' ? Number(otherInput.value.replace(/\D/g, '')) || 0 : Number(selected);
        }

        function update() {
            const value = currentAmount();

            other.hidden = selected !== 'other';
            amount.value = value;
            selectedAmount.textContent = value ? money(value) : 'Personalizado';
            pay.textContent = value ? 'Pagar ' + money(value) + ' con Webpay' : 'Pagar con Webpay';
            error.hidden = true;
            fitHeight();
        }

        // The slider takes the height of the visible pane, so the section does not keep the taller one's space.
        function fitHeight() {
            const pane = slider.dataset.pane === 'form' ? formPane : productsPane;

            slider.style.height = pane.offsetHeight + 'px';
        }

        function show(pane) {
            const toForm = pane === 'form';

            slider.dataset.pane = pane;
            productsPane.inert = toForm;
            formPane.inert = !toForm;
            fitHeight();

            // On the phone, bring the top of the card into view if it scrolled away.
            const top = slider.getBoundingClientRect().top;

            if (top < 70 || top > window.innerHeight * 0.6) {
                slider.scrollIntoView({behavior: 'smooth', block: 'start'});
            }

            setTimeout(() => {
                const target = toForm ? (selected === 'other' ? otherInput : form.elements.buyer_name) : lastProduct;

                target?.focus({preventScroll: true});
            }, SLIDE_MS);
        }

        productsPane.addEventListener('click', (event) => {
            const product = event.target.closest('.gc-product');

            if (!product) {
                return;
            }

            lastProduct = product;
            selected = product.dataset.amount;
            update();
            show('form');
        });

        document.getElementById('gc-back').addEventListener('click', () => show('products'));

        otherInput.addEventListener('input', () => {
            const digits = otherInput.value.replace(/\D/g, '');

            otherInput.value = digits ? money(Number(digits)) : '';
            update();
        });

        form.addEventListener('submit', (event) => {
            const value = currentAmount();
            let message = '';

            if (value < MIN || value > MAX) {
                message = 'El monto debe estar entre ' + money(MIN) + ' y ' + money(MAX) + '.';
            } else if (!form.checkValidity()) {
                message = 'Completa tu nombre y un correo válido: ahí te enviamos la gift card.';
            }

            if (message) {
                event.preventDefault();
                error.textContent = message;
                error.hidden = false;
                fitHeight();
                return;
            }

            pay.disabled = true;
            pay.textContent = 'Abriendo Webpay…';
        });

        // Volver con el botón atrás desde Webpay no debe dejar el botón bloqueado.
        window.addEventListener('pageshow', () => {
            pay.disabled = false;
            update();
        });

        window.addEventListener('resize', fitHeight);
        window.addEventListener('load', fitHeight); // Las fuentes cambian la altura al cargar.

        update();
    }

    /**
     * Portada: galería de trabajos. assets/galeria/galeria.json (fotos) lo genera scripts/galeria/ desde la carpeta
     * «imagenes» del Drive de Publicador; assets/galeria/video/videos.json (videos «antes y después») se arma con
     * scripts/galeria/video.sh. Los videos van primero. Si no hay fotos, quedan las de respaldo que trae el HTML.
     * Se muestran en un carrusel: en el celular se desliza con el dedo; en escritorio, con las flechas.
     */

    function setupWorks() {
        const grid = document.getElementById('works');
        if (!grid) return;
        const more = document.getElementById('works-more');

        // Sin movimiento automático para quien pidió menos movimiento o ahorro de datos.
        const calm =
            window.matchMedia('(prefers-reduced-motion: reduce)').matches ||
            Boolean(navigator.connection && navigator.connection.saveData);

        const getItems = (url) =>
            fetch(url, {cache: 'no-cache'})
                .then((r) => (r.ok ? r.json() : null))
                .then((data) => (data && Array.isArray(data.items) ? data.items.filter((it) => it && it.src) : []))
                .catch(() => []);

        Promise.all([getItems('assets/galeria/video/videos.json'), getItems('assets/galeria/galeria.json')]).then(
            ([videos, photos]) => {
                if (!videos.length && photos.length < 4) return;
                const photoButtons = photos.length >= 4 ? photos.map(workButton) : [...grid.children];
                grid.replaceChildren(...videos.map(videoButton), ...photoButtons);
                grid.scrollLeft = 0;
                updateCarousel();
                playWhenVisible();
            },
        );

        function workButton(it, i) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'work';
            b.dataset.full = it.src;
            if (it.caption) b.dataset.caption = it.caption;
            const img = document.createElement('img');
            img.src = it.thumb || it.src;
            if (it.thumb && it.thumbW && it.w && it.thumbW < it.w) {
                img.srcset = `${it.thumb} ${it.thumbW}w, ${it.src} ${it.w}w`;
                img.sizes = '(min-width: 860px) 220px, 272px';
            }
            img.alt = it.alt || it.caption || 'Trabajo de Blondor';
            if (it.w && it.h) {
                img.width = it.w;
                img.height = it.h;
            }
            img.decoding = 'async';
            if (i >= 4) img.loading = 'lazy';
            b.append(img);
            if (it.caption) b.append(caption(it.caption));
            return b;
        }

        function videoButton(it) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'work work--video';
            b.dataset.video = it.src;
            b.dataset.poster = it.poster || '';
            if (it.caption) b.dataset.caption = it.caption;
            if (it.service) b.dataset.service = it.service;
            if (it.serviceName) b.dataset.serviceName = it.serviceName;
            b.setAttribute('aria-label', `Ver video: ${it.alt || it.caption || 'trabajo de Blondor'}`);

            // Video mudo en loop, como una foto viva. Se carga y reproduce solo mientras está en pantalla.
            const v = document.createElement('video');
            v.muted = true;
            v.loop = true;
            v.playsInline = true;
            v.preload = 'none';
            v.setAttribute('aria-hidden', 'true');
            if (it.poster) v.poster = it.poster;
            if (it.w && it.h) {
                v.width = it.w;
                v.height = it.h;
            }
            if (!calm) v.dataset.src = it.src;
            b.append(v);

            const badge = document.createElement('span');
            badge.className = 'work__play';
            badge.innerHTML =
                '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l11-6.5z" fill="currentColor"/></svg>';
            badge.append(document.createTextNode(it.badge || 'Antes y después'));
            b.append(badge);
            // Sin pie en la grilla: el video ya trae sus etiquetas (ANTES, DESPUÉS). El pie se ve en el visor.
            return b;
        }

        function caption(text) {
            const cap = document.createElement('span');
            cap.className = 'work__cap';
            cap.textContent = text;
            return cap;
        }

        function playWhenVisible() {
            const videos = [...grid.querySelectorAll('.work--video video[data-src]')];
            if (!videos.length || !('IntersectionObserver' in window)) return;
            const io = new IntersectionObserver(
                (entries) => {
                    for (const e of entries) {
                        const v = e.target;
                        if (e.isIntersecting) {
                            if (!v.src) v.src = v.dataset.src;
                            v.play().catch(() => {});
                        } else {
                            v.pause();
                        }
                    }
                },
                {threshold: 0.25},
            );
            videos.forEach((v) => io.observe(v));
        }

        // Carrusel ---------------------------------------------------------------
        const count = document.getElementById('works-count');
        const bar = document.getElementById('works-bar');
        const prev = document.getElementById('works-prev');
        const next = document.getElementById('works-next');

        // Ancho de un paso: una tarjeta más el espacio entre tarjetas.
        function step() {
            const first = grid.querySelector('.work');
            if (!first) return grid.clientWidth;
            return first.getBoundingClientRect().width + (parseFloat(getComputedStyle(grid).columnGap) || 0);
        }

        function updateCarousel() {
            const total = grid.querySelectorAll('.work').length;
            const max = grid.scrollWidth - grid.clientWidth;
            const atEnd = grid.scrollLeft >= max - 4;
            const index = atEnd ? total - 1 : Math.min(total - 1, Math.round(grid.scrollLeft / step()));
            count.textContent = total ? `${index + 1} / ${total}` : '';
            bar.style.width = `${total ? ((index + 1) / total) * 100 : 0}%`;
            prev.disabled = grid.scrollLeft <= 4;
            next.disabled = atEnd;
        }

        let ticking = false;
        grid.addEventListener(
            'scroll',
            () => {
                if (ticking) return;
                ticking = true;
                requestAnimationFrame(() => {
                    ticking = false;
                    updateCarousel();
                });
            },
            {passive: true},
        );
        window.addEventListener('resize', updateCarousel);
        prev.addEventListener('click', () => grid.scrollBy({left: -step(), behavior: calm ? 'auto' : 'smooth'}));
        next.addEventListener('click', () => grid.scrollBy({left: step(), behavior: calm ? 'auto' : 'smooth'}));
        updateCarousel();

        // Visor ------------------------------------------------------------------
        const lb = document.getElementById('lb');
        const lbImg = document.getElementById('lb-img');
        const lbVideo = document.getElementById('lb-video');
        const lbCap = document.getElementById('lb-cap');
        const lbCount = document.getElementById('lb-count');
        const lbBook = document.getElementById('lb-book');
        let current = 0;

        const all = () => [...grid.querySelectorAll('.work')];

        function show(i) {
            const list = all();
            current = (i + list.length) % list.length;
            const b = list[current];
            const isVideo = Boolean(b.dataset.video);

            lbVideo.pause();
            lbImg.hidden = isVideo;
            lbVideo.hidden = !isVideo;
            lbBook.hidden = !(isVideo && b.dataset.service);

            if (isVideo) {
                lbImg.removeAttribute('src');
                lbVideo.poster = b.dataset.poster;
                lbVideo.src = b.dataset.video;
                lbVideo.currentTime = 0;
                lbVideo.play().catch(() => {});
                if (b.dataset.service) {
                    lbBook.href = bookUrl(b.dataset.service);
                    lbBook.textContent = `Reservar ${(b.dataset.serviceName || 'esta hora').toLowerCase()}`;
                }
            } else {
                lbVideo.removeAttribute('src');
                lbVideo.load();
                lbImg.src = b.dataset.full;
                lbImg.alt = b.querySelector('img').alt;
            }
            lbCap.textContent = b.dataset.caption || '';
            lbCount.textContent = `${current + 1} / ${list.length}`;
            const next = list[(current + 1) % list.length];
            if (next && next.dataset.full) new Image().src = next.dataset.full;
        }

        grid.addEventListener('click', (e) => {
            const b = e.target.closest('.work');
            if (!b || typeof lb.showModal !== 'function') return;
            show(all().indexOf(b));
            lb.showModal();
        });

        more.addEventListener('click', () => {
            if (typeof lb.showModal !== 'function') return;
            show(0);
            lb.showModal();
        });

        lb.addEventListener('close', () => lbVideo.pause());
        document.getElementById('lb-close').addEventListener('click', () => lb.close());
        document.getElementById('lb-prev').addEventListener('click', () => show(current - 1));
        document.getElementById('lb-next').addEventListener('click', () => show(current + 1));
        lb.addEventListener('click', (e) => {
            if (e.target === lb) lb.close();
        });
        lb.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowLeft') show(current - 1);
            if (e.key === 'ArrowRight') show(current + 1);
        });

        // Deslizar para cambiar de foto (no sobre el video: ahí el dedo mueve la barra de tiempo).
        let startX = null;
        lb.addEventListener('pointerdown', (e) => {
            startX = e.target === lbVideo ? null : e.clientX;
        });
        lb.addEventListener('pointerup', (e) => {
            if (startX === null) return;
            const dx = e.clientX - startX;
            startX = null;
            if (Math.abs(dx) > 50) show(current + (dx < 0 ? 1 : -1));
        });
    }

    track('site');
    setupWorks();
    linkBookingButtons();
    loadCatalog();
    setupGiftCards();
})();
