<?php defined('BASEPATH') or exit('No direct script access allowed');
require_once __DIR__ . '/payments_selftest.php';

/* ----------------------------------------------------------------------------
 * Blondor - Pruebas de las visitas con varios servicios y el 10% de descuento
 *
 * Regla: con dos o más servicios, cada servicio que no es promoción tiene 10% de descuento (redondeado a $10 a favor
 * de la clienta); la promoción conserva su precio pero cuenta para llegar a dos.
 *
 * Corre sobre la base aislada de scripts/run_payments_tests.sh con las fixtures sintéticas de las pruebas de pago.
 * ---------------------------------------------------------------------------- */

class Multi_service_selftest extends Payments_selftest
{
    /**
     * Counter of the long slots of these tests (a visit takes more than one 45 minutes slot).
     */
    private int $visit_counter = 0;

    private array $original_settings = [];

    public function run(): array
    {
        $this->set_up();
        $this->CI->load->model('appointment_services_model');
        $this->CI->load->library('visit_pricing');
        $this->CI->load->library('visit_services');
        $this->CI->load->model('service_catalog_model');

        $this->fixtures['services']['promo'] = $this->make_service('zz_test_promo_visita', 27990, 'fixed', 30);
        $this->fixtures['services']['latest'] = $this->make_service('zz_test_hasta_las_diez', 20000, 'fixed', 30);
        $this->fixtures['services']['other'] = $this->make_service('zz_test_otra_profesional', 20000, 'fixed', 30);

        $this->CI->db->update('services', ['is_promo' => 1], ['id' => $this->fixtures['services']['promo']]);
        // The types of the visit rule: two secondaries get the 10% on their sum (45.000 + 5.000 → −4.500 and −500).
        $this->CI->db->update('services', ['visit_role' => 'massage'], ['id' => $this->fixtures['services']['exact']]);
        $this->CI->db->update('services', ['visit_role' => 'cut'], ['id' => $this->fixtures['services']['cheap']]);
        $this->CI->db->update('services', ['visit_role' => 'cut'], ['id' => $this->fixtures['services']['variant']]);
        $this->CI->db->update(
            'services',
            ['latest_start_time' => '10:00:00'],
            ['id' => $this->fixtures['services']['latest']],
        );
        // Nobody does this service: a visit with it has no professional.
        $this->CI->db->delete('services_providers', ['id_services' => $this->fixtures['services']['other']]);

        foreach (['multi_service_discount_percent', 'multi_service_online'] as $name) {
            $this->original_settings[$name] = setting($name);
        }

        setting(['multi_service_discount_percent' => '10', 'multi_service_online' => '1']);

        try {
            foreach ([
                'test_single_service_has_no_discount',
                'test_primary_gives_the_discount_to_the_secondary',
                'test_two_secondaries_share_the_discount',
                'test_no_discount_without_the_combination',
                'test_a_promotion_cancels_the_discount',
                'test_three_services',
                'test_one_cut_per_visit',
                'test_discount_rounds_to_ten_in_favour_of_the_client',
                'test_percent_zero_turns_the_rule_off',
                'test_from_price_makes_the_total_unknown',
                'test_repeated_and_too_many_services_are_refused',
                'test_prepare_holds_the_whole_visit',
                'test_checkout_charges_the_discounted_total',
                'test_payment_writes_the_lines',
                'test_single_booking_writes_no_lines',
                'test_one_length_for_the_whole_visit',
                'test_professional_must_do_every_service',
                'test_promo_days_apply_to_any_service_of_the_visit',
                'test_promo_quota_counts_the_visits',
                'test_latest_start_counts_the_services_before',
                'test_customer_overlap_is_found_when_not_contained',
                'test_paid_reschedule_keeps_the_services',
                'test_staff_saves_keep_or_collapse_the_lines',
                'test_delete_removes_the_lines_and_cancel_keeps_them',
                'test_api_adds_the_services_of_a_visit',
                'test_online_switch_off_refuses_a_visit',
                'test_staff_adds_a_service_to_a_paid_appointment',
                'test_staff_cannot_go_below_what_was_paid',
                'test_staff_reschedule_keeps_a_paid_visit',
                'test_catalog_price_change_reprices_unpaid_visits',
                'test_emails_and_calendar_show_the_services',
            ] as $test) {
                try {
                    $this->$test();
                    $this->passed++;
                } catch (Throwable $e) {
                    $this->failures[] = $test . ': ' . $e->getMessage() . ' @ ' .
                        str_replace(__DIR__, '', $e->getFile() . ':' . $e->getLine());
                }
            }
        } finally {
            setting($this->original_settings);
            $this->tear_down();
            $this->remove_orphan_lines();
        }

        return ['passed' => $this->passed, 'failed' => count($this->failures), 'failures' => $this->failures];
    }

