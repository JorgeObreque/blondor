<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.0.0
 * ---------------------------------------------------------------------------- */

/**
 * Booking controller.
 *
 * Handles the booking related operations.
 *
 * Notice: This file used to have the booking page related code which since v1.5 has now moved to the Booking.php
 * controller for improved consistency.
 *
 * @package Controllers
 */
class Booking extends EA_Controller
{
    public array $allowed_customer_fields = [
        'id',
        'first_name',
        'last_name',
        'email',
        'phone_number',
        'address',
        'city',
        'state',
        'zip_code',
        'timezone',
        'language',
        'custom_field_1',
        'custom_field_2',
        'custom_field_3',
        'custom_field_4',
        'custom_field_5',
    ];
    public mixed $allowed_provider_fields = ['id', 'first_name', 'last_name', 'services', 'timezone'];
    public array $allowed_appointment_fields = [
        'id',
        'start_datetime',
        'end_datetime',
        'location',
        'notes',
        'color',
        'status',
        'is_unavailability',
        'id_users_provider',
        'id_users_customer',
        'id_services',
        'hair_length',
    ];

    /**
     * Booking constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->load->model('appointments_model');
        $this->load->model('providers_model');
        $this->load->model('admins_model');
        $this->load->model('secretaries_model');
        $this->load->model('service_categories_model');
        $this->load->model('services_model');
        $this->load->model('customers_model');
        $this->load->model('settings_model');
        $this->load->model('consents_model');
        $this->load->model('service_variants_model');

        $this->load->library('timezones');
        $this->load->library('synchronization');
        $this->load->library('notifications');
        $this->load->library('availability');
        $this->load->library('visit_services');
        $this->load->library('webhooks_client');
    }

    /**
     * Render the booking page and display the selected appointment.
     *
     * This method will call the "index" callback to handle the page rendering.
     *
     * @param string $appointment_hash
     */
    public function reschedule(string $appointment_hash): void
    {
        html_vars(['appointment_hash' => $appointment_hash]);

        $this->index();
    }

