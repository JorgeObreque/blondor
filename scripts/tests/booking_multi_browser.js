/* ----------------------------------------------------------------------------
 * Blondor - Prueba de navegador de una visita con varios servicios (solo local).
 *
 * Recorre: link de la promo (?service=62) → «Agregar otro servicio» → botox (pide el largo) → desglose con 10% →
 * hora → datos → paso de pago con las líneas que calculó el servidor. No llega a Webpay: suelta la hora al final.
 *
 * Requiere multi_service_online = 1 en la base local, la promo 62 con is_promo = 1 y el botox (25) con precio por largo.
 *
 * Uso:
 *   node scripts/tests/booking_multi_browser.js [http://localhost:8088] [carpeta de capturas]
 * ---------------------------------------------------------------------------- */

const puppeteer = require(process.env.PUPPETEER_CORE || 'puppeteer-core');

const BASE_URL = process.argv[2] || 'http://localhost:8088';
const SHOTS = process.argv[3] || null;
const parsedBase = new URL(BASE_URL);
if (parsedBase.protocol !== 'http:' || !['localhost', '127.0.0.1'].includes(parsedBase.hostname) || parsedBase.port !== '8088') {
    throw new Error('Estas pruebas solo admiten HTTP local en el puerto 8088.');
}
const CHROME = process.env.CHROME_PATH || '/usr/bin/google-chrome';
const PROMO_ID = Number(process.env.PROMO_ID || 62);
const EXTRA_NAME = process.env.EXTRA_NAME || 'botox capilar';

let passed = 0;
const failed = [];

