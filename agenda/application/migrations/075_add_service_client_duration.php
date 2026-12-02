<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Duración real para la clienta
 *
 * client_duration: los minutos que la clienta pasa realmente en el salón (por ejemplo 240 en un balayage). La
 * duración normal (duration) sigue siendo la que bloquea la agenda de la estilista, que atiende a otra clienta
 * mientras actúa el color. Vacío = la clienta ve la misma duración.
 * ---------------------------------------------------------------------------- */

class Migration_Add_service_client_duration extends EA_Migration
{
    /**
     * Upgrade method.
     */
    public function up()
    {
        if (!$this->db->field_exists('client_duration', 'services')) {
            $this->dbforge->add_column('services', [
                'client_duration' => [
                    'type' => 'INT',
                    'constraint' => 11,
                    'null' => true,
                    'after' => 'duration',
                ],
            ]);
        }
    }

    /**
     * Downgrade method.
     */
    public function down()
    {
        if ($this->db->field_exists('client_duration', 'services')) {
            $this->dbforge->drop_column('services', 'client_duration');
        }
    }
}