    /* ---------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    /**
     * The lines of appointments the clean up removed.
     */
    private function remove_orphan_lines(): void
    {
        $lines = $this->CI->db->dbprefix('appointment_services');
        $appointments = $this->CI->db->dbprefix('appointments');

        $this->CI->db->query(
            "DELETE l FROM `$lines` l LEFT JOIN `$appointments` a ON a.id = l.id_appointments WHERE a.id IS NULL",
        );
    }

    /**
     * A slot of its own for a visit: four per day, two and a half hours apart, from 20 days ahead.
     *
     * @return array [start, end, date]
     */
    private function visit_slot(int $minutes): array
    {
        $index = $this->visit_counter++;

        $day = 20 + intdiv($index, 4);
        $start = date('Y-m-d', strtotime('+' . $day . ' days')) . ' ' .
            date('H:i', strtotime('08:00 +' . (($index % 4) * 150) . ' minutes'));

        return [
            $start . ':00',
            date('Y-m-d H:i:s', strtotime($start . ' +' . $minutes . ' minutes')),
            substr($start, 0, 10),
        ];
    }

    /**
     * Prepare a visit of the tests.
     *
     * @param string[] $keys Fixture keys of the services, in order.
     */
    private function prepare_visit(array $keys, string $key, ?array $slot = null, ?string $hair_length = null): array
    {
        $slot = $slot ?: $this->visit_slot(30 * count($keys));

        $request = $this->request($keys[0], $slot, $hair_length, $this->test_email($key));

        $request['appointment']['services'] = $this->ids($keys);

        return $this->CI->booking_payments->prepare($request, [
            'idempotency_key' => 'zztest' . $key,
            'ip' => $this->test_ip($key),
            'email' => $this->test_email($key),
        ]);
    }

    private function ids(array $keys): array
    {
        return array_map(fn($key) => (int) $this->fixtures['services'][$key], $keys);
    }

    /**
     * Pay a booking with the Webpay double and return its appointment.
     */
    private function pay(array $booking, string $mode, string $key): array
    {
        $this->fake_webpay('authorized');

        $payment = $this->CI->booking_payments->start_payment($booking['hold_token'], $mode, 'zztest' . $key . 'pay');

        $this->CI->booking_payments->handle_webpay_return(['token_ws' => $payment['token']]);

        $appointment = $this->appointment_of($booking['hold_token']);

        $this->ok($appointment !== null, 'El pago crea la cita');

        return $appointment;
    }

    /**
     * Rows as the pricing gets them.
     */
    private function row(
        int $id,
        string $name,
        int $price,
        bool $promo = false,
        string $type = 'fixed',
        string $role = 'none',
    ): array {
        return [
            'id' => $id,
            'name' => $name,
            'price' => $price,
            'duration' => 30,
            'price_type' => $type,
            'is_promo' => $promo,
            'visit_role' => $role,
        ];
    }

    private function primary(int $id, string $name, int $price): array
    {
        return $this->row($id, $name, $price, false, 'fixed', 'primary');
    }

    private function cut(int $id, string $name, int $price, string $type = 'fixed'): array
    {
        return $this->row($id, $name, $price, false, $type, 'cut');
    }

    private function massage(int $id, string $name, int $price): array
    {
        return $this->row($id, $name, $price, false, 'fixed', 'massage');
    }

    private function quote(array $rows, float $percent = 10): array
    {
        return $this->CI->visit_pricing->quote($rows, $percent);
    }

    private function fails(callable $action, string $needle, string $message): void
    {
        try {
            $action();
        } catch (Throwable $e) {
            $this->ok(
                $needle === '' || str_contains($e->getMessage(), $needle),
                $message . ' (mensaje: ' . $e->getMessage() . ')',
            );

            return;
        }

        throw new RuntimeException($message . ' (no falló)');
    }

    /* ---------------------------------------------------------------------
     * The rule (no database)
     * ------------------------------------------------------------------ */

    private function test_single_service_has_no_discount(): void
    {
        $quote = $this->quote([$this->cut(1, 'Corte mujer', 20000)]);

        $this->equals(20000, $quote['total'], 'Un servicio cuesta su precio');
        $this->equals(0, $quote['discount_total'], 'Un servicio no tiene descuento');
        $this->equals(false, $quote['discounted'], 'La regla no aplica con un servicio');
    }

    private function test_primary_gives_the_discount_to_the_secondary(): void
    {
        foreach ([true, false] as $primary_first) {
            $rows = [$this->primary(1, 'Balayage', 95500), $this->cut(2, 'Corte mujer', 20000)];
            $quote = $this->quote($primary_first ? $rows : array_reverse($rows));
            $lines = array_column($quote['lines'], null, 'id_services');

            $this->equals(0, $lines[1]['discount_amount'], 'El primario no tiene descuento');
            $this->equals(2000, $lines[2]['discount_amount'], 'El corte baja 10% (en cualquier orden)');
            $this->equals(113500, $quote['total'], 'Balayage + corte');
        }

        $quote = $this->quote([$this->primary(1, 'Botox', 56990), $this->massage(2, 'Masaje hidratante', 20000)]);

        $this->equals(2000, $quote['discount_total'], 'Botox es primario: el masaje baja 10%');
        $this->equals('Botox + Masaje hidratante', $quote['label'], 'La visita se llama como sus servicios');
        $this->equals(60, $quote['duration'], 'La visita dura la suma');
    }

