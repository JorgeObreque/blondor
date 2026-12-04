/* ----------------------------------------------------------------------------
 * Blondor - Precio de una visita con varios servicios (vista previa en el navegador)
 *
 * Espejo de application/libraries/Visit_pricing.php. El servidor vuelve a calcular todo al apartar la hora: esto
 * solo muestra el desglose mientras la clienta elige.
 *
 *   - Primarios (color y mechas, alisados, botox) y secundarios (cortes y masajes); el resto no entra en la regla.
 *   - Los secundarios llevan 10% dcto. (sobre su suma) si la visita tiene un primario o dos o más secundarios.
 *   - Con una promoción en la visita no hay descuento. Un solo corte por visita.
 *   - El descuento se redondea a $10 a favor de la clienta y se reparte entre las líneas de los secundarios.
 * ---------------------------------------------------------------------------- */

window.App = window.App || {};
App.Utils = App.Utils || {};

App.Utils.VisitPricing = (function () {
    const MAX_SERVICES = 5;
    const ROUND_STEP = 10;

    /**
     * The discount of a price, rounded up to $10 (in favour of the client) and never more than the price.
     */
    function discount(price, percent) {
        if (!(price > 0) || !(percent > 0)) {
            return 0;
        }

        const raw = Math.round(price * percent) / 100;
        const rounded = Math.ceil(raw / ROUND_STEP - 1e-9) * ROUND_STEP;

        return Math.min(price, rounded);
    }

    /**
     * The type of a service in a visit: primary, cut, massage, none, or promo.
     */
    function role(item) {
        if (item.is_promo) {
            return 'promo';
        }

        return ['primary', 'cut', 'massage'].includes(item.visit_role) ? item.visit_role : 'none';
    }

    function isSecondary(value) {
        return value === 'cut' || value === 'massage';
    }

    /**
     * One discount on the sum, spread over the prices in proportion (the last one takes the rest).
     */
    function spread(prices, percent) {
        const base = prices.reduce((total, price) => total + price, 0);
        const total = discount(base, percent);
        let given = 0;

        return prices.map((price, index) => {
            const amount = index === prices.length - 1
                ? total - given
                : Math.round((total * price) / base / ROUND_STEP) * ROUND_STEP;
            const safe = Math.max(0, Math.min(price, amount || 0));

            given += safe;

            return safe;
        });
    }

    /**
     * @param {Array} items [{id, name, price, duration, price_type, is_promo, visit_role, hair_length, has_variants,
     *                       client_duration}]
     * @param {Number} percent
     *
     * @return {Object} {lines, count, discounted, percent, list_total, discount_total, total, price_exact, duration,
     *                   client_duration, label}
     */
    function quote(items, percent) {
        percent = Math.max(0, Math.min(100, Number(percent) || 0));

        const roles = items.map(role);
        const secondary = roles.map((value, index) => (isSecondary(value) ? index : -1)).filter((index) => index >= 0);
        const discounted =
            items.length >= 2 &&
            percent > 0 &&
            !roles.includes('promo') &&
            secondary.length > 0 &&
            (roles.includes('primary') || secondary.length >= 2);
        const amounts = {};

        if (discounted) {
            spread(secondary.map((index) => Math.round(Number(items[index].price) || 0)), percent).forEach((amount, at) => {
                amounts[secondary[at]] = amount;
            });
        }

        let clientDurationUsed = false;

        const lines = items.map((item, index) => {
            const list = Math.round(Number(item.price) || 0);
            const duration = Number(item.duration) || 0;
            const linePercent = index in amounts ? percent : 0;
            const amount = amounts[index] || 0;
            const clientDuration = Number(item.client_duration) || 0;

            if (clientDuration > 0) {
                clientDurationUsed = true;
            }

            return {
                id_services: Number(item.id),
                position: index + 1,
                service_name: String(item.name || ''),
                hair_length: item.hair_length || null,
                duration,
                client_duration: Math.max(duration, clientDuration),
                is_promo: Boolean(item.is_promo),
                visit_role: roles[index],
                price_exact: Boolean(item.has_variants) || (item.price_type || 'fixed') === 'fixed',
                list_price: list,
                discount_percent: linePercent,
                discount_amount: amount,
                price: list - amount,
            };
        });

        const sum = (key) => lines.reduce((total, line) => total + line[key], 0);

        return {
            lines,
            count: lines.length,
            discounted,
            percent,
            list_total: sum('list_price'),
            discount_total: sum('discount_amount'),
            total: sum('price'),
            price_exact: lines.every((line) => line.price_exact),
            duration: sum('duration'),
            client_duration: clientDurationUsed ? sum('client_duration') : null,
            label: lines.map((line) => line.service_name).join(' + '),
        };
    }

    /**
     * Whether a service can join the visit: one cut per visit (a visit is one person).
     */
    function canJoin(items, item) {
        return !(role(item) === 'cut' && items.some((entry) => role(entry) === 'cut'));
    }

    return {MAX_SERVICES, discount, quote, role, isSecondary, canJoin};
})();
