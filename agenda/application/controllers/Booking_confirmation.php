<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.5.0
 * ---------------------------------------------------------------------------- */

/**
 * Booking confirmation controller.
 *
 * Handles the booking confirmation related operations.
 *
 * @package Controllers
 */
class Booking_confirmation extends EA_Controller
{
    /**
     * Booking_confirmation constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->load->model('appointments_model');
        $this->load->model('providers_model');
        $this->load->model('services_model');
        $this->load->model('customers_model');
        $this->load->model('service_variants_model');

        $this->load->library('google_sync');
        $this->load->library('visit_services');
    }

    /**
     * Display the appointment registration success page.
     *
     * @throws Exception
     */
    public function of(): void
    {
        $appointment_hash = $this->uri->segment(3);

        $occurrences = $this->appointments_model->get(['hash' => $appointment_hash]);

        if (empty($occurrences)) {
            redirect('appointments'); // The appointment does not exist.

            return;
        }

        $appointment = $occurrences[0];

        $add_to_google_url = $this->google_sync->get_add_to_google_url($appointment['id']);

        // Blondor: resumen de la cita para la pantalla de confirmación móvil.
        $service = $this->visit_services->display_service($appointment);
        $provider = $this->providers_model->find($appointment['id_users_provider']);
        $customer = $this->customers_model->find($appointment['id_users_customer']);
        $price = (float) ($appointment['price'] ?? 0) ?: (float) ($service['price'] ?? 0);
        $hair_length = $appointment['hair_length'] ?? null;
        $duration = (int) round((strtotime($appointment['end_datetime']) - strtotime($appointment['start_datetime'])) / 60);
        // Blondor: la clienta ve el tiempo real en el salón, no el bloqueo de la agenda.
        $client_duration = (int) ($service['client_duration'] ?? 0);
        $estimated = $client_duration > $duration;
        $duration = max($duration, $client_duration);

        // Blondor: el dinero por separado: lo pagado y el saldo que queda.
        $paid = (float) ($appointment['paid_amount'] ?? 0);
        $due = $appointment['amount_due'] !== null ? (float) $appointment['amount_due'] : null;

        html_vars([
            'page_title' => lang('success'),
            'summary' => [
                'service' => $service['name'],
                'hair_length' => Service_variants_model::label($hair_length),
                'provider' => trim($provider['first_name'] . ' ' . $provider['last_name']),
                'start' => $appointment['start_datetime'],
                'duration' => $duration > 0 ? $duration : (int) $service['duration'],
                'duration_estimated' => $estimated,
                // Blondor: una visita de varios servicios muestra "Más de X", X = el servicio que más demora.
                'visit_longest' => (int) ($service['visit_longest'] ?? 0),
                'price' => $price,
                // Con el largo elegido el precio es exacto; una visita, cuando todos sus servicios lo son.
                'price_type' => !empty($service['visit_lines'])
                    ? (in_array(false, array_map(fn($line) => (bool) $line['price_exact'], $service['visit_lines']), true) ? 'from' : 'fixed')
                    : ($hair_length ? 'fixed' : $service['price_type'] ?? 'fixed'),
                // Blondor: los servicios de una visita (vacío para un solo servicio).
                'lines' => $service['visit_lines'] ?? [],
                'email' => $customer['email'] ?? '',
                'manage_url' => site_url('booking/reschedule/' . $appointment['hash']),
                'paid' => $paid,
                'due' => $due,
                'payment_status' => $appointment['payment_status'] ?? 'internal',
                'total_amount' => $appointment['total_amount'] !== null
                    ? (float) $appointment['total_amount']
                    : null,
            ],
            'company_color' => setting('company_color'),
            'google_analytics_code' => setting('google_analytics_code'),
            'matomo_analytics_url' => setting('matomo_analytics_url'),
            'matomo_analytics_site_id' => setting('matomo_analytics_site_id'),
            'add_to_google_url' => $add_to_google_url,
        ]);

        $this->load->view('pages/booking_confirmation');
    }
}
