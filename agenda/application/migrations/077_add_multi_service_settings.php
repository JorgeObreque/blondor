<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Ajustes de las visitas con varios servicios
 *
 * - multi_service_discount_percent: descuento de cada servicio que no es promoción cuando la visita tiene dos o más
 *   servicios (los servicios en promoción conservan su precio, pero cuentan para llegar a dos). 0 lo apaga.
 * - multi_service_online: 1 deja que la clienta agregue servicios en la reserva online. Nace apagado hasta que la
 *   reserva online lo muestre; la agenda del equipo no depende de él.
 * ---------------------------------------------------------------------------- */

class Migration_Add_multi_service_settings extends EA_Migration
{
    const SETTINGS = [
        'multi_service_discount_percent' => '10',
        'multi_service_online' => '0',
    ];

    public function up()
    {
        $now = date('Y-m-d H:i:s');

        foreach (self::SETTINGS as $name => $value) {
            if (!$this->db->get_where('settings', ['name' => $name])->num_rows()) {
                $this->db->insert('settings', [
                    'name' => $name,
                    'value' => $value,
                    'create_datetime' => $now,
                    'update_datetime' => $now,
                ]);
            }
        }
    }

    public function down()
    {
        $this->db->where_in('name', array_keys(self::SETTINGS))->delete('settings');
    }
}
