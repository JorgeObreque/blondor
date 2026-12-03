<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Visitas con varios servicios
 *
 * Una visita sigue siendo una cita, una reserva (hold) y un pago. Cuando la clienta se hace dos o más servicios, la
 * cita guarda sus líneas en appointment_services (servicio, duración, precio de lista, descuento y precio final) y la
 * reserva guarda la misma foto en booking_holds.services_snapshot (JSON), como customer_snapshot.
 *
 * Una cita de un solo servicio no tiene líneas: se guarda exactamente igual que antes.
 * ---------------------------------------------------------------------------- */

class Migration_Create_appointment_services extends EA_Migration
{
    /**
     * Upgrade method.
     */
    public function up()
    {
        if (!$this->db->table_exists('appointment_services')) {
            $this->dbforge->add_field([
                'id' => ['type' => 'INT', 'constraint' => 11, 'auto_increment' => true],
                'id_appointments' => ['type' => 'INT', 'constraint' => 11],
                'position' => ['type' => 'TINYINT', 'constraint' => 4],
                'id_services' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'service_name' => ['type' => 'VARCHAR', 'constraint' => 255],
                'hair_length' => ['type' => 'VARCHAR', 'constraint' => 8, 'null' => true],
                'duration' => ['type' => 'INT', 'constraint' => 11],
                'is_promo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'price_exact' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'list_price' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'null' => true],
                'discount_percent' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'default' => 0],
                'discount_amount' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'default' => 0],
                'price' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'null' => true],
                'create_datetime' => ['type' => 'DATETIME', 'null' => true],
                'update_datetime' => ['type' => 'DATETIME', 'null' => true],
            ]);

            $this->dbforge->add_key('id', true);
            $this->dbforge->create_table('appointment_services', true, ['engine' => 'InnoDB']);

            $table = $this->db->dbprefix('appointment_services');

            $this->db->query(
                "ALTER TABLE `$table` ADD UNIQUE KEY `appointment_services_position` (`id_appointments`, `position`)",
            );
            $this->db->query(
                "ALTER TABLE `$table` ADD KEY `appointment_services_service` (`id_services`, `id_appointments`)",
            );
        }

        if (!$this->db->field_exists('services_snapshot', 'booking_holds')) {
            $this->dbforge->add_column('booking_holds', [
                'services_snapshot' => ['type' => 'TEXT', 'null' => true, 'after' => 'service_name'],
            ]);
        }
    }

    /**
     * Downgrade method.
     */
    public function down()
    {
        if ($this->db->field_exists('services_snapshot', 'booking_holds')) {
            $this->dbforge->drop_column('booking_holds', 'services_snapshot');
        }

        $this->dbforge->drop_table('appointment_services', true);
    }
}