    /**
     * Render the booking page.
     *
     * This method creates the appointment book wizard.
     */
    public function index(): void
    {
        if (!is_app_installed()) {
            redirect('installation');

            return;
        }

        $company_name = setting('company_name');
        $company_logo = setting('company_logo');
        $company_color = setting('company_color');
        $this->load->model('online_closures_model');

        // Blondor: the team can also close the online agenda from its app until it opens it again.
        $disable_booking = setting('disable_booking') || $this->online_closures_model->is_closed_until_reopened();
        $google_analytics_code = setting('google_analytics_code');
        $matomo_analytics_url = setting('matomo_analytics_url');
        $matomo_analytics_site_id = setting('matomo_analytics_site_id');

        if ($disable_booking) {
            $disable_booking_message = setting('disable_booking_message');

            html_vars([
                'page_title' => 'Agenda cerrada',
                'company_name' => $company_name,
                'message_text' => $disable_booking_message,
                'google_analytics_code' => $google_analytics_code,
                'matomo_analytics_url' => $matomo_analytics_url,
                'matomo_analytics_site_id' => $matomo_analytics_site_id,
            ]);

            // Blondor: aviso con el estilo de la reserva, con WhatsApp para agendar.
            $this->load->view('pages/booking_closed');

            return;
        }

        $available_services = $this->services_model->get_available_services(true);
        $available_providers = $this->providers_model->get_available_providers(true);

        // Blondor: precio y duración por largo del pelo, para que la clienta vea el valor exacto.
        $variants = $this->service_variants_model->by_service(array_column($available_services, 'id'));

        foreach ($available_services as &$available_service) {
            $available_service['variants'] = $variants[(int) $available_service['id']] ?? [];
        }

        unset($available_service);

        foreach ($available_providers as &$available_provider) {
            // Only expose the required provider data.

            $this->providers_model->only($available_provider, $this->allowed_provider_fields);
        }

        $date_format = setting('date_format');
        $time_format = setting('time_format');
        $first_weekday = setting('first_weekday');
        $display_first_name = setting('display_first_name');
        $require_first_name = setting('require_first_name');
        $display_last_name = setting('display_last_name');
        $require_last_name = setting('require_last_name');
        // Blondor: la reserva pública siempre pide correo (sin él la cita pagada no se puede crear).
        // El ajuste general sigue valiendo para la agenda interna, donde se crean clientas sin correo.
        $display_email = true;
        $require_email = true;
        $display_phone_number = setting('display_phone_number');
        $require_phone_number = setting('require_phone_number');
        $display_address = setting('display_address');
        $require_address = setting('require_address');
        $display_city = setting('display_city');
        $require_city = setting('require_city');
        $display_zip_code = setting('display_zip_code');
        $require_zip_code = setting('require_zip_code');
        $display_notes = setting('display_notes');
        $require_notes = setting('require_notes');
        $display_cookie_notice = setting('display_cookie_notice');
        $cookie_notice_content = setting('cookie_notice_content');
        $display_terms_and_conditions = setting('display_terms_and_conditions');
        $terms_and_conditions_content = setting('terms_and_conditions_content');
        $display_privacy_policy = setting('display_privacy_policy');
        $privacy_policy_content = setting('privacy_policy_content');
        $display_any_provider = setting('display_any_provider');
        $display_login_button = setting('display_login_button');
        $display_delete_personal_information = setting('display_delete_personal_information');
        $book_advance_timeout = setting('book_advance_timeout');
        $theme = request('theme', setting('theme', 'default'));

        if (empty($theme) || !file_exists(__DIR__ . '/../../assets/css/themes/' . $theme . '.min.css')) {
            $theme = 'default';
        }

        $timezones = $this->timezones->to_array();
        $grouped_timezones = $this->timezones->to_grouped_array();

        $appointment_hash = html_vars('appointment_hash');

        if (!empty($appointment_hash)) {
            // Load the appointments data and enable the manage mode of the booking page.

            $manage_mode = true;

            $results = $this->appointments_model->get(['hash' => $appointment_hash]);

            if (empty($results)) {
                html_vars([
                    'show_message' => true,
                    'page_title' => lang('page_title') . ' ' . $company_name,
                    'message_title' => lang('appointment_not_found'),
                    'message_text' => lang('appointment_does_not_exist_in_db'),
                    'message_icon' => base_url('assets/img/error.png'),
                    'google_analytics_code' => $google_analytics_code,
                    'matomo_analytics_url' => $matomo_analytics_url,
                    'matomo_analytics_site_id' => $matomo_analytics_site_id,
                ]);

                $this->load->view('pages/booking_message');

                return;
            }

            // Make sure the appointment can still be rescheduled.

            $start_datetime = strtotime($results[0]['start_datetime']);

            $limit = strtotime('+' . $book_advance_timeout . ' minutes', strtotime('now'));

            if ($start_datetime < $limit) {
                $hours = floor($book_advance_timeout / 60);

                $minutes = $book_advance_timeout % 60;

                html_vars([
                    'show_message' => true,
                    'page_title' => lang('page_title') . ' ' . $company_name,
                    'message_title' => lang('appointment_locked'),
                    'message_text' => strtr(lang('appointment_locked_message'), [
                        '{$limit}' => sprintf('%02d:%02d', $hours, $minutes),
                    ]),
                    'message_icon' => base_url('assets/img/error.png'),
                    'google_analytics_code' => $google_analytics_code,
                    'matomo_analytics_url' => $matomo_analytics_url,
                    'matomo_analytics_site_id' => $matomo_analytics_site_id,
                ]);

                $this->load->view('pages/booking_message');

                return;
            }

            $appointment = $results[0];
            $provider = $this->providers_model->find($appointment['id_users_provider']);
            $customer = $this->customers_model->find($appointment['id_users_customer']);
            $customer_token = md5(uniqid(mt_rand(), true));

            $cache = &app_cache();

            // Cache the token for 10 minutes.
            $cache->save('customer-token-' . $customer_token, $customer['id'], 600);

            // Blondor: capacidad para cambiar ESTA cita. Va en el POST y el servidor la contrasta con la cita:
            // no se aceptan ids sueltos en el formulario.
            $manage_token = bin2hex(random_bytes(24));

            $cache->save('manage-token-' . $manage_token, (int) $appointment['id'], 7200);
        } else {
            $manage_mode = false;
            $customer_token = false;
            $manage_token = null;
            $appointment = null;
            $provider = null;
            $customer = null;
        }

        script_vars([
            'manage_mode' => $manage_mode,
            'available_services' => $available_services,
            'available_providers' => $available_providers,
            'date_format' => $date_format,
            'time_format' => $time_format,
            'first_weekday' => $first_weekday,
            'display_cookie_notice' => $display_cookie_notice,
            'display_any_provider' => setting('display_any_provider'),
            'future_booking_limit' => setting('future_booking_limit'),
            'appointment_data' => $appointment,
            'provider_data' => $provider,
            'customer_data' => $customer,
            'default_language' => setting('default_language'),
            'default_timezone' => setting('default_timezone'),
            'popular_service_ids' => $this->popular_service_ids(),
            'customer_token' => $customer_token,
            'manage_token' => $manage_token,
            'require_captcha' => (bool) setting('require_captcha'),
            // Blondor: visits with several services (the services of the appointment being changed, in order).
            'multi_service_online' => $this->visit_services->online_enabled(),
            'multi_service_discount_percent' => $this->visit_services->percent(),
            'appointment_services' => $appointment
                ? array_map(fn($line) => (int) $line['id_services'], $this->visit_services->lines_of($appointment))
                : [],
            'appointment_is_paid' => $appointment ? $this->appointments_model->is_paid($appointment) : false,
        ]);

        html_vars([
            'available_services' => $available_services,
            'available_providers' => $available_providers,
            'theme' => $theme,
            'company_name' => $company_name,
            'company_logo' => $company_logo,
            'company_color' => $company_color === '#ffffff' ? '' : $company_color,
            'date_format' => $date_format,
            'time_format' => $time_format,
            'first_weekday' => $first_weekday,
            'display_first_name' => $display_first_name,
            'require_first_name' => $require_first_name,
            'display_last_name' => $display_last_name,
            'require_last_name' => $require_last_name,
            'display_email' => $display_email,
            'require_email' => $require_email,
            'display_phone_number' => $display_phone_number,
            'require_phone_number' => $require_phone_number,
            'display_address' => $display_address,
            'require_address' => $require_address,
            'display_city' => $display_city,
            'require_city' => $require_city,
            'display_zip_code' => $display_zip_code,
            'require_zip_code' => $require_zip_code,
            'display_notes' => $display_notes,
            'require_notes' => $require_notes,
            'display_cookie_notice' => $display_cookie_notice,
            'cookie_notice_content' => $cookie_notice_content,
            'display_terms_and_conditions' => $display_terms_and_conditions,
            'terms_and_conditions_content' => $terms_and_conditions_content,
            'display_privacy_policy' => $display_privacy_policy,
            'privacy_policy_content' => $privacy_policy_content,
            'display_any_provider' => $display_any_provider,
            'display_login_button' => $display_login_button,
            'display_delete_personal_information' => $display_delete_personal_information,
            'google_analytics_code' => $google_analytics_code,
            'matomo_analytics_url' => $matomo_analytics_url,
            'matomo_analytics_site_id' => $matomo_analytics_site_id,
            'timezones' => $timezones,
            'grouped_timezones' => $grouped_timezones,
            'manage_mode' => $manage_mode,
            'customer_token' => $customer_token,
            'manage_token' => $manage_token,
            'appointment_data' => $appointment,
            'provider_data' => $provider,
            'customer_data' => $customer,
        ]);

        $this->load->view('pages/booking');
    }

