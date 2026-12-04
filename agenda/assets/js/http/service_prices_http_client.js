/* ----------------------------------------------------------------------------
 * Blondor - Servicios y precios
 * ---------------------------------------------------------------------------- */

/**
 * Service prices HTTP client.
 *
 * This module implements the service prices related HTTP requests.
 */
App.Http.ServicePrices = (function () {
    /**
     * Save quick edits. Each change has the service id and only the fields to change.
     *
     * @param {Array} changes
     *
     * @return {Promise<Object>}
     */
    function save(changes) {
        // A form post drops empty arrays: "no lengths" travels as an empty string.
        changes = changes.map((change) => {
            change = Array.isArray(change.variants) && !change.variants.length ? {...change, variants: ''} : change;

            // Promo weekdays travel as "1,2,3" ("" = every day), so clearing them also reaches the server.
            return Array.isArray(change.promo_weekdays)
                ? {...change, promo_weekdays: change.promo_weekdays.join(',')}
                : change;
        });

        return post('service_prices/save', {changes});
    }

    /**
     * Blondor: the rule of the visits with several services.
     *
     * @param {Number} percent Discount of each service that is not a promotion (0 to 50).
     * @param {Boolean} online Whether clients can book several services online.
     *
     * @return {Promise<Object>}
     */
    function saveVisitSettings(percent, online) {
        return post('service_prices/save_visit_settings', {percent, online: online ? 1 : 0});
    }

    function post(path, data) {
        return new Promise((resolve, reject) => {
            $.ajax({
                url: App.Utils.Url.siteUrl(path),
                method: 'POST',
                data: {csrf_token: vars('csrf_token'), ...data},
                dataType: 'json',
                timeout: 20000,
                global: false,
            })
                .done(resolve)
                .fail((jqXHR, textStatus) => {
                    let message = 'No hay conexión con el servidor.';

                    if (textStatus === 'timeout') {
                        message = 'El servidor tardó demasiado en responder.';
                    } else if (jqXHR.responseJSON && jqXHR.responseJSON.message) {
                        message = jqXHR.responseJSON.message;
                    } else if (jqXHR.status === 403 || jqXHR.status === 401) {
                        message = 'La sesión expiró. Vuelve a iniciar sesión.';
                    } else if (jqXHR.status) {
                        message = 'Error del servidor (' + jqXHR.status + ').';
                    }

                    reject(new Error(message));
                });
        });
    }

    return {
        save,
        saveVisitSettings,
    };
})();
