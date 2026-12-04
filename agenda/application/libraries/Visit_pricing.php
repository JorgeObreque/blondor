<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Precio de una visita con varios servicios
 *
 * Regla acordada con el dueño (diciembre 2026). Cada servicio tiene un tipo (services.visit_role):
 *
 *   - Primario (primary): color y mechas, alisados, botox. Nunca lleva descuento.
 *   - Secundario: cortes (cut) y masajes (massage).
 *   - Sin tipo (none): brushing, peinados, promociones. No da ni recibe descuento.
 *
 *   - Los secundarios llevan 10% dcto. (sobre su suma) cuando la visita tiene un primario, o dos o más secundarios.
 *     Ej.: balayage + corte → el corte −10%; corte + masaje → −10% sobre los dos; corte + brushing → nada.
 *   - Con una promoción en la visita no hay descuento: no hay descuentos sobre descuentos.
 *   - Un solo corte por visita: la visita es de una persona.
 *   - El descuento se calcula una vez sobre la suma de los secundarios, se redondea a $10 a favor de la clienta y
 *     se reparte entre sus líneas (para guardarlo por línea).
 *   - Un servicio "desde" sin precio por largo no tiene precio final: la visita tampoco (solo abono) y el descuento
 *     de esa línea es una estimación que el salón aplica sobre el precio real.
 *
 * Esta clase no toca la base de datos: solo calcula. Así la regla se puede probar sola.
 * ---------------------------------------------------------------------------- */

/**
 * Visit pricing library.
 *
 * @package Libraries
 */
class Visit_pricing
{
    /**
     * Máximo de servicios en una visita.
     */
    const MAX_SERVICES = 5;

    /**
     * El descuento se redondea a este múltiplo (pesos), a favor de la clienta.
     */
    const ROUND_STEP = 10;

    /**
     * Price the services of a visit.
     *
     * @param array $services The services in the order the client chose them, as they are booked (the variant of the
     *                        hair length already applied): [{id, name, price, duration, price_type, is_promo,
     *                        visit_role, hair_length?, has_variants?, client_duration?}].
     * @param float $percent Discount of the secondary services when the rule applies (0 = off).
     *
     * @return array {
     *     @var array $lines [{id_services, position, service_name, hair_length, duration, client_duration, is_promo,
     *                        price_exact, list_price, discount_percent, discount_amount, price}]
     *     @var int $count Number of services.
     *     @var bool $discounted Whether the rule applies (see the header of this file).
     *     @var float $percent The percent of the rule.
     *     @var int $list_total Sum of the list prices.
     *     @var int $discount_total Sum of the discounts.
     *     @var int $total Sum of the final prices (an estimate when not exact).
     *     @var bool $price_exact Whether every line has a final price.
     *     @var int $duration Sum of the durations (minutes).
     *     @var int|null $client_duration Sum of the client durations, when some line has one.
     *     @var string $label The names joined with " + ".
     * }
     *
     * @throws InvalidArgumentException
     */
    public function quote(array $services, float $percent): array
    {
        $services = array_values($services);

        if (!$services) {
            throw new InvalidArgumentException('Elige un servicio.');
        }

        if (count($services) > self::MAX_SERVICES) {
            throw new InvalidArgumentException('Puedes reservar hasta ' . self::MAX_SERVICES . ' servicios en una visita.');
        }

        $ids = array_map(fn($service) => (int) ($service['id'] ?? 0), $services);

        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Elegiste el mismo servicio dos veces.');
        }

        $percent = max(0.0, min(100.0, $percent));

        $roles = array_map(fn($service) => self::role($service), $services);

        if (count(array_keys($roles, 'cut', true)) > 1) {
            throw new InvalidArgumentException('Una visita es para una persona: elige un solo corte.');
        }

        $secondary = array_keys(array_filter($roles, fn($role) => self::is_secondary($role)));

        $discounted =
            count($services) >= 2 &&
            $percent > 0 &&
            !in_array('promo', $roles, true) &&
            $secondary &&
            (in_array('primary', $roles, true) || count($secondary) >= 2);

        $amounts = $discounted
            ? $this->spread(array_map(fn($index) => (int) round((float) ($services[$index]['price'] ?? 0)), $secondary), $percent)
            : [];

        $amounts = $amounts ? array_combine($secondary, $amounts) : [];

        $lines = [];
        $client_duration_used = false;

