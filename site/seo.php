<?php
/**
 * Sirve la portada y las landings de promociones con los precios de la agenda ya escritos en el HTML, para que
 * Google y las vistas previas de WhatsApp/Instagram (que no ejecutan el JS) vean siempre el precio vigente.
 *
 * .htaccess manda aquí "/", promo-balayage.html y promo-corte.html. Los precios salen de la agenda
 * (index.php/public_catalog, lo mismo que usa el JS del sitio) con caché de 5 minutos: un cambio de precio en la
 * agenda se ve en el sitio a más tardar 5 minutos después. Si la agenda no responde se usa la última copia buena, y
 * si no hay ninguna se sirve el HTML tal cual (sus textos son el respaldo).
 *
 * Portada: agrega al JSON-LD de la peluquería el catálogo de servicios con sus precios (hasOfferCatalog).
 * Promociones: el precio escrito en el HTML (#pb-now y #pb-was) se reemplaza en todo el documento (title,
 * description, Open Graph, JSON-LD y textos) por el de la agenda, con las mismas reglas que assets/js/promo-balayage.js.
 */

const PAGES = ['index.html', 'promo-balayage.html', 'promo-corte.html'];
const CACHE_TTL = 300;
const FETCH_TIMEOUT = 3;

$page = $_GET['p'] ?? 'index.html';
if (!in_array($page, PAGES, true)) {
    http_response_code(404);
    exit;
}

$html = file_get_contents(__DIR__ . '/' . $page);

header('Content-Type: text/html; charset=utf-8');

try {
    $catalog = blondor_catalog(blondor_agenda_url($html));
    if ($catalog) {
        $html = $page === 'index.html' ? blondor_index($html, $catalog) : blondor_promo($html, $catalog);
    }
} catch (Throwable $e) {
    error_log('seo.php: ' . $e->getMessage());
}

echo $html;

/**
 * The agenda of the page (data-agenda on <body>), as the site's JS uses it.
 */
function blondor_agenda_url(string $html): string
{
    return preg_match('/<body[^>]*\sdata-agenda="([^"]+)"/', $html, $m) ? rtrim($m[1], '/') : 'https://agenda.blondor.cl';
}

/**
 * The agenda's public catalog, cached for CACHE_TTL seconds. A stale copy is used when the agenda fails.
 */
function blondor_catalog(string $agenda): ?array
{
    $file = sys_get_temp_dir() . '/blondor-site-catalog-' . md5($agenda) . '.json';
    $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

    if (is_array($cached) && filemtime($file) > time() - CACHE_TTL) {
        return $cached;
    }

    $context = stream_context_create(['http' => ['timeout' => FETCH_TIMEOUT, 'user_agent' => 'blondor.cl seo.php', 'header' => 'Accept: application/json']]);
    $body = @file_get_contents($agenda . '/index.php/public_catalog', false, $context);
    $fresh = $body === false ? null : json_decode($body, true);

    if (is_array($fresh) && $fresh) {
        @file_put_contents($file . '.tmp', $body);
        @rename($file . '.tmp', $file);
        return $fresh;
    }

    if (is_array($cached)) {
        @touch($file, time() - CACHE_TTL + 60); // agenda caída: reintentar en un minuto, no en cada visita
    }

    return is_array($cached) ? $cached : null;
}

function blondor_money(float $value): string
{
    return '$' . number_format(round($value), 0, ',', '.');
}

function blondor_service(array $catalog, int $id): ?array
{
    foreach ($catalog as $service) {
        if ((int) ($service['id'] ?? 0) === $id) {
            return $service;
        }
    }
    return null;
}

/**
 * Prices of a service: one per hair length, or its single price.
 */
function blondor_prices(array $service): array
{
    $prices = array_filter(array_map(fn($v) => (float) ($v['price'] ?? 0), $service['variants'] ?? []), fn($p) => $p > 0);
    return $prices ?: [(float) ($service['price'] ?? 0)];
}

function blondor_body_attr(string $html, string $name): string
{
    return preg_match('/<body[^>]*\s' . preg_quote($name, '/') . '="([^"]*)"/', $html, $m) ? $m[1] : '';
}

/**
 * Promotion landing: swap the fallback prices written in the HTML for the agenda's.
 */
function blondor_promo(string $html, array $catalog): string
{
    $promo = blondor_service($catalog, (int) blondor_body_attr($html, 'data-service'));
    if (!$promo || (float) $promo['price'] <= 0) {
        return $html;
    }

    $replace = [];

    // Precio de la promoción.
    if (preg_match('/<strong id="pb-now">([^<]+)<\/strong>/', $html, $m)) {
        $replace[trim($m[1])] = blondor_money((float) $promo['price']);
    }

    // Precio normal: data-was (suma escrita a mano) o el del servicio regular (el del largo más corto).
    $fixedWas = (float) blondor_body_attr($html, 'data-was');
    $regular = blondor_service($catalog, (int) blondor_body_attr($html, 'data-regular'));
    if ($fixedWas > 0) {
        $was = $fixedWas;
        $from = false;
    } elseif ($regular) {
        $prices = blondor_prices($regular);
        $was = min($prices);
        $from = count($prices) > 1 || ($regular['price_type'] ?? '') === 'from';
    } else {
        $was = 0;
    }
    if ($was > (float) $promo['price'] && preg_match('/<s id="pb-was"[^>]*>([^<]+)<\/s>/', $html, $m)) {
        $replace[trim($m[1])] = ($from ? 'desde ' : '') . blondor_money($was);
    }

    // Más largos primero, para no reemplazar "$81.000" dentro de "desde $81.000" por error.
    uksort($replace, fn($a, $b) => strlen($b) <=> strlen($a));
    $html = strtr($html, $replace);

    // Precio de la oferta en el JSON-LD.
    return preg_replace('/("@type": "Offer",\s*"price": ")\d+(")/', '${1}' . (int) round($promo['price']) . '${2}', $html, 1);
}

/**
 * Home page: add the agenda's services and prices to the salon's JSON-LD.
 */
function blondor_index(string $html, array $catalog): string
{
    if (!preg_match('/(<script type="application\/ld\+json">)(.*?)(<\/script>)/s', $html, $m, PREG_OFFSET_CAPTURE)) {
        return $html;
    }
    $data = json_decode($m[2][0], true);
    if (!is_array($data)) {
        return $html;
    }

    $offers = [];
    foreach ($catalog as $service) {
        $name = trim(preg_replace('/\s+/', ' ', (string) ($service['name'] ?? '')));
        if ($name === '' || !empty($service['is_promo'])) {
            continue;
        }
        $prices = blondor_prices($service);
        $min = min($prices);
        $max = max($prices);
        if ($min <= 0) {
            continue;
        }
        $offer = [
            '@type' => 'Offer',
            'itemOffered' => ['@type' => 'Service', 'name' => mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1)],
            'priceCurrency' => 'CLP',
        ];
        if ($max > $min || ($service['price_type'] ?? '') === 'from') {
            $offer['priceSpecification'] = ['@type' => 'PriceSpecification', 'minPrice' => $min, 'maxPrice' => $max, 'priceCurrency' => 'CLP'];
        } else {
            $offer['price'] = $min;
        }
        $offers[] = $offer;
    }
    if (!$offers) {
        return $html;
    }

    $data['hasOfferCatalog'] = ['@type' => 'OfferCatalog', 'name' => 'Servicios y precios', 'itemListElement' => $offers];
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return substr_replace($html, "\n" . $json . "\n    ", $m[2][1], strlen($m[2][0]));
}
