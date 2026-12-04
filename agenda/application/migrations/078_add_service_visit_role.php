<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Tipo de cada servicio en una visita de varios servicios
 *
 * visit_role decide el 10% dcto. de una visita (regla de diciembre 2026, ver Visit_pricing):
 *   - primary: color y mechas, alisados y botox.
 *   - cut: cortes (secundario; uno por visita, porque la visita es de una persona).
 *   - massage: masajes de tratamiento (secundario).
 *   - none: no da ni recibe descuento (brushing, peinados, promociones).
 *
 * Valores de partida según la categoría y el nombre; se cambian en /precios.
 * ---------------------------------------------------------------------------- */

class Migration_Add_service_visit_role extends EA_Migration
{
    /**
     * Upgrade method.
     */
    public function up()
    {
        if ($this->db->field_exists('visit_role', 'services')) {
            return;
        }

        $this->dbforge->add_column('services', [
            'visit_role' => [
                'type' => 'VARCHAR',
                'constraint' => 16,
                'null' => false,
                'default' => 'none',
                'after' => 'is_promo',
            ],
        ]);

        $services = $this->db->dbprefix('services');
        $categories = $this->db->dbprefix('service_categories');

        // Color y mechas, y alisados: primarios.
        $this->db->query(
            "UPDATE `$services` s JOIN `$categories` c ON c.id = s.id_service_categories
             SET s.visit_role = 'primary'
             WHERE s.is_promo = 0 AND (UPPER(c.name) IN ('DECOLORACION', 'ALISADO PERMANENTE') OR UPPER(s.name) LIKE 'BAÑO DE COLOR%')",
        );

        // Botox: primario.
        $this->db->query("UPDATE `$services` SET visit_role = 'primary' WHERE is_promo = 0 AND LOWER(name) LIKE 'botox%'");

        // Cortes: secundarios.
        $this->db->query(
            "UPDATE `$services` s JOIN `$categories` c ON c.id = s.id_service_categories
             SET s.visit_role = 'cut'
             WHERE s.is_promo = 0 AND UPPER(c.name) LIKE 'CORTE%'",
        );

        // Masajes: secundarios.
        $this->db->query("UPDATE `$services` SET visit_role = 'massage' WHERE is_promo = 0 AND LOWER(name) LIKE 'masaje%'");
    }

    /**
     * Downgrade method.
     */
    public function down()
    {
        if ($this->db->field_exists('visit_role', 'services')) {
            $this->dbforge->drop_column('services', 'visit_role');
        }
    }
}
