<?php
/**
 * Blondor - Agenda online cerrada.
 *
 * Se muestra en vez de la reserva mientras la agenda online está cerrada "hasta que la vuelva a abrir" (botón Agenda
 * online de la app). El texto es el "Mensaje cuando la agenda online está cerrada" de Configuración de las citas.
 */

extend('layouts/booking_mobile_layout');

$whatsapp = '56966756614';
$whatsapp_text = rawurlencode('Hola Blondor, quiero agendar una hora.');
?>

<?php section('styles'); ?>

<style>
    .bk-closed {
        max-width: 560px;
        min-height: 100vh;
        margin: 0 auto;
        display: flex;
        flex-direction: column;
        background: var(--bk-bg);
    }

    .bk-closed__top {
        background: var(--bk-blue);
        color: #fff;
        padding: calc(env(safe-area-inset-top, 0px) + 14px) 20px 64px;
        text-align: center;
    }

    .bk-closed__brand {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        color: #fff;
        text-decoration: none;
        font-family: var(--bk-display);
        font-size: 20px;
        letter-spacing: 0.18em;
    }

    .bk-closed__brand img {
        width: 34px;
        height: 34px;
    }

    .bk-closed__card {
        margin: -44px 16px 0;
        padding: 8px 22px 26px;
        border-radius: 24px;
        background: var(--bk-surface);
        box-shadow: 0 12px 32px rgba(1, 82, 136, 0.12);
        text-align: center;
    }

    .bk-closed__art {
        display: block;
        width: 240px;
        max-width: 100%;
        height: auto;
        margin: 0 auto;
    }

    .bk-closed__art .bk-closed__drop {
        animation: bk-closed-rain 1.8s ease-in infinite;
    }

    .bk-closed__art .bk-closed__drop:nth-of-type(2) {
        animation-delay: 0.6s;
    }

    .bk-closed__art .bk-closed__drop:nth-of-type(3) {
        animation-delay: 1.2s;
    }

    @keyframes bk-closed-rain {
        0% { transform: translateY(-4px); opacity: 0; }
        30% { opacity: 1; }
        100% { transform: translateY(12px); opacity: 0; }
    }

    @media (prefers-reduced-motion: reduce) {
        .bk-closed__art .bk-closed__drop {
            animation: none;
        }
    }

    .bk-closed__eyebrow {
        margin: 4px 0 6px;
        font-size: 13px;
        font-weight: 800;
        letter-spacing: 0.12em;
        text-transform: uppercase;
        color: var(--bk-muted);
    }

    .bk-closed h1 {
        margin: 0 0 12px;
        font-family: var(--bk-display);
        font-size: 28px;
        font-weight: 400;
        line-height: 1.2;
        letter-spacing: normal;
        text-transform: none;
        color: var(--bk-blue-dark);
    }

    .bk-closed__text {
        margin: 0 auto 22px;
        max-width: 36ch;
        font-size: 16px;
        color: var(--bk-ink-2);
    }

    .bk-closed__text p {
        margin: 0 0 8px;
        text-align: inherit !important;
    }

    .bk-closed__wa {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        min-height: 56px;
        border-radius: 16px;
        background: #25d366;
        color: #08361a;
        font-size: 17px;
        font-weight: 800;
        text-decoration: none;
    }

    .bk-closed__wa:hover,
    .bk-closed__wa:focus-visible {
        background: #1fbe5b;
        color: #08361a;
    }

    .bk-closed__wa svg {
        width: 24px;
        height: 24px;
        fill: currentColor;
    }

    .bk-closed__site {
        display: inline-block;
        margin-top: 16px;
        color: var(--bk-blue);
        font-weight: 700;
        text-decoration: none;
    }

    .bk-closed__foot {
        margin: auto 0 0;
        padding: 28px 20px calc(env(safe-area-inset-bottom, 0px) + 24px);
        text-align: center;
        font-size: 13px;
        color: var(--bk-muted);
    }
</style>

<?php end_section('styles'); ?>

<?php section('content'); ?>

<div class="bk-closed">
    <header class="bk-closed__top">
        <a class="bk-closed__brand" href="https://blondor.cl" aria-label="Blondor">
            <img src="<?= asset_url('assets/img/blondor-mark.png') ?>" alt="">
            <span>BLONDOR</span>
        </a>
    </header>

    <main class="bk-closed__card">
        <svg class="bk-closed__art" viewBox="0 0 240 190" role="img" aria-label="Cartel de cerrado bajo una nubecita de lluvia">
            <circle cx="120" cy="104" r="80" fill="#fffce9"/>

            <!-- Nubecita con lluvia -->
            <g fill="#dbe8f3">
                <circle cx="168" cy="44" r="13"/>
                <circle cx="186" cy="37" r="17"/>
                <circle cx="204" cy="46" r="12"/>
                <rect x="160" y="44" width="52" height="15" rx="7.5"/>
            </g>
            <g stroke="#7fb0d6" stroke-width="3" stroke-linecap="round">
                <line class="bk-closed__drop" x1="172" y1="68" x2="170" y2="75"/>
                <line class="bk-closed__drop" x1="188" y1="68" x2="186" y2="75"/>
                <line class="bk-closed__drop" x1="204" y1="68" x2="202" y2="75"/>
            </g>

            <!-- Cartel colgando -->
            <circle cx="112" cy="34" r="4" fill="#015288"/>
            <path d="M112 34 L72 84 M112 34 L154 80" stroke="#015288" stroke-width="2.5" fill="none" stroke-linecap="round"/>
            <g transform="rotate(-6 112 116)">
                <rect x="50" y="80" width="124" height="74" rx="14" fill="#fff" stroke="#015288" stroke-width="3.5"/>
                <circle cx="72" cy="86" r="3" fill="#015288"/>
                <circle cx="152" cy="86" r="3" fill="#015288"/>
                <text x="112" y="114" text-anchor="middle" font-family="Marcellus, Georgia, serif" font-size="18"
                      letter-spacing="1.5" fill="#003366">CERRADO</text>
                <!-- Carita triste -->
                <circle cx="102" cy="128" r="2.6" fill="#003366"/>
                <circle cx="122" cy="128" r="2.6" fill="#003366"/>
                <path d="M101 142 Q112 134 123 142" stroke="#003366" stroke-width="2.6" fill="none" stroke-linecap="round"/>
                <path d="M127 131 q2 4 0 6 q-2 -2 0 -6z" fill="#7fb0d6"/>
            </g>
        </svg>

        <p class="bk-closed__eyebrow">Agenda online</p>
        <h1>Por ahora no estamos tomando reservas online</h1>

        <div class="bk-closed__text">
            <?= vars('message_text') ?: '<p>Escríbenos y te ayudamos a encontrar tu hora.</p>' ?>
        </div>

        <a class="bk-closed__wa" href="https://wa.me/<?= $whatsapp ?>?text=<?= $whatsapp_text ?>" target="_blank" rel="noopener">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.1l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.3-.4.3-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.3-.2-.5-.3z"/></svg>
            Escríbenos por WhatsApp
        </a>

        <a class="bk-closed__site" href="https://blondor.cl">Ir a blondor.cl</a>
    </main>

    <p class="bk-closed__foot">Av. Apoquindo 4900, local 53, Las Condes</p>
</div>

<?php end_section('content'); ?>
