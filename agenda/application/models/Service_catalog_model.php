<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Servicios y precios
 * ---------------------------------------------------------------------------- */

/**
 * Service catalog model.
 *
 * The service list with its usage (to order and clean the catalog) and the quick edits of the mobile price page:
 * price, price type, prices by hair length, duration, category and hidden services. Every price change is logged and
 * also applies to the upcoming appointments of that service; past appointments keep the price they had.
 *
 * @package Models
 */
class Service_catalog_model extends EA_Model
{
    public function __construct()
    {
        parent::__construct();

        $this->load->model('service_variants_model');
        $this->load->library('visit_services');
    }

    const PRICE_TYPES = ['fixed', 'from'];

    /**
     * Months that count as "recent use".
     */
    const RECENT_MONTHS = 6;

    /**
     * Every service (hidden ones too) with its usage and how many providers offer it.
     */
    public function get_catalog(): array
    {
        $now = date('Y-m-d H:i:s');
        $recent = date('Y-m-d H:i:s', strtotime('-' . self::RECENT_MONTHS . ' months'));

        $usage = [];

        $rows = $this->db
            ->select(
                'id_services,
                SUM(start_datetime < ' . $this->db->escape($now) . ') AS done,
                SUM(start_datetime >= ' . $this->db->escape($recent) . ' AND start_datetime < ' . $this->db->escape($now) . ') AS recent,
                SUM(start_datetime >= ' . $this->db->escape($now) . ') AS upcoming,
                MAX(CASE WHEN start_datetime < ' . $this->db->escape($now) . ' THEN start_datetime END) AS last_used',
                false,
            )
            ->from('appointments')
            ->where('is_unavailability', false)
            ->where('IFNULL(status, "") != "Cancelado"', null, false)
            ->where('id_services IS NOT NULL', null, false)
            ->group_by('id_services')
            ->get()
            ->result_array();

        foreach ($rows as $row) {
            $usage[(int) $row['id_services']] = $row;
        }

        $providers = [];

        foreach ($this->db->select('id_services, COUNT(*) AS total')->group_by('id_services')->get('services_providers')->result_array() as $row) {
            $providers[(int) $row['id_services']] = (int) $row['total'];
        }

        $services = $this->db->order_by('name ASC')->get('services')->result_array();
        $variants = $this->service_variants_model->by_service();

        return array_map(function ($service) use ($usage, $providers, $variants) {
            $id = (int) $service['id'];
            $use = $usage[$id] ?? [];

            return $this->card($service, $variants[$id] ?? []) + [
                'uses' => (int) ($use['done'] ?? 0),
                'recent_uses' => (int) ($use['recent'] ?? 0),
                'upcoming' => (int) ($use['upcoming'] ?? 0),
                'last_used' => $use['last_used'] ?? null,
                'providers' => $providers[$id] ?? 0,
            ];
        }, $services);
    }

