<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Cómo nos conoció la clienta
 *
 * Respuesta opcional de la reserva pública ("¿Cómo nos conociste?": ia, google, instagram, recomendacion, clienta,
 * otro). Mide lo que el código de origen no ve: quien le pregunta a ChatGPT y después busca "Blondor" llega sin
 * origen. Viaja de la reserva apartada (booking_holds) a la cita (appointments), como attribution_code.
 * ---------------------------------------------------------------------------- */

class Migration_Add_heard_from extends EA_Migration
{
    public function up()
    {
        foreach (['booking_holds', 'appointments'] as $table) {
            if (!$this->db->field_exists('heard_from', $table)) {
                $this->dbforge->add_column($table, [
                    'heard_from' => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true],
                ]);
            }
        }
    }

    public function down()
    {
        foreach (['booking_holds', 'appointments'] as $table) {
            if ($this->db->field_exists('heard_from', $table)) {
                $this->dbforge->drop_column($table, 'heard_from');
            }
        }
    }
}
