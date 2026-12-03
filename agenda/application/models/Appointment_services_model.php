<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Servicios de una visita
 *
 * Las líneas de una cita con dos o más servicios. Una cita de un solo servicio no tiene líneas (se guarda como
 * siempre); Visit_services sintetiza su única línea cuando alguien la pide.
 * ---------------------------------------------------------------------------- */

/**
 * Appointment services model.
 *
 * @package Models
 */
class Appointment_services_model extends EA_Model
{
    private ?bool $ready = null;

    /**
     * Whether the table exists (the code can be pulled before the migration runs).
     */
    public function ready(): bool
    {
        if ($this->ready === null) {
            $this->ready = $this->db->table_exists('appointment_services');
        }

        return $this->ready;
    }

    /**
     * The stored lines of the given appointments, keyed by appointment id and ordered by position.
     *
     * @return array [appointment_id => [line, ...]]
     */
    public function by_appointment(array $appointment_ids): array
    {
        $appointment_ids = array_values(array_unique(array_filter(array_map('intval', $appointment_ids))));

        if (!$appointment_ids || !$this->ready()) {
            return [];
        }

        $rows = $this->db
            ->where_in('id_appointments', $appointment_ids)
            ->order_by('id_appointments')
            ->order_by('position')
            ->get('appointment_services')
            ->result_array();

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row['id_appointments']][] = $this->cast_line($row);
        }

        return $grouped;
    }

    /**
     * The stored lines of one appointment (empty for a single service appointment).
     */
    public function of_appointment(int $appointment_id): array
    {
        return $this->by_appointment([$appointment_id])[$appointment_id] ?? [];
    }

    /**
     * Replace the lines of an appointment. Fewer than two lines remove them: a single service appointment has none.
     *
     * @param array $lines Lines as Visit_pricing::quote() returns them.
     */
    public function replace(int $appointment_id, array $lines): void
    {
        if (!$this->ready()) {
            if (count($lines) >= 2) {
                throw new RuntimeException('Falta actualizar la base de datos de la agenda (php index.php console migrate).');
            }

            return;
        }

        $this->db->delete('appointment_services', ['id_appointments' => $appointment_id]);

        if (count($lines) < 2) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        foreach (array_values($lines) as $index => $line) {
            $this->db->insert('appointment_services', [
                'id_appointments' => $appointment_id,
                'position' => $index + 1,
                'id_services' => $line['id_services'] !== null ? (int) $line['id_services'] : null,
                'service_name' => mb_substr((string) $line['service_name'], 0, 255),
                'hair_length' => $line['hair_length'] ?: null,
                'duration' => (int) $line['duration'],
                'is_promo' => !empty($line['is_promo']) ? 1 : 0,
                'price_exact' => !empty($line['price_exact']) ? 1 : 0,
                'list_price' => $line['list_price'],
                'discount_percent' => (float) ($line['discount_percent'] ?? 0),
                'discount_amount' => (float) ($line['discount_amount'] ?? 0),
                'price' => $line['price'],
                'create_datetime' => $now,
                'update_datetime' => $now,
            ]);
        }
    }

    /**
     * Remove the lines of an appointment.
     */
    public function delete_of(int $appointment_id): void
    {
        if ($this->ready()) {
            $this->db->delete('appointment_services', ['id_appointments' => $appointment_id]);
        }
    }

    /**
     * Whether some appointment line uses the service (a service in use cannot be deleted).
     */
    public function uses_service(int $service_id): bool
    {
        return $this->ready() && $this->db->where('id_services', $service_id)->count_all_results('appointment_services') > 0;
    }

    /**
     * A line with the right types.
     */
    public function cast_line(array $row): array
    {
        return [
            'id_services' => $row['id_services'] !== null ? (int) $row['id_services'] : null,
            'position' => (int) $row['position'],
            'service_name' => (string) $row['service_name'],
            'hair_length' => $row['hair_length'] ?: null,
            'duration' => (int) $row['duration'],
            'client_duration' => isset($row['client_duration']) ? (int) $row['client_duration'] : (int) $row['duration'],
            'is_promo' => (bool) $row['is_promo'],
            'price_exact' => (bool) $row['price_exact'],
            'list_price' => $row['list_price'] !== null ? (int) round((float) $row['list_price']) : null,
            'discount_percent' => (float) $row['discount_percent'],
            'discount_amount' => (int) round((float) $row['discount_amount']),
            'price' => $row['price'] !== null ? (int) round((float) $row['price']) : null,
        ];
    }
}
