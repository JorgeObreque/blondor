<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Servicios de una visita (lo que une la regla de precio con la base de datos)
 *
 * - resolve(): valida los servicios elegidos y los precia con Visit_pricing (el largo del pelo es uno por visita).
 * - availability_service(): el "servicio" que se le pasa a la disponibilidad: el principal con la duración de toda la
 *   visita, la hora límite más estricta y los ids de todos sus servicios (para las reglas de promoción).
 * - lines_of() / lines_for() / lines_of_hold(): las líneas de una cita o reserva; una de un solo servicio no guarda
 *   líneas y aquí se sintetiza la suya, para que todos lean una lista.
 * - display_service(): el servicio principal con el nombre de toda la visita ("Corte + Botox"), para correos,
 *   calendario, recordatorios y la API.
 * ---------------------------------------------------------------------------- */

/**
 * Visit services library.
 *
 * @package Libraries
 */
class Visit_services
{
    /**
     * @var EA_Controller|CI_Controller
     */
    protected EA_Controller|CI_Controller $CI;

    public function __construct()
    {
        $this->CI = &get_instance();

        $this->CI->load->model('appointment_services_model');
        $this->CI->load->model('providers_model');
        $this->CI->load->model('service_variants_model');
        $this->CI->load->model('services_model');

        $this->CI->load->library('visit_pricing');
    }

    /**
     * The discount percent of the rule (0 = off).
     */
    public function percent(): float
    {
        return max(0.0, min(100.0, (float) setting('multi_service_discount_percent', 0)));
    }