    private function test_two_secondaries_share_the_discount(): void
    {
        $quote = $this->quote([$this->cut(1, 'Corte niños', 10000), $this->massage(2, 'Masaje total mask', 25990)]);

        // 10% de 35.990 = 3.599 → 3.600, repartido 1.000 / 2.600.
        $this->equals(3600, $quote['discount_total'], 'Corte + masaje: 10% sobre los dos, redondeado una vez');
        $this->equals(1000, $quote['lines'][0]['discount_amount'], 'La parte del corte');
        $this->equals(2600, $quote['lines'][1]['discount_amount'], 'La parte del masaje');
        $this->equals(32390, $quote['total'], 'Total corte + masaje');
    }

    private function test_no_discount_without_the_combination(): void
    {
        $cases = [
            'Dos primarios' => [$this->primary(1, 'Balayage', 95500), $this->primary(2, 'Color raíz', 36000)],
            'Corte + brushing' => [$this->cut(1, 'Corte mujer', 20000), $this->row(2, 'Brushing', 16000, false, 'from')],
            'Primario + brushing' => [$this->primary(1, 'Color raíz', 36000), $this->row(2, 'Brushing', 16000)],
        ];

        foreach ($cases as $name => $rows) {
            $quote = $this->quote($rows);

            $this->equals(0, $quote['discount_total'], $name . ': sin descuento');
            $this->equals(false, $quote['discounted'], $name . ': la regla no aplica');
        }
    }

    private function test_a_promotion_cancels_the_discount(): void
    {
        $cases = [
            'Promo corte + botox' => [$this->row(1, 'Promo corte', 27990, true), $this->primary(2, 'Botox', 56990)],
            'Balayage promo + corte' => [$this->row(1, 'Balayage promo', 81000, true, 'fixed', 'primary'), $this->cut(2, 'Corte', 20000)],
            'Color + corte + promo' => [
                $this->primary(1, 'Color raíz', 36000),
                $this->cut(2, 'Corte', 20000),
                $this->row(3, 'Promo corte', 27990, true),
            ],
        ];

        foreach ($cases as $name => $rows) {
            $quote = $this->quote($rows);

            $this->equals(0, $quote['discount_total'], $name . ': no hay descuentos sobre descuentos');
            $this->equals($quote['list_total'], $quote['total'], $name . ': se paga la lista');
        }
    }

    private function test_three_services(): void
    {
        $quote = $this->quote([
            $this->primary(1, 'Alisado completo', 45000),
            $this->cut(2, 'Corte mujer', 20000),
            $this->massage(3, 'Masaje ampolla', 23000),
        ]);

        $this->equals(3, $quote['count'], 'Tres servicios');
        $this->equals(0, $quote['lines'][0]['discount_amount'], 'El alisado no baja');
        $this->equals(4300, $quote['discount_total'], '10% sobre corte + masaje (43.000)');
        $this->equals(83700, $quote['total'], 'Total de tres servicios');
        $this->equals(90, $quote['duration'], 'Tres servicios duran la suma');
    }

    private function test_one_cut_per_visit(): void
    {
        $this->fails(
            fn() => $this->quote([$this->cut(1, 'Corte mujer', 20000), $this->cut(2, 'Corte niñas', 15000)]),
            'un solo corte',
            'Dos cortes en una visita se rechazan (es una persona)',
        );
    }

    private function test_discount_rounds_to_ten_in_favour_of_the_client(): void
    {
        $pricing = $this->CI->visit_pricing;

        $this->equals(5000, $pricing->discount(49990, 10), '49.990 baja 5.000');
        $this->equals(2800, $pricing->discount(27990, 10), '27.990 baja 2.800');
        $this->equals(3600, $pricing->discount(36000, 10), '36.000 baja 3.600 exacto');
        $this->equals(10, $pricing->discount(95, 10), '9,5 sube a $10');
        $this->equals(5, $pricing->discount(5, 10), 'Nunca baja más que el precio');
    }

    private function test_percent_zero_turns_the_rule_off(): void
    {
        $quote = $this->quote([$this->cut(1, 'Corte', 20000), $this->primary(2, 'Botox', 49990)], 0);

        $this->equals(0, $quote['discount_total'], 'Con 0% no hay descuento');
        $this->equals(69990, $quote['total'], 'Con 0% se paga la lista');
    }

