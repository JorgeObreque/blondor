<?php
/**
 * Blondor - Los servicios de una visita con su precio, el descuento y el total (igual que en la reserva).
 *
 * @var array $lines Lines of the visit: {name|service_name, hair_length, is_promo, price_exact, list_price,
 *                   discount_percent, discount_amount, price}.
 * @var string $total_text "$80.980", "desde $45.000"…
 */

$lines = $lines ?? [];

$money = fn($value) => '$' . number_format((float) $value, 0, ',', '.');

// "MECHAS CON PAPEL" → "Mechas con papel", igual que en la reserva.
$display_name = function (string $name): string {
    $name = trim(preg_replace('/\s+/', ' ', $name));
    $name = $name === mb_strtoupper($name) ? mb_strtolower($name) : $name;

    return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
};

$list_total = array_sum(array_map(fn($line) => (float) ($line['list_price'] ?? 0), $lines));
$discount_total = array_sum(array_map(fn($line) => (float) ($line['discount_amount'] ?? 0), $lines));
$percent = max(array_map(fn($line) => (float) ($line['discount_percent'] ?? 0), $lines) ?: [0]);
?>

<div class="bk-visit bk-visit--summary">
    <ul class="bk-visit__lines">
        <?php foreach ($lines as $line): ?>
            <?php
            $details = array_filter([
                Service_variants_model::label($line['hair_length'] ?? null),
                !empty($line['is_promo']) ? 'Promoción' : '',
            ]);
            $price = $line['price'] ?? null;
            ?>
            <li class="bk-visit__line">
                <span class="bk-visit__name">
                    <?= e($display_name((string) ($line['name'] ?? $line['service_name'] ?? ''))) ?>
                    <small><?= e(implode(' · ', $details)) ?></small>
                </span>
                <span class="bk-visit__price">
                    <?php if (!empty($line['discount_amount'])): ?>
                        <s><?= e($money($line['list_price'])) ?></s>
                    <?php endif; ?>
                    <strong>
                        <?= $price !== null && (float) $price > 0
                            ? e((empty($line['price_exact']) ? 'desde ' : '') . $money($price))
                            : 'A confirmar' ?>
                    </strong>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
    <dl class="bk-visit__totals">
        <?php if ($discount_total > 0): ?>
            <div><dt>Precio normal</dt><dd><?= e($money($list_total)) ?></dd></div>
            <div class="bk-visit__discount">
                <dt><?= e(rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',')) ?>% dcto. por <?= count($lines) ?> servicios</dt>
                <dd>−<?= e($money($discount_total)) ?></dd>
            </div>
        <?php endif; ?>
        <div class="bk-visit__total"><dt>Total</dt><dd><?= e($total_text ?? '') ?></dd></div>
    </dl>
</div>