    /**
     * Whether the online booking can have more than one service.
     */
    public function online_enabled(): bool
    {
        return filter_var(setting('multi_service_online', '0'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The service ids of a request: the ordered list "services" (array or "62,25"), or the single "id_services".
     *
     * @return int[]
     */
    public function requested_ids(array $appointment): array
    {
        $services = $appointment['services'] ?? null;

        if (is_string($services)) {
            $services = explode(',', $services);
        }

        $ids = is_array($services)
            ? array_values(array_filter(array_map('intval', $services), fn($id) => $id > 0))
            : [];

        $main = (int) ($appointment['id_services'] ?? 0);

        if (!$ids) {
            return $main > 0 ? [$main] : [];
        }

        if ($main > 0 && $ids[0] !== $main) {
            throw new InvalidArgumentException('Los servicios de la reserva no coinciden. Vuelve a elegirlos.');
        }

        return $ids;
    }

    /**
     * Validate and price the services of a visit.
     *
     * @param int[] $service_ids In the order the client chose them (the first one is the main service).
     * @param string|null $hair_length The length of the client (one per visit; required when a service has variants).
     * @param bool $public Online booking: private or archived services, and services without price or duration, are
     *                     refused.
     *
     * @return array The quote of Visit_pricing plus {services: rows as booked, hair_length: of the visit or null}.
     *
     * @throws InvalidArgumentException
     */
    public function resolve(array $service_ids, ?string $hair_length, bool $public): array
    {
        $service_ids = array_values(array_map('intval', $service_ids));

        if (!$service_ids || in_array(0, $service_ids, true)) {
            throw new InvalidArgumentException('Elige un servicio.');
        }

        $hair_length = trim((string) $hair_length) ?: null;

        $variants = $this->CI->service_variants_model->by_service($service_ids);

        $rows = [];
        $visit_length = null;

        foreach ($service_ids as $service_id) {
            try {
                $service = $this->CI->services_model->find($service_id);
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException('Uno de los servicios ya no existe. Vuelve a elegirlos.');
            }

            if ($public && !empty($service['is_private'])) {
                throw new InvalidArgumentException('Ese servicio no se puede reservar en línea.');
            }

            if ($public && !empty($service['is_archived'])) {
                throw new InvalidArgumentException('Ese servicio ya no está disponible.');
            }

            $has_variants = !empty($variants[$service_id]);

            // Con variantes, el largo decide el precio y la duración (el navegador no los manda).
            $booked = $this->CI->service_variants_model->apply($service, $has_variants ? $hair_length : null);

            if ($has_variants) {
                $visit_length = $booked['hair_length'];
            }

            $booked['has_variants'] = $has_variants;

            if ($public && (float) ($booked['price'] ?? 0) <= 0) {
                throw new InvalidArgumentException('Este servicio no tiene precio. Escríbenos y lo arreglamos.');
            }

            if ((int) ($booked['duration'] ?? 0) <= 0) {
                throw new InvalidArgumentException('Este servicio no tiene duración. Escríbenos y lo arreglamos.');
            }

            $rows[] = $booked;
        }

        $quote = $this->CI->visit_pricing->quote($rows, $this->percent());

        $quote['services'] = $rows;
        $quote['hair_length'] = $visit_length;

        return $quote;
    }

    /**
     * The service the availability checks: for one service, the service as booked (exactly as before); for a visit,
     * the main service with the duration of the whole visit, the strictest latest start time and the ids of all its
     * services, so the promotion rules of every one of them apply.
     */
    public function availability_service(array $quote): array
    {
        $rows = $quote['services'];

        $service = $rows[0];

        unset($service['has_variants']);

        if (count($rows) === 1) {
            return $service;
        }

        $service['duration'] = (int) $quote['duration'];
        $service['client_duration'] = $quote['client_duration'];
        // A visit takes the professional for all its time: it never shares the hour with another client.
        $service['attendants_number'] = 1;
        $service['availabilities_type'] = AVAILABILITIES_TYPE_FLEXIBLE;
        $service['latest_start_time'] = $this->latest_start_time($rows);
        $service['visit_services'] = array_map(fn($row) => (int) $row['id'], $rows);

        return $service;
    }

    /**
     * The latest start of a visit: every service with a latest start time limits the visit by that time minus the
     * minutes of the services done before it.
     */
    protected function latest_start_time(array $rows): ?string
    {
        $latest = null;
        $offset = 0;

        foreach ($rows as $row) {
            $value = (string) ($row['latest_start_time'] ?? '');

            if (preg_match('/^(\d{2}):(\d{2})/', $value, $match)) {
                $minutes = (int) $match[1] * 60 + (int) $match[2] - $offset;

                $latest = $latest === null ? $minutes : min($latest, $minutes);
            }

            $offset += (int) $row['duration'];
        }

        if ($latest === null) {
            return null;
        }

        $latest = max(0, $latest);

        return sprintf('%02d:%02d:00', intdiv($latest, 60), $latest % 60);
    }

    /**
     * The providers that do every service of the visit (sorted).
     *
     * @return int[]
     */
    public function providers_for(array $service_ids, bool $public = true): array
    {
        $service_ids = array_map('intval', $service_ids);

        $ids = [];

        foreach ($this->CI->providers_model->get_available_providers($public) as $provider) {
            $services = array_map('intval', $provider['services'] ?? []);

            if (!array_diff($service_ids, $services)) {
                $ids[] = (int) $provider['id'];
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * The lines of an appointment: the stored ones, or the single line of a one service appointment.
     */
    public function lines_of(array $appointment): array
    {
        if (empty($appointment['id'])) {
            return [];
        }

        return $this->lines_for([$appointment])[(int) $appointment['id']] ?? [];
    }

    /**
     * The lines of several appointments (one query), keyed by appointment id.
     */
    public function lines_for(array $appointments): array
    {
        $stored = $this->CI->appointment_services_model->by_appointment(array_column($appointments, 'id'));

        $lines = [];

        foreach ($appointments as $appointment) {
            $id = (int) ($appointment['id'] ?? 0);

            if (!$id || !empty($appointment['is_unavailability'])) {
                continue;
            }

            $lines[$id] = $stored[$id] ?? [$this->single_line($appointment)];
        }

        return $lines;
    }

    /**
     * The lines of a hold: the snapshot of a visit, or the single line of a one service booking.
     */
    public function lines_of_hold(array $hold): array
    {
        $snapshot = json_decode((string) ($hold['services_snapshot'] ?? ''), true);

        if (is_array($snapshot) && $snapshot) {
            return $snapshot;
        }

        $price = $hold['total_amount'] !== null ? (int) round((float) $hold['total_amount']) : null;

        return [
            [
                'id_services' => (int) $hold['id_services'],
                'position' => 1,
                'service_name' => (string) $hold['service_name'],
                'hair_length' => $hold['hair_length'] ?? null,
                'duration' => (int) $hold['duration'],
                'client_duration' => (int) $hold['duration'],
                'is_promo' => false,
                'price_exact' => (bool) $hold['price_exact'],
                'list_price' => $price,
                'discount_percent' => 0.0,
                'discount_amount' => 0,
                'price' => $price,
            ],
        ];
    }

    /**
     * The ids of the services of a hold (in order).
     *
     * @return int[]
     */
    public function hold_service_ids(array $hold): array
    {
        return array_map(fn($line) => (int) $line['id_services'], $this->lines_of_hold($hold));
    }

    /**
     * The service to check the slot of a hold again (when the payment comes back).
     */
    public function hold_availability_service(array $hold): array
    {
        $lines = $this->lines_of_hold($hold);

        $service = ['id' => (int) $hold['id_services'], 'duration' => (int) $hold['duration']];

        if (count($lines) < 2) {
            return $service;
        }

        $rows = [];

        foreach ($lines as $line) {
            $row = $this->CI->services_model->find((int) $line['id_services']);
            $row['duration'] = (int) $line['duration'];
            $rows[] = $row;
        }

        return array_merge(
            $this->availability_service(['services' => $rows, 'duration' => (int) $hold['duration'], 'client_duration' => null]),
            $service,
        );
    }

    /**
     * The main service of an appointment, named after the whole visit ("Corte mujer + Botox capilar"), with the
     * client duration of the visit. A one service appointment gets its service as it is.
     */
    public function display_service(array $appointment): array
    {
        $service = $this->CI->services_model->find((int) $appointment['id_services']);

        $stored = !empty($appointment['id'])
            ? $this->CI->appointment_services_model->of_appointment((int) $appointment['id'])
            : [];

        if (count($stored) < 2) {
            return $service;
        }

        $service['name'] = $this->label($stored);
        $service['visit_lines'] = $stored;

        $client_duration = array_sum(array_map(
            fn($line) => max((int) $line['duration'], $this->client_duration_of((int) $line['id_services'])),
            $stored,
        ));

        $service['client_duration'] = $client_duration > array_sum(array_column($stored, 'duration'))
            ? $client_duration
            : null;

        // The client sees "Más de 3 horas": the longest service of the visit (the services may overlap at the salon).
        $service['visit_longest'] = max(array_map(
            fn($line) => max((int) $line['duration'], $this->client_duration_of((int) $line['id_services'])),
            $stored,
        ));

        return $service;
    }

    /**
     * The service the team's agenda books. One service: the service with the duration and price of the hair length
     * (as always). Several ("services" = [62, 25] or "62,25", the main one first): the main service carrying the
     * duration of the whole visit, priced with the rule of Visit_pricing.
     *
     * @return array {service, ids, quote, hair_length}
     */
    public function staff_visit(int $service_id, $services, ?string $hair_length): array
    {
        $ids = $this->requested_ids(['id_services' => $service_id, 'services' => $services]);

        if (count($ids) < 2) {
            $service = $this->CI->service_variants_model->apply($this->CI->services_model->find($service_id), $hair_length);

            return [
                'service' => $service,
                'ids' => [(int) $service['id']],
                'quote' => null,
                'hair_length' => $service['hair_length'],
            ];
        }

        $quote = $this->resolve($ids, $hair_length, false);

        return [
            'service' => $this->availability_service($quote),
            'ids' => $ids,
            'quote' => $quote,
            'hair_length' => $quote['hair_length'],
        ];
    }

    /**
     * What a save of the team's agenda does to the services and the money of an appointment.
     *
     * - New or unpaid: a visit gets its lines and the price with the discount (current catalog prices); a visit that
     *   goes back to one service loses its lines and gets the price of that service.
     * - Paid and the services or the length change: what was paid stays, the total is the new one and the balance is
     *   total − paid. A total below what was paid is refused (that difference is handled by hand).
     * - Paid and nothing changes (only the time): everything stays.
     *
     * @return array [lines|null, money fields to merge, explicit paid change]
     */
    public function staff_changes(array $appointment, array $visit): array
    {
        $multi = count($visit['ids']) > 1;

        if (empty($appointment['id'])) {
            return $multi ? [$visit['quote']['lines'], ['price' => (float) $visit['quote']['total']], false] : [null, [], false];
        }

        $current_ids = array_map(
            fn($line) => (int) $line['id_services'],
            $this->lines_of($appointment),
        );
        $stored_multi = count($current_ids) > 1;

        $changed = $current_ids !== $visit['ids']
            || (($appointment['hair_length'] ?? null) ?: null) !== ($visit['hair_length'] ?: null);

        $this->CI->load->model('appointments_model');

        if (!$this->CI->appointments_model->is_paid($appointment)) {
            if ($multi) {
                return [$visit['quote']['lines'], ['price' => (float) $visit['quote']['total']], false];
            }

            if ($stored_multi) {
                // Back to one service: its own price (the catalog's, with the length).
                $price = (float) ($visit['service']['price'] ?? 0);

                return [[], ['price' => $price > 0 ? $price : null], false];
            }

            return [null, [], false];
        }

        if (!$changed) {
            return [null, [], false];
        }

        if (($appointment['payment_status'] ?? '') === 'attention') {
            throw new RuntimeException('Esta cita tiene un pago en revisión: espera a que se resuelva para cambiar sus servicios.');
        }

        $quote = $visit['quote'] ?? $this->resolve($visit['ids'], $visit['hair_length'], false);

        $money = $this->CI->visit_pricing->settle(
            $quote['price_exact'] ? (int) $quote['total'] : null,
            (float) ($appointment['paid_amount'] ?? 0),
        );

        $money['price'] = (float) $quote['total'] > 0 ? (float) $quote['total'] : null;

        return [$multi ? $quote['lines'] : [], $money, true];
    }

    /**
     * The visits still to come and without money on them that include a service, priced again with the catalog (after
     * a price change in /precios). A paid visit keeps the price it was paid with.
     *
     * @param int $service_id The service whose price changed.
     * @param string $from Only visits that start from this date time.
     *
     * @return int The visits priced again.
     */
    public function reprice_service(int $service_id, string $from): int
    {
        if (!$this->CI->appointment_services_model->ready()) {
            return 0;
        }

        $this->CI->load->model('appointments_model');

        $lines_table = $this->CI->db->dbprefix('appointment_services');

        $rows = $this->CI->db
            ->select('a.id, a.hair_length, a.payment_status, a.paid_amount')
            ->from('appointments a')
            ->where('a.is_unavailability', false)
            ->where('a.start_datetime >=', $from)
            ->where(
                'EXISTS (SELECT 1 FROM ' . $lines_table . ' l WHERE l.id_appointments = a.id AND l.id_services = ' .
                    (int) $service_id . ')',
                null,
                false,
            )
            ->get()
            ->result_array();

        $count = 0;

        foreach ($rows as $row) {
            if ($this->CI->appointments_model->is_paid($row)) {
                continue;
            }

            $ids = array_map(
                fn($line) => (int) $line['id_services'],
                $this->CI->appointment_services_model->of_appointment((int) $row['id']),
            );

            if (count($ids) < 2) {
                continue;
            }

            try {
                $quote = $this->resolve($ids, $row['hair_length'] ?: null, false);
            } catch (InvalidArgumentException $e) {
                // A service of the visit has no price for that length any more: the visit keeps its price.
                log_message('error', 'Visita ' . $row['id'] . ' sin recalcular: ' . $e->getMessage());

                continue;
            }

            $this->CI->appointment_services_model->replace((int) $row['id'], $quote['lines']);
            $this->CI->db->update('appointments', ['price' => $quote['total']], ['id' => (int) $row['id']]);

            $count++;
        }

        return $count;
    }

    /**
     * The services of a visit as plain text (Google Calendar event): one per line with its price, the discount and
     * the total. Empty for a one service appointment.
     */
    public function lines_text(array $lines): string
    {
        if (count($lines) < 2) {
            return '';
        }

        $money = fn($value) => '$' . number_format((float) $value, 0, ',', '.');

        $text = array_map(
            fn($line) => '• ' . $line['service_name'] . (!empty($line['is_promo']) ? ' (promoción)' : '') . ': ' .
                (!empty($line['discount_amount']) ? $money($line['list_price']) . ' → ' : '') .
                (empty($line['price_exact']) ? 'desde ' : '') . $money($line['price']),
            $lines,
        );

        $discount = array_sum(array_map(fn($line) => (int) ($line['discount_amount'] ?? 0), $lines));

        if ($discount > 0) {
            $text[] = 'Dcto. por ' . count($lines) . ' servicios: −' . $money($discount);
        }

        $text[] = 'Total: ' . $money(array_sum(array_map(fn($line) => (float) ($line['price'] ?? 0), $lines)));

        return implode("\n", $text);
    }

    /**
     * "Corte mujer + Botox capilar".
     */
    public function label(array $lines): string
    {
        return implode(' + ', array_column($lines, 'service_name'));
    }

    /**
     * The one line of an appointment that has no stored lines.
     */
    protected function single_line(array $appointment): array
    {
        $name = '';
        $is_promo = false;

        try {
            $service = $this->CI->services_model->find((int) $appointment['id_services']);
            $name = (string) $service['name'];
            $is_promo = !empty($service['is_promo']);
        } catch (InvalidArgumentException) {
            // Un servicio borrado: la línea queda sin nombre.
        }

        $price = $appointment['price'] ?? null;
        $price = $price !== null && $price !== '' ? (int) round((float) $price) : null;

        $duration = (int) round(
            (strtotime((string) $appointment['end_datetime']) - strtotime((string) $appointment['start_datetime'])) / 60,
        );

        return [
            'id_services' => (int) $appointment['id_services'],
            'position' => 1,
            'service_name' => $name,
            'hair_length' => $appointment['hair_length'] ?? null,
            'duration' => $duration,
            'client_duration' => $duration,
            'is_promo' => $is_promo,
            'price_exact' => true,
            'list_price' => $price,
            'discount_percent' => 0.0,
            'discount_amount' => 0,
            'price' => $price,
        ];
    }

    protected function client_duration_of(int $service_id): int
    {
        try {
            return (int) ($this->CI->services_model->find($service_id)['client_duration'] ?? 0);
        } catch (InvalidArgumentException) {
            return 0;
        }
    }
}