    private function test_from_price_makes_the_total_unknown(): void
    {
        $quote = $this->quote([$this->primary(1, 'Color raíz', 36000), $this->cut(2, 'Corte hombre', 13000, 'from')]);

        $this->equals(false, $quote['price_exact'], 'Un "desde" sin largo deja la visita sin precio final');
        $this->equals(1300, $quote['lines'][1]['discount_amount'], 'El descuento del "desde" es una estimación');
    }

    private function test_repeated_and_too_many_services_are_refused(): void
    {
        $this->fails(
            fn() => $this->quote([$this->row(1, 'Corte', 20000), $this->row(1, 'Corte', 20000)]),
            'mismo servicio',
            'Un servicio repetido se rechaza',
        );

        $this->fails(
            fn() => $this->quote(array_map(fn($i) => $this->row($i, 'S' . $i, 1000), range(1, 6))),
            'hasta 5',
            'Más de 5 servicios se rechaza',
        );
    }

    /* ---------------------------------------------------------------------
     * The booking (database)
     * ------------------------------------------------------------------ */

    private function test_prepare_holds_the_whole_visit(): void
    {
        $slot = $this->visit_slot(60);

        $booking = $this->prepare_visit(['exact', 'promo'], 'visitprepare', $slot);

        $hold = $this->CI->booking_payments_model->find_by_hash($booking['hold_token']);

        $this->equals(60, (int) $hold['duration'], 'La reserva aparta la duración de toda la visita');
        $this->equals($slot[1], $hold['end_datetime'], 'El final es el inicio más la visita');
        $this->equals('zz_test_exacto + zz_test_promo_visita', $hold['service_name'], 'La reserva lleva el nombre de la visita');
        // 45.000 + 27.990: con una promoción en la visita no hay descuento.
        $this->equals(72990.0, (float) $hold['total_amount'], 'La reserva guarda el total de la visita');
        $this->equals(15000.0, (float) $hold['deposit_amount'], 'El abono sale del total de la visita');

        $snapshot = json_decode((string) $hold['services_snapshot'], true);

        $this->equals(2, count($snapshot), 'La reserva guarda la foto de sus servicios');
        $this->equals(2, count($booking['lines']), 'El navegador recibe las líneas');
        $this->equals(0, $booking['discount_total'], 'Con una promoción no hay descuento');
        $this->equals(72990, $booking['list_total'], 'El navegador recibe el precio de lista');
    }

    private function test_checkout_charges_the_discounted_total(): void
    {
        $this->fake_webpay('authorized');

        $booking = $this->prepare_visit(['exact', 'cheap'], 'visitcheckout');

        $payment = $this->CI->booking_payments->start_payment($booking['hold_token'], 'full', 'zztestvisitcheckoutfull');

        // 45.000 − 4.500 + 5.000 − 500 = 45.000
        $this->equals(45000, (int) $payment['amount'], 'El pago completo cobra el total con descuento');
    }

    private function test_payment_writes_the_lines(): void
    {
        $slot = $this->visit_slot(60);

        $booking = $this->prepare_visit(['exact', 'promo'], 'visitpay', $slot);

        $appointment = $this->pay($booking, 'deposit', 'visitpay');

        $lines = $this->CI->appointment_services_model->of_appointment((int) $appointment['id']);

        $this->equals(2, count($lines), 'La cita guarda sus dos servicios');
        $this->equals($this->ids(['exact', 'promo']), array_column($lines, 'id_services'), 'En el orden elegido');
        $this->equals((int) $this->fixtures['services']['exact'], (int) $appointment['id_services'], 'El principal es el primero');
        $this->equals(72990.0, (float) $appointment['price'], 'El precio de la cita es el total de la visita');
        $this->equals(72990.0, (float) $appointment['total_amount'], 'El total de la cita');
        $this->equals(57990.0, (float) $appointment['amount_due'], 'El saldo descuenta el abono');
        $this->equals($slot[1], $appointment['end_datetime'], 'La cita dura toda la visita');
        $this->equals(true, $lines[1]['is_promo'], 'La línea de promoción queda marcada');

        $service = $this->CI->visit_services->display_service($appointment);

        $this->equals('zz_test_exacto + zz_test_promo_visita', $service['name'], 'Correos y calendario ven la visita');
    }

    private function test_single_booking_writes_no_lines(): void
    {
        $booking = $this->prepare('exact', 'visitsingle');

        $hold = $this->CI->booking_payments_model->find_by_hash($booking['hold_token']);

        $this->ok($hold['services_snapshot'] === null, 'Una reserva de un servicio no guarda foto de servicios');
        $this->equals('zz_test_exacto', $hold['service_name'], 'Una reserva de un servicio lleva su nombre');

        $expected = hash('sha256', json_encode([
            'service' => (int) $this->fixtures['services']['exact'],
            'length' => null,
            'start' => $hold['start_datetime'],
            'provider' => (string) $this->fixtures['provider_id'],
            'appointment' => null,
            'email' => $this->test_email('visitsingle'),
        ]));

        $this->equals($expected, $hold['payload_hash'], 'La firma de una reserva de un servicio no cambia');

        $appointment = $this->pay($booking, 'full', 'visitsingle');

        $this->equals(0, count($this->CI->appointment_services_model->of_appointment((int) $appointment['id'])),
            'Una cita de un servicio no guarda líneas');
        $this->equals(1, count($this->CI->visit_services->lines_of($appointment)), 'Pero se lee como una línea');
    }

