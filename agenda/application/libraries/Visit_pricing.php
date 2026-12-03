<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Blondor - Precio de una visita con varios servicios
 *
 * Regla acordada (diciembre 2026):
 *
 *   - Con dos o más servicios en la misma visita, cada servicio que NO es promoción tiene un descuento (10%).
 *   - Los servicios en promoción conservan su precio, aunque se hayan elegido primero, pero sí cuentan para llegar
 *     a dos servicios. Dos promociones juntas no tienen descuento.
 *   - El descuento se redondea a $10 a favor de la clienta (49.990 → −5.000).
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
     *                        hair_length?, has_variants?, client_duration?}].
     * @param float $percent Discount of each non promotional service when the visit has two or more (0 = off).
     *
     * @return array {
     *     @var array $lines [{id_services, position, service_name, hair_length, duration, client_duration, is_promo,
     *                        price_exact, list_price, discount_percent, discount_amount, price}]
     *     @var int $count Number of services.
     *     @var bool $discounted Whether the rule applies (two or more services and a percent).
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

        $discounted = count($services) >= 2 && $percent > 0;

        $lines = [];
        $client_duration_used = false;

        foreach ($services as $index => $service) {
            $list = (int) round((float) ($service['price'] ?? 0));
            $duration = (int) ($service['duration'] ?? 0);
            $is_promo = filter_var($service['is_promo'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $exact = !empty($service['has_variants']) || ($service['price_type'] ?? 'fixed') === 'fixed';

            $line_percent = $discounted && !$is_promo ? $percent : 0.0;

            $discount = $line_percent > 0 ? $this->discount($list, $line_percent) : 0;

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