    /**
     * Register the appointment to the database.
     *
     * Blondor: esta vía pública quedó cerrada. Una reserva solo se confirma después de que el servidor validó un
     * pago (ver Booking_payment::prepare y Booking_payment::checkout), así que aquí no se crea ninguna cita: se
     * avisa para que la clienta vuelva al flujo con pago.
     */
    public function register(): void
    {
        json_response([
            'success' => false,
            'message' => 'Las reservas se confirman con el pago en línea. Vuelve a la reserva para continuar.',
        ], 400);
    }

    /**
     * Webpay sends the customer back here: confirm the payment with Transbank.
     *
     * This route lives under "booking/.*", which is out of the global CSRF exclusion list of the app, because
     * Transbank answers with its own POST. The payment is always confirmed from the server: the browser never
     * decides that something was paid.
     */
    public function webpay_return(): void
    {
        $this->load->library('booking_payments');

        try {
            // Transbank manda sus datos por POST (y a veces por query): se leen por nombre.
            $result = $this->booking_payments->handle_webpay_return([
                'token_ws' => (string) request('token_ws'),
                'TBK_TOKEN' => (string) request('TBK_TOKEN'),
                'TBK_ORDEN_COMPRA' => (string) request('TBK_ORDEN_COMPRA'),
                'TBK_ID_SESION' => (string) request('TBK_ID_SESION'),
            ]);

            $token = (string) ($result['hold_token'] ?? '');

            if ($token !== '') {
                redirect('booking_payment/result/' . $token);

                return;
            }

            redirect('booking');
        } catch (Throwable $e) {
            log_message('error', 'Booking webpay_return: ' . $e->getMessage());

            redirect('booking');
        }
    }