    private function test_one_length_for_the_whole_visit(): void
    {
        $booking = $this->prepare_visit(['exact', 'variant'], 'visitlength', null, 'long');

        $hold = $this->CI->booking_payments_model->find_by_hash($booking['hold_token']);

        $this->equals('long', $hold['hair_length'], 'La visita guarda el largo');
        // 45.000 − 4.500 + 30.000 − 3.000
        $this->equals(67500.0, (float) $hold['total_amount'], 'El largo decide el precio del servicio con variantes');

        $this->fails(
            fn() => $this->prepare_visit(['exact', 'variant'], 'visitnolength'),
            'largo',
            'Sin largo no se reserva un servicio por largo',
        );
    }

    private function test_professional_must_do_every_service(): void
    {
        $this->fails(
            fn() => $this->prepare_visit(['exact', 'other'], 'visitprovider'),
            'todos esos servicios',
            'La profesional tiene que hacer todos los servicios',
        );
    }

    private function test_promo_days_apply_to_any_service_of_the_visit(): void
    {
        $slot = $this->visit_slot(60);

        $weekday = (int) date('N', strtotime($slot[2]));
        $other_day = $weekday === 7 ? 1 : $weekday + 1;

        $this->CI->db->update(
            'services',
            ['promo_weekdays' => (string) $other_day],
            ['id' => $this->fixtures['services']['promo']],
        );

        try {
            $this->fails(
                fn() => $this->prepare_visit(['exact', 'promo'], 'visitpromoday', $slot),
                'no está disponible',
                'La promoción como segundo servicio respeta sus días',
            );
        } finally {
            $this->CI->db->update('services', ['promo_weekdays' => null], ['id' => $this->fixtures['services']['promo']]);
        }
    }

    private function test_promo_quota_counts_the_visits(): void
    {
        $slot = $this->visit_slot(60);

        $this->CI->db->update('services', ['promo_daily_quota' => 1], ['id' => $this->fixtures['services']['promo']]);

        try {
            $booking = $this->prepare_visit(['exact', 'promo'], 'visitquota', $slot);

            // A booking waiting for its payment already uses the quota.
            $promo = $this->CI->services_model->find($this->fixtures['services']['promo']);

            $this->ok(
                $this->CI->availability->is_promo_closed($slot[2], $promo),
                'Una visita esperando su pago usa el cupo de la promoción',
            );

            $this->pay($booking, 'deposit', 'visitquota');

            $this->ok(
                $this->CI->availability->is_promo_closed($slot[2], $promo),
                'Una visita pagada usa el cupo de la promoción',
            );

            $this->fails(
                fn() => $this->prepare('promo', 'visitquotasingle', [
                    $slot[2] . ' 18:00:00',
                    $slot[2] . ' 18:30:00',
                    $slot[2],
                ]),
                'no está disponible',
                'Con el cupo usado por una visita no se reserva la promoción sola',
            );
        } finally {
            $this->CI->db->update('services', ['promo_daily_quota' => null], ['id' => $this->fixtures['services']['promo']]);
        }
    }

    private function test_latest_start_counts_the_services_before(): void
    {
        $date = date('Y-m-d', strtotime('+40 days'));

        // The service that has to start by 10:00 is the second one: the visit has to start by 09:30.
        $this->fails(
            fn() => $this->prepare_visit(['exact', 'latest'], 'visitlate', [$date . ' 09:45:00', $date . ' 10:45:00', $date]),
            'no está disponible',
            'La visita no empieza tan tarde que el segundo servicio pase su hora límite',
        );

        $booking = $this->prepare_visit(['exact', 'latest'], 'visitontime', [$date . ' 09:30:00', $date . ' 10:30:00', $date]);

        $this->ok(!empty($booking['hold_token']), 'A las 09:30 el segundo servicio empieza a las 10:00');
    }

    private function test_customer_overlap_is_found_when_not_contained(): void
    {
        $date = date('Y-m-d', strtotime('+41 days'));

        $booking = $this->prepare_visit(['exact', 'cheap'], 'visitoverlap', [$date . ' 10:00:00', $date . ' 11:00:00', $date]);

        $this->pay($booking, 'deposit', 'visitoverlap');

        // Same client, starting in the middle of the visit and ending after it.
        $this->fails(
            fn() => $this->CI->booking_payments->prepare(
                $this->request('cheap', [$date . ' 10:45:00', $date . ' 11:15:00', $date], null, $this->test_email('visitoverlap')),
                [
                    'idempotency_key' => 'zztestvisitoverlap2',
                    'ip' => $this->test_ip('visitoverlap2'),
                    'email' => $this->test_email('visitoverlap'),
                ],
            ),
            'Ya tienes una cita',
            'Una hora que se cruza a medias con la visita se detecta',
        );
    }