function check(condition, message) {
    if (condition) {
        passed += 1;
        console.log('ok   ' + message);
    } else {
        failed.push(message);
        console.log('FAIL ' + message);
    }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const money = (text) => Number(String(text).replace(/[^\d]/g, '')) || 0;

async function shot(page, name) {
    if (SHOTS) {
        await page.screenshot({path: SHOTS + '/' + name + '.png', fullPage: true});
    }
}

async function text(page, selector) {
    return page.$eval(selector, (item) => item.textContent.replace(/\s+/g, ' ').trim()).catch(() => '');
}

async function main() {
    const browser = await puppeteer.launch({
        executablePath: CHROME,
        headless: 'new',
        args: ['--no-sandbox', '--disable-dev-shm-usage'],
    });

    const page = await browser.newPage();
    const errors = [];

    await page.setViewport({width: 420, height: 900});

    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(message.text());
            console.log('     (consola) ' + message.text());
        }
    });
    page.on('pageerror', (error) => {
        errors.push(error.message);
        console.log('     (error) ' + error.message);
    });

    try {
        // 1. El link de la promo cae en el paso de hora, con el botón para agregar otro servicio.
        await page.goto(BASE_URL + '/index.php/booking?service=' + PROMO_ID, {waitUntil: 'networkidle2'});
        await page.waitForSelector('.bk-step[data-step="time"]:not([hidden])', {timeout: 15000});
        await page.waitForSelector('#bk-bar-add', {visible: true, timeout: 10000});
        check(true, 'el link de la promo muestra «Agregar servicio» junto a «Continuar»');
        await page.waitForFunction(() => document.querySelectorAll('#bk-slots .bk-slot').length > 0, {timeout: 30000});
        const singleHours = await page.$$eval('#bk-slots .bk-slot', (items) => items.map((item) => item.dataset.time));
        const singleDay = await page.$eval('.bk-day[aria-checked="true"]', (item) => item.dataset.date);
        await shot(page, '1-promo');

        // 2. Agregar el botox: la hoja lista los servicios con −10% y el botox pide el largo.
        await page.click('#bk-bar-add');
        await page.waitForSelector('#bk-add-sheet:not([hidden]) [data-add]', {timeout: 5000});
        const offTags = await page.$$eval('#bk-add-list .bk-svc__off', (items) => items.length);
        check(offTags > 0, 'la hoja muestra servicios con −10% (' + offTags + ')');
        await shot(page, '2-add-sheet');

        await page.type('#bk-add-search', EXTRA_NAME);
        await sleep(200);
        const added = await page.evaluate((name) => {
            const button = Array.from(document.querySelectorAll('#bk-add-list [data-add]')).find((item) =>
                item.textContent.toLowerCase().includes(name),
            );
            button?.click();
            return Boolean(button);
        }, EXTRA_NAME);
        check(added, 'se agrega ' + EXTRA_NAME);

        await page.waitForSelector('#bk-length-sheet:not([hidden]) [data-length]', {timeout: 5000});
        check(true, 'el servicio por largo pide el largo');
        await shot(page, '3-length');
        await page.click('#bk-length-sheet [data-length="medium"]');
        await sleep(300);

        // 3. El desglose: 2 líneas, la promo sin descuento, el botox con 10%.
        const lines = await page.$$eval('#bk-visit .bk-visit__line', (items) =>
            items.map((item) => item.textContent.replace(/\s+/g, ' ').trim()),
        );
        console.log('     líneas: ' + JSON.stringify(lines));
        check(lines.length === 2, 'la visita muestra 2 servicios');
        check(!/\$[\d.]+ \$/.test(lines[0]), 'la promo conserva su precio (sin tachado)');
        check(Boolean(await page.$('#bk-visit .bk-visit__line:nth-child(2) s')), 'el botox muestra su precio normal tachado');
        const discount = await text(page, '#bk-visit .bk-visit__discount');
        const total = await text(page, '#bk-visit .bk-visit__total');
        console.log('     ' + discount + ' | ' + total);
        check(/10% dcto\. por 2 servicios/.test(discount), 'el desglose muestra el 10% dcto.');

        await page.waitForFunction(() => document.querySelectorAll('#bk-slots .bk-slot').length > 0, {timeout: 30000});
        const visitHours = await page.$$eval('#bk-slots .bk-slot', (items) => items.map((item) => item.dataset.time));
        const visitDay = await page.$eval('.bk-day[aria-checked="true"]', (item) => item.dataset.date);
        if (visitDay === singleDay) {
            check(
                visitHours[visitHours.length - 1] < singleHours[singleHours.length - 1],
                'la última hora de la visita (' + visitHours[visitHours.length - 1] + ') es antes que la de la promo sola (' +
                    singleHours[singleHours.length - 1] + ')',
            );
        }
        await shot(page, '4-visit');

        // 4. Hora y datos.
        await page.evaluate(() => document.querySelector('#bk-slots .bk-slot').click());
        await sleep(300);
        const bar = await text(page, '#bk-bar-text');
        check(/Ahorras/.test(bar), 'la barra muestra el ahorro: ' + bar);
        await page.click('#bk-next');
        await page.waitForSelector('.bk-step[data-step="details"]:not([hidden])', {timeout: 15000});
        const summaryLines = await page.$$eval('#bk-summary .bk-visit__line', (items) => items.length);
        check(summaryLines === 2, 'el resumen muestra los 2 servicios');
        const summaryTime = await text(page, '#bk-summary .bk-summary__facts li:first-child');
        check(/^Más de /.test(summaryTime), 'la duración de la visita es «Más de …» (el servicio más largo): ' + summaryTime);
        const summaryTotal = await text(page, '#bk-summary .bk-visit__total');

        await page.type('#first-name', 'Prueba');
        await page.type('#last-name', 'Visita');
        await page.type('#email', 'zzmulti_' + Date.now() + '@blondor.test');
        await page.type('#phone-number', '900000005');
        for (const selector of ['#accept-to-terms-and-conditions', '#accept-to-privacy-policy']) {
            const box = await page.$(selector);
            if (box) {
                await box.click();
            }
        }
        await shot(page, '5-details');

        // 5. El pago: las líneas y el total que calculó el servidor coinciden con la vista previa.
        await page.click('#bk-next');
        await page.waitForSelector('.bk-step[data-step="payment"]:not([hidden])', {timeout: 20000});
        const paymentLines = await page.$$eval('#bk-payment .bk-visit__line', (items) => items.length);
        check(paymentLines === 2, 'el paso de pago muestra las 2 líneas del servidor');
        const paymentTotal = await text(page, '#bk-payment .bk-visit__total');
        check(money(paymentTotal) === money(summaryTotal), 'el total del servidor (' + paymentTotal + ') = vista previa (' + summaryTotal + ')');
        const options = await page.$$eval('#bk-payment .bk-option', (items) => items.map((item) => item.textContent.replace(/\s+/g, ' ').trim()));
        console.log('     opciones: ' + JSON.stringify(options));
        check(options.some((option) => money(option.split('$')[1]) === money(paymentTotal) || option.includes(paymentTotal.replace('Total ', ''))), 'el pago completo es el total con descuento');
        await shot(page, '6-payment');

        // Suelta la hora.
        await page.goBack();
        await sleep(800);

        check(!errors.length, 'sin errores de JavaScript');
    } catch (error) {
        failed.push(error.message);
        console.log('FAIL ' + error.message);
        await shot(page, 'error');
    } finally {
        await browser.close();
    }

    console.log('\n' + passed + ' ok, ' + failed.length + ' con error');
    process.exit(failed.length ? 1 : 0);
}

main();
