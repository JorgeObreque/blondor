<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Cierres de la agenda online
 *
 * Días en que la reserva online no ofrece horas (vacaciones, salón cerrado, agenda llena). end_date vacío = hasta que
 * el equipo la vuelva a abrir. La agenda del equipo no los aplica y las citas ya tomadas se mantienen.
 * ---------------------------------------------------------------------------- */

class Migration_Create_online_closures extends EA_Migration
{
    /**
     * Upgrade method.
     */
    public function up()
    {
        if (!$this->db->table_exists('online_closures')) {
            $this->dbforge->add_field([
                'id' => ['type' => 'INT', 'constraint' => 11, 'auto_increment' => true],
                'start_date' => ['type' => 'DATE'],
                'end_date' => ['type' => 'DATE', 'null' => true],
                'id_users_author' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'create_datetime' => ['type' => 'DATETIME', 'null' => true],
            ]);

            $this->dbforge->add_key('id', true);
            $this->dbforge->add_key('start_date');
            $this->dbforge->create_table('online_closures', true, ['engine' => 'InnoDB']);
        }
    }

    /**
     * Downgrade method.
     */
    public function down()
    {
        $this->dbforge->drop_table('online_closures', true);
    }
}