    private function test_paid_reschedule_keeps_the_services(): void
    {
        $booking = $this->prepare_visit(['exact', 'promo'], 'visitmove');

        $appointment = $this->pay($booking, 'deposit', 'visitmove');

        $manage_token = 'zztest_manage_' . bin2hex(random_bytes(8));

        app_cache()->save('manage-token-' . $manage_token, (int) $appointment['id'], 600);

        $move = function (array $keys, string $key) use ($appointment, $manage_token) {
            $slot = $this->visit_slot(30 * count($keys));
            $request = $this->request($keys[0], $slot, null, $this->test_email($key));
            $request['appointment']['services'] = $this->ids($keys);
            $request['manage_mode'] = 1;
            $request['appointment']['id'] = (int) $appointment['id'];

            return [$slot, $this->CI->booking_payments->prepare($request, [
                'idempotency_key' => 'zztest' . $key,
                'manage_token' => $manage_token,
                'ip' => $this->test_ip($key),
                'email' => $this->test_email($key),
            ])];
        };

        $this->fails(
            fn() => $move(['exact'], 'visitmoveless'),
            'pago',
            'Una visita pagada no pierde servicios en línea',
        );

        [$slot, $moved_booking] = $move(['exact', 'promo'], 'visitmovesame');

        $this->equals(false, $moved_booking['payment_required'], 'Mover una visita pagada no cobra otra vez');

        $this->CI->booking_payments->confirm_free_hold($moved_booking['hold_token']);

        $moved = $this->CI->appointments_model->find((int) $appointment['id']);

        $this->equals($slot[0], $moved['start_datetime'], 'La visita se movió');
        $this->equals($slot[1], $moved['end_datetime'], 'Con su duración completa');
        $this->equals(2, count($this->CI->appointment_services_model->of_appointment((int) $appointment['id'])),
            'La visita conserva sus servicios');
        $this->equals(72990.0, (float) $moved['total_amount'], 'Y su total');
    }

    private function test_staff_saves_keep_or_collapse_the_lines(): void
    {
        $slot = $this->visit_slot(60);

        $quote = $this->CI->visit_services->resolve($this->ids(['exact', 'cheap']), null, false);

        $appointment = [
            'start_datetime' => $slot[0],
            'end_datetime' => $slot[1],
            'notes' => 'prueba zz_test',
            'is_unavailability' => false,
            'id_users_provider' => $this->fixtures['provider_id'],
            'id_users_customer' => $this->fixtures['customer_id'],
            'id_services' => (int) $this->fixtures['services']['exact'],
            'price' => (float) $quote['total'],
        ];

        $id = $this->CI->appointments_model->save($appointment, null, $quote['lines']);

        $this->equals(45000.0, (float) $this->CI->appointments_model->find($id)['price'], 'La visita del equipo guarda el total');

        // A screen that knows one service saves the same appointment: the visit stays.
        $saved = $this->CI->appointments_model->find($id);
        $saved['notes'] = 'prueba zz_test editada';
        $this->CI->appointments_model->save($saved);

        $this->equals(2, count($this->CI->appointment_services_model->of_appointment($id)), 'Guardar sin servicios no los borra');
        $this->equals(45000.0, (float) $this->CI->appointments_model->find($id)['price'], 'Ni cambia el total');

        // That screen changes the service: the visit becomes that one service.
        $saved = $this->CI->appointments_model->find($id);
        $saved['id_services'] = (int) $this->fixtures['services']['cheap'];
        $this->CI->appointments_model->save($saved);

        $this->equals(0, count($this->CI->appointment_services_model->of_appointment($id)), 'Otro servicio deja un solo servicio');
        $this->equals(5000.0, (float) $this->CI->appointments_model->find($id)['price'], 'Con el precio de ese servicio');

        $this->CI->appointments_model->delete($id);
    }

    private function test_delete_removes_the_lines_and_cancel_keeps_them(): void
    {
        $slot = $this->visit_slot(60);

        $quote = $this->CI->visit_services->resolve($this->ids(['exact', 'cheap']), null, false);

        $base = [
            'start_datetime' => $slot[0],
            'end_datetime' => $slot[1],
            'notes' => 'prueba zz_test',
            'is_unavailability' => false,
            'id_users_provider' => $this->fixtures['provider_id'],
            'id_users_customer' => $this->fixtures['customer_id'],
            'id_services' => (int) $this->fixtures['services']['exact'],
            'price' => (float) $quote['total'],
        ];

        $cancelled = $this->CI->appointments_model->save($base, null, $quote['lines']);
        $this->CI->appointments_model->cancel($cancelled, 'prueba');

        $this->equals(2, count($this->CI->appointment_services_model->of_appointment($cancelled)), 'Cancelar conserva los servicios');

        $deleted = $this->CI->appointments_model->save($base, null, $quote['lines']);
        $this->CI->appointments_model->delete($deleted);

        $this->equals(0, count($this->CI->appointment_services_model->of_appointment($deleted)), 'Borrar quita los servicios');

        $this->CI->appointments_model->delete($cancelled);
    }

