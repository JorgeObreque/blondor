<?php
/**
 * Blondor - Los servicios de una visita en un correo (fila de la tabla de detalles, estilos en línea).
 *
 * @var array $lines Stored lines of the visit (appointment_services).
 */

$lines = $lines ?? [];

$money = fn($value) => '$' . number_format((float) $value, 0, ',', '.');

$discount = array_sum(array_map(fn($line) => (int) ($line['discount_amount'] ?? 0), $lines));
$total = array_sum(array_map(fn($line) => (float) ($line['price'] ?? 0), $lines));
$exact = !in_array(false, array_map(fn($line) => !empty($line['price_exact']), $lines), true);
?>
<tr>
    <td class="label" style="padding: 3px;font-weight: bold;vertical-align: top;">
        Detalle
    </td>
    <td style="padding: 3px;">
        <table style="border-collapse: collapse;">
            <?php foreach ($lines as $line): ?>
                <tr>
                    <td style="padding: 2px 16px 2px 0;">
                        <?= e($line['service_name']) ?><?= !empty($line['is_promo']) ? ' (promoción)' : '' ?>
                    </td>
                    <td style="padding: 2px 0; text-align: right; white-space: nowrap;">
                        <?php if (!empty($line['discount_amount'])): ?>
                            <s style="color: #888;"><?= e($money($line['list_price'])) ?></s>
                        <?php endif; ?>
                        <?= e((empty($line['price_exact']) ? 'desde ' : '') . $money($line['price'])) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($discount > 0): ?>
                <tr>
                    <td style="padding: 2px 16px 2px 0; color: #a2470f; font-weight: bold;">Dcto. por <?= count($lines) ?> servicios</td>
                    <td style="padding: 2px 0; text-align: right; color: #a2470f; font-weight: bold;">−<?= e($money($discount)) ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <td style="padding: 4px 16px 2px 0; font-weight: bold; border-top: 1px solid #ddd;">Total</td>
                <td style="padding: 4px 0 2px; text-align: right; font-weight: bold; border-top: 1px solid #ddd;">
                    <?= e(($exact ? '' : 'desde ') . $money($total)) ?>
                </td>
            </tr>
        </table>
    </td>
</tr>
