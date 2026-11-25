<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Cierres de la agenda online
 * ---------------------------------------------------------------------------- */

/**
 * Online closures model.
 *
 * Ranges of days in which the online booking offers no hours. A closure without an end date lasts until the team
 * opens the agenda again; while it is running the booking page shows the closed message instead of the services.
 * The staff agenda ignores the closures and the appointments already booked are kept.
 *
 * @package Models
 */
class Online_closures_model extends EA_Model
{
    /** Closures of this request, read once (the availability asks day by day). */
    private ?array $cache = null;

    /**
     * Closures that are running or still to come, ordered by start.
     *
     * @return array [{id, start_date, end_date|null}]
     */
    public function upcoming(): array
    {
        if ($this->cache === null) {
            $this->cache = $this->db->table_exists('online_closures')
                ? $this->db
                    ->select('id, start_date, end_date')
                    ->group_start()
                    ->where('end_date IS NULL', null, false)
                    ->or_where('end_date >=', date('Y-m-d'))
                    ->group_end()
                    ->order_by('start_date', 'ASC')
                    ->get('online_closures')
                    ->result_array()
                : [];

            $this->cache = array_map(
                fn($row) => [
                    'id' => (int) $row['id'],
                    'start_date' => $row['start_date'],
                    'end_date' => $row['end_date'] ?: null,
                ],
                $this->cache,
            );
        }

        return $this->cache;
    }

    /**
     * Whether the online booking offers no hours on a date (Y-m-d).
     */
    public function is_closed(string $date): bool
    {
        foreach ($this->upcoming() as $closure) {
            if ($closure['start_date'] <= $date && ($closure['end_date'] === null || $closure['end_date'] >= $date)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the online booking is closed today until the team opens it again (the page shows the closed message).
     */
    public function is_closed_until_reopened(): bool
    {
        $today = date('Y-m-d');

        foreach ($this->upcoming() as $closure) {
            if ($closure['end_date'] === null && $closure['start_date'] <= $today) {
                return true;
            }
        }

        return false;
    }

    /**
     * Close the online booking from a date to another (inclusive) or, without end date, until it is opened again.
     *
     * @return int The closure id.
     *
     * @throws InvalidArgumentException
     */
    public function close(string $start_date, ?string $end_date, ?int $author_id = null): int
    {
        $start_date = $this->valid_date($start_date, 'Elige desde qué día se cierra.');
        $end_date = $end_date === null || $end_date === '' ? null : $this->valid_date($end_date, 'La fecha de término no es válida.');

        if ($start_date < date('Y-m-d')) {
            throw new InvalidArgumentException('El cierre no puede empezar en un día que ya pasó.');
        }

        if ($end_date !== null && $end_date < $start_date) {
            throw new InvalidArgumentException('La fecha de término debe ser igual o posterior a la de inicio.');
        }

        $this->db->insert('online_closures', [
            'start_date' => $start_date,
            'end_date' => $end_date,
            'id_users_author' => $author_id,
            'create_datetime' => date('Y-m-d H:i:s'),
        ]);

        $this->cache = null;

        return (int) $this->db->insert_id();
    }

    /**
     * Open the online booking again: the closure stops applying.
     */
    public function reopen(int $closure_id): void
    {
        $this->db->delete('online_closures', ['id' => $closure_id]);

        $this->cache = null;
    }

    /**
     * Appointments already booked in a range (they are kept: the team decides what to do with them).
     */
    public function appointments_between(string $start_date, ?string $end_date): int
    {
        $this->db
            ->from('appointments')
            ->where('is_unavailability', false)
            ->where('IFNULL(status, "") != "Cancelado"', null, false)
            ->where('start_datetime >=', $start_date . ' 00:00:00');

        if ($end_date !== null) {
            $this->db->where('start_datetime <=', $end_date . ' 23:59:59');
        }

        return $this->db->count_all_results();
    }

    private function valid_date($value, string $message): string
    {
        $value = (string) $value;
        $date = DateTime::createFromFormat('!Y-m-d', $value);

        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }
}