    private function test_api_adds_the_services_of_a_visit(): void
    {
        $booking = $this->prepare_visit(['exact', 'cheap'], 'visitapi');

        $appointment = $this->pay($booking, 'deposit', 'visitapi');

        $encoded = $appointment;
        $this->CI->appointments_model->api_encode($encoded);

        $this->equals((int) $this->fixtures['services']['exact'], $encoded['serviceId'], 'serviceId sigue siendo el principal');
        $this->equals(2, count($encoded['services'] ?? []), 'La API agrega los servicios de la visita');
        $this->equals('zz_test_exacto + zz_test_barato', $encoded['servicesLabel'] ?? null, 'Y su nombre');
        $this->equals(5000.0, $encoded['discountAmount'] ?? null, 'Y su descuento');

        $single = $this->pay($this->prepare('cheap', 'visitapisingle'), 'full', 'visitapisingle');
        $this->CI->appointments_model->api_encode($single);

        $this->ok(!array_key_exists('services', $single), 'Una cita de un servicio no cambia en la API');
    }

    /* ---------------------------------------------------------------------
     * The team's agenda
     * ------------------------------------------------------------------ */

    /**
     * Save an appointment the way Agenda::save does, with the services and the money of staff_changes().
     */
    private function staff_save(array $appointment, array $keys, ?string $hair_length = null): array
    {
        $visit = $this->CI->visit_services->staff_visit($this->ids($keys)[0], $this->ids($keys), $hair_length);

        [$lines, $money, $explicit] = $this->CI->visit_services->staff_changes($appointment, $visit);

        $appointment = array_merge($appointment, [
            'end_datetime' => date(
                'Y-m-d H:i:s',
                strtotime($appointment['start_datetime'] . ' +' . (int) $visit['service']['duration'] . ' minutes'),
            ),
            'id_services' => (int) $visit['service']['id'],
            'hair_length' => $visit['hair_length'],
        ], $money);

        $id = $this->CI->appointments_model->save($appointment, null, $lines, $explicit);

        return $this->CI->appointments_model->find($id);
    }

    private function test_staff_adds_a_service_to_a_paid_appointment(): void
    {
        $appointment = $this->pay($this->prepare_visit(['exact'], 'staffadd'), 'deposit', 'staffadd');

        $this->equals(15000.0, (float) $appointment['paid_amount'], 'La cita tiene el abono pagado');

        $saved = $this->staff_save($appointment, ['exact', 'cheap']);

        $this->equals(15000.0, (float) $saved['paid_amount'], 'Lo pagado no cambia');
        $this->equals(45000.0, (float) $saved['total_amount'], 'El total es el de la visita con 10% (40.500 + 4.500)');
        $this->equals(30000.0, (float) $saved['amount_due'], 'El saldo es el total menos lo pagado');
        $this->equals('deposit_paid', $saved['payment_status'], 'Sigue con abono pagado');
        $this->equals(2, count($this->CI->appointment_services_model->of_appointment((int) $saved['id'])), 'Con sus dos servicios');
        $this->equals($appointment['end_datetime'] < $saved['end_datetime'], true, 'Y la duración de los dos');
    }

    private function test_staff_cannot_go_below_what_was_paid(): void
    {
        $appointment = $this->pay($this->prepare_visit(['exact'], 'staffbelow'), 'full', 'staffbelow');

        $this->fails(
            fn() => $this->staff_save($appointment, ['cheap']),
            'ya pagó',
            'Un total bajo lo pagado se rechaza',
        );

        $this->equals((int) $this->fixtures['services']['exact'], (int) $this->CI->appointments_model->find((int) $appointment['id'])['id_services'],
            'La cita queda como estaba');
    }

    private function test_staff_reschedule_keeps_a_paid_visit(): void
    {
        $appointment = $this->pay($this->prepare_visit(['exact', 'promo'], 'staffmove'), 'deposit', 'staffmove');

        $slot = $this->visit_slot(60);
        $moved = $this->staff_save(array_merge($appointment, ['start_datetime' => $slot[0]]), ['exact', 'promo']);

        $this->equals($slot[0], $moved['start_datetime'], 'La visita pagada cambia de hora');
        $this->equals((float) $appointment['total_amount'], (float) $moved['total_amount'], 'Con el mismo total');
        $this->equals((float) $appointment['amount_due'], (float) $moved['amount_due'], 'Y el mismo saldo');
        $this->equals(2, count($this->CI->appointment_services_model->of_appointment((int) $moved['id'])), 'Y sus servicios');
    }