        foreach ($services as $index => $service) {
            $list = (int) round((float) ($service['price'] ?? 0));
            $duration = (int) ($service['duration'] ?? 0);
            $is_promo = filter_var($service['is_promo'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $exact = !empty($service['has_variants']) || ($service['price_type'] ?? 'fixed') === 'fixed';

            $line_percent = isset($amounts[$index]) ? $percent : 0.0;

            $discount = $amounts[$index] ?? 0;

            $client_duration = (int) ($service['client_duration'] ?? 0);

            if ($client_duration > 0) {
                $client_duration_used = true;
            }

            $lines[] = [
                'id_services' => (int) $service['id'],
                'position' => $index + 1,
                'service_name' => (string) ($service['name'] ?? ''),
                'hair_length' => $service['hair_length'] ?? null,
                'duration' => $duration,
                'client_duration' => max($duration, $client_duration),
                'is_promo' => $is_promo,
                'visit_role' => $roles[$index],
                'price_exact' => $exact,
                'list_price' => $list,
                'discount_percent' => $line_percent,
                'discount_amount' => $discount,
                'price' => $list - $discount,
            ];
        }

        $sum = fn(string $key) => array_sum(array_column($lines, $key));

        return [
            'lines' => $lines,
            'count' => count($lines),
            'discounted' => $discounted,
            'percent' => $percent,
            'list_total' => (int) $sum('list_price'),
            'discount_total' => (int) $sum('discount_amount'),
            'total' => (int) $sum('price'),
            'price_exact' => !in_array(false, array_column($lines, 'price_exact'), true),
            'duration' => (int) $sum('duration'),
            'client_duration' => $client_duration_used ? (int) $sum('client_duration') : null,
            'label' => implode(' + ', array_column($lines, 'service_name')),
        ];
    }

    /**
     * The type of a service in a visit: primary, cut, massage, none, or promo (any promotion, whatever its type).
     */
    public static function role(array $service): string
    {
        if (filter_var($service['is_promo'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return 'promo';
        }

        $role = (string) ($service['visit_role'] ?? 'none');

        return in_array($role, ['primary', 'cut', 'massage'], true) ? $role : 'none';
    }

    public static function is_secondary(string $role): bool
    {
        return $role === 'cut' || $role === 'massage';
    }

    /**
     * One discount on the sum of the prices (rounded up to the step), spread over them in proportion; the last one
     * takes the rest, so the lines always add up to the discount of the set.
     *
     * @return int[]
     */
    public function spread(array $prices, float $percent): array
    {
        $base = array_sum($prices);
        $total = $this->discount((int) $base, $percent);

        if ($total <= 0) {
            return array_fill(0, count($prices), 0);
        }

        $amounts = [];
        $given = 0;
        $last = count($prices) - 1;

        foreach (array_values($prices) as $index => $price) {
            $amount = $index === $last
                ? $total - $given
                : (int) (round($total * $price / $base / self::ROUND_STEP) * self::ROUND_STEP);

            $amount = max(0, min($price, $amount));
            $amounts[] = $amount;
            $given += $amount;
        }

        return $amounts;
    }

    /**
     * The discount of a price, rounded up to the step (in favour of the client) and never more than the price.
     */
    public function discount(int $price, float $percent): int
    {
        if ($price <= 0 || $percent <= 0) {
            return 0;
        }

        // Pesos with two decimals first, so 0.1 * 49990 does not become 4999.0000001 and round to 5010.
        $raw = round($price * $percent / 100, 2);

        $rounded = (int) (ceil($raw / self::ROUND_STEP) * self::ROUND_STEP);

        return min($price, $rounded);
    }

    /**
     * The money of a visit whose services changed after a payment: what was paid stays.
     *
     * @param int|null $total New total (NULL when not exact).
     * @param float $paid What the client already paid.
     *
     * @return array {total_amount, amount_due, payment_status}
     *
     * @throws RuntimeException When the new total is below what was paid (that difference is handled by hand).
     */
    public function settle(?int $total, float $paid): array
    {
        if ($total === null) {
            return ['total_amount' => null, 'amount_due' => null, 'payment_status' => 'deposit_paid'];
        }

        $due = round($total - $paid, 2);

        if ($due < 0) {
            throw new RuntimeException(
                'El total queda bajo lo que la clienta ya pagó: la diferencia se gestiona a mano.',
            );
        }

        return [
            'total_amount' => (float) $total,
            'amount_due' => $due,
            'payment_status' => $due > 0 ? 'deposit_paid' : 'paid',
        ];
    }
}
