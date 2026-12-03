/* ----------------------------------------------------------------------------
 * Blondor - Precio de una visita con varios servicios (vista previa en el navegador)
 *
 * Espejo de application/libraries/Visit_pricing.php. El servidor vuelve a calcular todo al apartar la hora: esto
 * solo muestra el desglose mientras la clienta elige.
 *
 *   - Con dos o más servicios, cada servicio que NO es promoción tiene un descuento (10%).
 *   - Las promociones conservan su precio, pero cuentan para llegar a dos servicios.
 *   - El descuento se redondea a $10 a favor de la clienta y nunca supera el precio.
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
     * @param {Array} items [{id, name, price, duration, price_type, is_promo, hair_length, has_variants, client_duration}]
     * @param {Number} percent
     *
     * @return {Object} {lines, count, discounted, percent, list_total, discount_total, total, price_exact, duration,
     *                   client_duration, label}
     */
    function quote(items, percent) {
        percent = Math.max(0, Math.min(100, Number(percent) || 0));

        const discounted = items.length >= 2 && percent > 0;
        let clientDurationUsed = false;

        const lines = items.map((item, index) => {
            const list = Math.round(Number(item.price) || 0);
            const duration = Number(item.duration) || 0;
            const linePercent = discounted && !item.is_promo ? percent : 0;
            const amount = linePercent > 0 ? discount(list, linePercent) : 0;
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

    return {MAX_SERVICES, discount, quote};
})();