    private function test_catalog_price_change_reprices_unpaid_visits(): void
    {
        $slot = $this->visit_slot(60);

        $unpaid = $this->staff_save([
            'start_datetime' => $slot[0],
            'notes' => 'prueba zz_test',
            'is_unavailability' => false,
            'id_users_provider' => $this->fixtures['provider_id'],
            'id_users_customer' => $this->fixtures['customer_id'],
        ], ['exact', 'cheap']);

        $this->equals(45000.0, (float) $unpaid['price'], 'La visita sin pago parte en 45.000');

        $paid = $this->pay($this->prepare_visit(['exact', 'cheap'], 'catalogpaid'), 'deposit', 'catalogpaid');

        $cheap = (int) $this->fixtures['services']['cheap'];

        try {
            $this->CI->service_catalog_model->save_changes([['id' => $cheap, 'price' => 6000]], $this->fixtures['provider_id']);

            $this->equals(45900.0, (float) $this->CI->appointments_model->find((int) $unpaid['id'])['price'],
                'La visita sin pago se recalcula con su 10% (40.500 + 5.400)');
            $this->equals(6000, (int) $this->CI->appointment_services_model->of_appointment((int) $unpaid['id'])[1]['list_price'],
                'Con el precio nuevo en su línea');
            $this->equals(5000, (int) $this->CI->appointment_services_model->of_appointment((int) $paid['id'])[1]['list_price'],
                'La visita pagada conserva sus precios');
            $this->equals((float) $paid['price'], (float) $this->CI->appointments_model->find((int) $paid['id'])['price'],
                'Y su total');
        } finally {
            $this->CI->service_catalog_model->save_changes([['id' => $cheap, 'price' => 5000]], $this->fixtures['provider_id']);
            $this->CI->appointments_model->delete((int) $unpaid['id']);
        }
    }

    private function test_emails_and_calendar_show_the_services(): void
    {
        $promo_text = $this->CI->visit_services->lines_text(
            $this->CI->visit_services->resolve($this->ids(['exact', 'promo']), null, false)['lines'],
        );

        $this->ok(str_contains($promo_text, '(promoción)'), 'El calendario marca la promoción: ' . $promo_text);

        $quote = $this->CI->visit_services->resolve($this->ids(['exact', 'cheap']), null, false);

        $text = $this->CI->visit_services->lines_text($quote['lines']);

        $this->ok(str_contains($text, '$45.000 → $40.500'), 'El calendario muestra el precio normal y el con 10%: ' . $text);
        $this->ok(str_contains($text, 'Dcto. cortes y masajes'), 'Y el descuento');
        $this->ok(str_contains($text, 'Total: $45.000'), 'Y el total');
        $this->equals('', $this->CI->visit_services->lines_text([$quote['lines'][0]]), 'Un solo servicio no agrega detalle');

        $html = $this->CI->load->view('components/visit_lines_email', ['lines' => $quote['lines']], true);

        $this->ok(str_contains($html, 'Dcto. cortes y masajes'), 'El correo muestra el descuento');
        $this->ok(str_contains($html, '$45.000'), 'Y el total');

        // The whole email of a saved appointment, with the services of the visit.
        $service = $this->CI->services_model->find($this->ids(['exact'])[0]);
        $service['name'] = $quote['label'];
        $service['visit_lines'] = $quote['lines'];
        $slot = $this->visit_slot(60);

        $email = $this->CI->load->view('emails/appointment_saved_email', [
            'subject' => 'Prueba',
            'message' => 'Prueba',
            'appointment' => ['start_datetime' => $slot[0], 'end_datetime' => $slot[1], 'hair_length' => null, 'notes' => ''],
            'service' => $service,
            'provider' => ['first_name' => 'zz', 'last_name' => 'test'],
            'customer' => ['first_name' => 'zz', 'last_name' => 'test', 'email' => 'zz@blondor.test', 'phone_number' => '', 'address' => ''],
            'settings' => ['company_name' => 'Blondor', 'company_link' => '', 'company_email' => '', 'date_format' => 'DMY', 'time_format' => 'military'],
            'timezone' => 'America/Santiago',
            'appointment_link' => '#',
        ], true);

        $this->ok(str_contains($email, 'Detalle') && str_contains($email, 'Dcto. cortes y masajes'),
            'El correo de la cita trae el detalle de la visita');
    }

    private function test_online_switch_off_refuses_a_visit(): void
    {
        setting(['multi_service_online' => '0']);

        try {
            $this->fails(
                fn() => $this->prepare_visit(['exact', 'cheap'], 'visitswitch'),
                'un servicio',
                'Con la reserva de varios servicios apagada, se rechaza',
            );
        } finally {
            setting(['multi_service_online' => '1']);
        }
    }
}