    /**
     * Apply several quick edits in one transaction. Each change has the service id and only the fields to change.
     *
     * @return array The saved services, with their previous values (what "Deshacer" sends back).
     */
    public function save_changes(array $changes, int $author_id): array
    {
        $category_ids = array_map('intval', array_column($this->db->select('id')->get('service_categories')->result_array(), 'id'));
        $now = date('Y-m-d H:i:s');
        $saved = [];

        $this->db->trans_start();

        // A rejected change undoes the whole batch and leaves no transaction open.
        try {
            foreach ($changes as $change) {
                $service = $this->db->get_where('services', ['id' => (int) ($change['id'] ?? 0)])->row_array();

                if (!$service) {
                    throw new InvalidArgumentException('El servicio no existe: ' . ($change['id'] ?? ''));
                }

                $update = [];
                $previous_variants = $this->service_variants_model->of_service((int) $service['id']);
                $variant_changes = [];

                // Blondor: a promotion has a single price, never one per hair length. Checked before anything is written.
                $promo_after = array_key_exists('is_promo', $change)
                    ? filter_var($change['is_promo'], FILTER_VALIDATE_BOOLEAN)
                    : !empty($service['is_promo']);
                $variants_after = array_key_exists('variants', $change)
                    ? count(is_array($change['variants']) ? $change['variants'] : [])
                    : count($previous_variants);

                if ($promo_after && $variants_after) {
                    throw new InvalidArgumentException('Una promoción tiene un solo precio: quita los diferentes largos.');
                }

                if ($promo_after) {
                    $change['price_type'] = 'fixed';
                }

                if (array_key_exists('variants', $change)) {
                    $variants = is_array($change['variants']) ? $change['variants'] : [];
                    $variant_changes = $this->service_variants_model->replace((int) $service['id'], $variants);

                    // El precio del servicio queda en el del largo más corto, para lo que aún no conoce los largos.
                    if ($variants) {
                        $first = $this->service_variants_model->of_service((int) $service['id'])[0];
                        $change['price'] = $first['price'];
                        $change['price_type'] = 'from';
                    }
                }

                if (array_key_exists('price', $change)) {
                    $price = $this->valid_price($change['price']);

                    if ($price !== (float) $service['price']) {
                        $update['price'] = $price;
                    }
                }

                if (array_key_exists('price_type', $change)) {
                    if (!in_array($change['price_type'], self::PRICE_TYPES, true)) {
                        throw new InvalidArgumentException('Tipo de precio no válido.');
                    }

                    $update['price_type'] = $change['price_type'];
                }

                if (array_key_exists('duration', $change)) {
                    $duration = (int) $change['duration'];

                    if ($duration < EVENT_MINIMUM_DURATION || $duration > 600) {
                        throw new InvalidArgumentException('La duración debe estar entre ' . EVENT_MINIMUM_DURATION . ' y 600 minutos.');
                    }

                    $update['duration'] = $duration;
                }

                if (array_key_exists('category_id', $change)) {
                    $category_id = $change['category_id'] ? (int) $change['category_id'] : null;

                    if ($category_id && !in_array($category_id, $category_ids, true)) {
                        throw new InvalidArgumentException('La categoría no existe.');
                    }

                    $update['id_service_categories'] = $category_id;
                }

                if (array_key_exists('is_archived', $change)) {
                    $update['is_archived'] = filter_var($change['is_archived'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
                }

                if (array_key_exists('is_promo', $change)) {
                    $update['is_promo'] = filter_var($change['is_promo'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
                }

                // Blondor: el tipo en una visita de varios servicios (decide el 10% dcto., ver Visit_pricing).
                if (array_key_exists('visit_role', $change)) {
                    if (!in_array($change['visit_role'], ['primary', 'cut', 'massage', 'none'], true)) {
                        throw new InvalidArgumentException('Tipo en visitas no válido.');
                    }

                    $update['visit_role'] = $change['visit_role'];
                }

                if (array_key_exists('promo_weekdays', $change)) {
                    $update['promo_weekdays'] = $this->valid_weekdays($change['promo_weekdays']);
                }

                if (array_key_exists('promo_daily_quota', $change)) {
                    $update['promo_daily_quota'] = $this->valid_quota($change['promo_daily_quota']);
                }

                if (array_key_exists('promo_regular_service_id', $change)) {
                    $update['promo_regular_service_id'] = $this->valid_regular_service(
                        $change['promo_regular_service_id'],
                        (int) $service['id'],
                    );
                }

                if (array_key_exists('latest_start_time', $change)) {
                    $update['latest_start_time'] = $this->valid_latest_start_time($change['latest_start_time']);
                }

                if (array_key_exists('client_duration', $change)) {
                    $update['client_duration'] = $this->valid_client_duration(
                        $change['client_duration'],
                        (int) ($update['duration'] ?? $service['duration']),
                    );
                }

                if ($update) {
                    $update['update_datetime'] = $now;
                    $this->db->update('services', $update, ['id' => $service['id']]);
                }

                if (isset($update['price'])) {
                    $this->db->insert('service_price_log', [
                        'id_services' => $service['id'],
                        'old_price' => $service['price'],
                        'new_price' => $update['price'],
                        'id_users_author' => $author_id,
                        'create_datetime' => $now,
                    ]);

                    // Las citas que vienen se cobran al precio nuevo; las pasadas conservan el suyo.
                    // Blondor: una cita pagada conserva el precio con el que se pagó.
                    $this->db
                        ->where('id_services', $service['id'])
                        ->where('is_unavailability', false)
                        ->where('start_datetime >=', $now)
                        ->where('hair_length IS NULL', null, false)
                        ->where($this->unpaid_where(), null, false)
                        ->where($this->single_service_where(), null, false)
                        ->update('appointments', ['price' => $update['price'] > 0 ? $update['price'] : null]);
                }

                foreach ($variant_changes as $variant_change) {
                    $this->db->insert('service_price_log', [
                        'id_services' => $service['id'],
                        'hair_length' => $variant_change['hair_length'],
                        'old_price' => $variant_change['old_price'],
                        'new_price' => $variant_change['new_price'],
                        'id_users_author' => $author_id,
                        'create_datetime' => $now,
                    ]);

                    $this->db
                        ->where('id_services', $service['id'])
                        ->where('hair_length', $variant_change['hair_length'])
                        ->where('is_unavailability', false)
                        ->where('start_datetime >=', $now)
                        ->where($this->unpaid_where(), null, false)
                        ->where($this->single_service_where(), null, false)
                        ->update('appointments', ['price' => $variant_change['new_price']]);
                }

                // Blondor: las visitas de varios servicios que incluyen este se recalculan enteras (con su 10%).
                if (isset($update['price']) || $variant_changes || isset($update['visit_role']) || isset($update['is_promo'])) {
                    $this->visit_services->reprice_service((int) $service['id'], $now);
                }

                $saved[] = [
                    'service' => $this->card(
                        $this->db->get_where('services', ['id' => $service['id']])->row_array(),
                        $this->service_variants_model->of_service((int) $service['id']),
                    ),
                    'previous' => $this->card($service, $previous_variants),
                ];
            }
        } catch (Throwable $e) {
            $this->db->trans_rollback();

            throw $e;
        }

        $this->db->trans_complete();

        if (!$this->db->trans_status()) {
            throw new RuntimeException('No se pudieron guardar los cambios.');
        }

        return $saved;
    }

    /**
     * Blondor: las citas de un solo servicio (una visita de varios tiene su precio en sus líneas).
     */
    private function single_service_where(): string
    {
        if (!$this->db->table_exists('appointment_services')) {
            return '1 = 1';
        }

        return 'NOT EXISTS (SELECT 1 FROM ' . $this->db->dbprefix('appointment_services') . ' l WHERE l.id_appointments = '
            . $this->db->dbprefix('appointments') . '.id)';
    }

    /**
     * Blondor: las citas con pago no se revaloran. El precio pagado es parte del histórico financiero.
     *
     * @return string The condition that selects the appointments without money on them.
     */
    private function unpaid_where(): string
    {
        if (!$this->db->field_exists('payment_status', 'appointments')) {
            return '1 = 1';
        }

        return 'IFNULL(payment_status, "") NOT IN ("deposit_paid", "paid", "attention") AND IFNULL(paid_amount, 0) = 0';
    }

    private function valid_price($value): float
    {
        $price = is_numeric($value) ? round((float) $value) : null;

        if ($price === null || $price < 0 || $price > 10000000) {
            throw new InvalidArgumentException('Precio no válido.');
        }

        return $price;
    }

    /**
     * Promo weekdays (ISO, 1 = lunes) as "1,2,3", or null for every day.
     */
    private function valid_weekdays($value): ?string
    {
        $days = is_array($value) ? $value : explode(',', (string) $value);
        $valid = [];

        foreach ($days as $day) {
            if ($day === '' || $day === null) {
                continue;
            }

            if (!is_numeric($day) || (int) $day < 1 || (int) $day > 7) {
                throw new InvalidArgumentException('Día de promoción no válido.');
            }

            $valid[(int) $day] = (int) $day;
        }

        ksort($valid);

        return $valid ? implode(',', $valid) : null;
    }

    /**
     * Appointments per day of a promo (1 - 50), or null for no limit.
     */
    private function valid_quota($value): ?int
    {
        if ($value === '' || $value === null || $value === false) {
            return null;
        }

        if (!is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > 50) {
            throw new InvalidArgumentException('Los cupos por día deben ser entre 1 y 50.');
        }

        return (int) $value;
    }

    /**
     * The latest start time for online bookings ("HH:MM:00"), or null for no limit.
     */
    private function valid_latest_start_time($value): ?string
    {
        if ($value === '' || $value === null || $value === false) {
            return null;
        }

        if (!is_string($value) || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value)) {
            throw new InvalidArgumentException('La última hora para agendar online no es válida.');
        }

        return $value . ':00';
    }

    /**
     * The minutes the client really spends at the salon (shown to her), or null when it is the same as the duration
     * that blocks the agenda.
     */
    private function valid_client_duration($value, int $duration): ?int
    {
        if ($value === '' || $value === null || $value === false || $value === '0' || $value === 0) {
            return null;
        }

        if (!is_numeric($value) || (int) $value != $value || (int) $value > 720) {
            throw new InvalidArgumentException('La duración real para la clienta no es válida (máximo 720 minutos).');
        }

        if ((int) $value < $duration) {
            throw new InvalidArgumentException('La duración real para la clienta no puede ser menor que la duración en la agenda.');
        }

        return (int) $value === $duration ? null : (int) $value;
    }

    /**
     * The regular service a promo discounts (its price is shown struck through), or null for none.
     */
    private function valid_regular_service($value, int $promo_id): ?int
    {
        if ($value === '' || $value === null || $value === false || $value === '0' || $value === 0) {
            return null;
        }

        if (!is_numeric($value) || (int) $value != $value || (int) $value === $promo_id) {
            throw new InvalidArgumentException('Servicio de precio normal no válido.');
        }

        if (!$this->db->get_where('services', ['id' => (int) $value])->num_rows()) {
            throw new InvalidArgumentException('El servicio de precio normal no existe.');
        }

        return (int) $value;
    }

    private function card(array $service, array $variants = []): array
    {
        return [
            'id' => (int) $service['id'],
            'name' => trim($service['name']),
            'price' => (float) $service['price'],
            'price_type' => $service['price_type'] ?? 'fixed',
            'duration' => (int) $service['duration'],
            'client_duration' => !empty($service['client_duration']) ? (int) $service['client_duration'] : null,
            'category_id' => $service['id_service_categories'] ? (int) $service['id_service_categories'] : null,
            'is_archived' => (bool) ($service['is_archived'] ?? false),
            'is_promo' => (bool) ($service['is_promo'] ?? false),
            'visit_role' => $service['visit_role'] ?? 'none',
            'promo_weekdays' => array_values(
                array_map('intval', array_filter(explode(',', (string) ($service['promo_weekdays'] ?? '')), 'strlen')),
            ),
            'promo_daily_quota' => !empty($service['promo_daily_quota']) ? (int) $service['promo_daily_quota'] : null,
            'promo_regular_service_id' => !empty($service['promo_regular_service_id'])
                ? (int) $service['promo_regular_service_id']
                : null,
            'latest_start_time' => !empty($service['latest_start_time'])
                ? substr($service['latest_start_time'], 0, 5)
                : null,
            'variants' => array_map(
                fn($variant) => [
                    'hair_length' => $variant['hair_length'],
                    'price' => $variant['price'],
                    'duration' => $variant['duration'],
                ],
                $variants,
            ),
        ];
    }
}