    /**
     * Get the available appointment hours for the selected date.
     *
     * This method answers to an AJAX request. It calculates the available hours for the given service, provider and
     * date.
     */
    public function get_available_hours(): void
    {
        try {
            $disable_booking = setting('disable_booking');

            if ($disable_booking) {
                abort(403);
            }

            $provider_id = request('provider_id');
            $service_id = request('service_id');
            $selected_date = request('selected_date');

            // Do not continue if there was no provider selected (more likely there is no provider in the system).

            if (empty($provider_id)) {
                json_response();

                return;
            }

            // If manage mode is TRUE then the following we should not consider the selected appointment when
            // calculating the available time periods of the provider.

            $exclude_appointment_id = request('manage_mode') ? request('appointment_id') : null;

            // If the user has selected the "any-provider" option then we will need to search for an available provider
            // that will provide the requested service.

            [$service, $service_ids] = $this->booked_visit($service_id, request('services'), request('hair_length'));

            if ($provider_id === ANY_PROVIDER) {
                $providers = $this->providers_model->get();

                $available_hours = [];

                foreach ($providers as $provider) {
                    // Blondor: the professional has to do every service of the visit.
                    if (array_diff($service_ids, array_map('intval', $provider['services']))) {
                        continue;
                    }

                    $provider_available_hours = $this->availability->get_available_hours(
                        $selected_date,
                        $service,
                        $provider,
                        $exclude_appointment_id,
                    );

                    $available_hours = array_merge($available_hours, $provider_available_hours);
                }

                $available_hours = array_unique(array_values($available_hours));

                sort($available_hours);

                $response = $available_hours;
            } else {
                $provider = $this->providers_model->find($provider_id);

                $response = $this->availability->get_available_hours(
                    $selected_date,
                    $service,
                    $provider,
                    $exclude_appointment_id,
                );
            }

            json_response($response);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Get Unavailable Dates
     *
     * Get an array with the available dates of a specific provider, service and month of the year. Provide the
     * "provider_id", "service_id" and "selected_date" as GET parameters to the request. The "selected_date" parameter
     * must have the "Y-m-d" format.
     *
     * Outputs a JSON string with the unavailability dates. that are unavailability.
     */
    public function get_unavailable_dates(): void
    {
        try {
            $disable_booking = setting('disable_booking');

            if ($disable_booking) {
                abort(403);
            }

            $provider_id = request('provider_id');
            $service_id = request('service_id');
            $appointment_id = request('appointment_id');
            $manage_mode = filter_var(request('manage_mode'), FILTER_VALIDATE_BOOLEAN);
            $selected_date_string = request('selected_date');
            $selected_date = new DateTime($selected_date_string);
            $number_of_days_in_month = (int) $selected_date->format('t');
            $unavailable_dates = [];

            // Get the service record (with the duration of the chosen hair length, or of the whole visit).
            [$service, $service_ids] = $this->booked_visit($service_id, request('services'), request('hair_length'));

            if ($provider_id !== ANY_PROVIDER) {
                $provider_ids = [$provider_id];
            } elseif (count($service_ids) > 1) {
                $provider_ids = $this->visit_services->providers_for($service_ids, true);
            } else {
                $provider_ids = $this->search_providers_by_service($service_id);
            }

            $exclude_appointment_id = $manage_mode ? $appointment_id : null;

            for ($i = 1; $i <= $number_of_days_in_month; $i++) {
                $current_date = new DateTime($selected_date->format('Y-m') . '-' . $i);

                if ($current_date < new DateTime(date('Y-m-d 00:00:00'))) {
                    // Past dates become immediately unavailability.
                    $unavailable_dates[] = $current_date->format('Y-m-d');
                    continue;
                }

                // Finding at least one slot of availability.
                foreach ($provider_ids as $current_provider_id) {
                    $provider = $this->providers_model->find($current_provider_id);

                    $available_hours = $this->availability->get_available_hours(
                        $current_date->format('Y-m-d'),
                        $service,
                        $provider,
                        $exclude_appointment_id,
                    );

                    if (!empty($available_hours)) {
                        break;
                    }
                }

                // No availability amongst all the provider.
                if (empty($available_hours)) {
                    $unavailable_dates[] = $current_date->format('Y-m-d');
                }
            }

            if (count($unavailable_dates) === $number_of_days_in_month) {
                json_response([
                    'is_month_unavailable' => true,
                ]);

                return;
            }

            json_response($unavailable_dates);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Blondor: the service as it is booked, with the duration of the chosen hair length when it is priced by length.
     *
     * @param int|string $service_id
     * @param string|null $hair_length
     *
     * @return array The service, with "hair_length" (NULL for services without lengths).
     */
    protected function booked_service($service_id, ?string $hair_length): array
    {
        return $this->service_variants_model->apply($this->services_model->find((int) $service_id), $hair_length ?: null);
    }

    /**
     * Blondor: the service the availability checks for the services the client chose. One service: the service as it
     * is booked (exactly as before). Several ("services=62,25", the first is the main one): the whole visit, with the
     * total duration and the rules of every service.
     *
     * @return array [service, service_ids]
     */
    protected function booked_visit($service_id, $services, ?string $hair_length): array
    {
        $service_ids = $this->visit_services->requested_ids([
            'id_services' => (int) $service_id,
            'services' => $services,
        ]);

        if (count($service_ids) < 2 || !$this->visit_services->online_enabled()) {
            return [$this->booked_service($service_id, $hair_length), [(int) $service_id]];
        }

        $quote = $this->visit_services->resolve($service_ids, $hair_length ?: null, true);

        return [$this->visit_services->availability_service($quote), $service_ids];
    }

    /**
     * Blondor: the most booked services of the last months, shown first on the booking page (as "Favoritos de nuestras clientas").
     *
     * @param int $limit
     *
     * @return array
     */
    protected function popular_service_ids(int $limit = 4): array
    {
        $rows = $this->db
            ->select('id_services, COUNT(*) AS total')
            ->from('appointments')
            ->where('is_unavailability', false)
            ->where('id_services IS NOT NULL', null, false)
            ->where('start_datetime >=', date('Y-m-d', strtotime('-6 months')))
            ->group_by('id_services')
            ->order_by('total', 'DESC')
            ->limit($limit)
            ->get()
            ->result_array();

        return array_map(fn($row) => (int) $row['id_services'], $rows);
    }

    /**
     * Search for any provider that can handle the requested service.
     *
     * This method will return the database ID of the providers affected to the requested service.
     *
     * @param int $service_id The requested service ID.
     *
     * @return array Returns the ID of the provider that can provide the requested service.
     */
    protected function search_providers_by_service(int $service_id): array
    {
        $available_providers = $this->providers_model->get_available_providers(true);
        $provider_list = [];

        foreach ($available_providers as $provider) {
            foreach ($provider['services'] as $provider_service_id) {
                if ($provider_service_id === $service_id) {
                    // Check if the provider is affected to the selected service.
                    $provider_list[] = $provider['id'];
                }
            }
        }

        return $provider_list;
    }
}
