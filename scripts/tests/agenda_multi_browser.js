/* ----------------------------------------------------------------------------
 * Blondor - Prueba de navegador de las visitas con varios servicios en la agenda del equipo (solo local).
 *
 * Crea un usuario administrador temporal, entra a /agenda y:
 *   1. agenda una visita corte mujer + botox (largo mediano) con una clienta nueva de prueba;
 *   2. abre la cita: se ven los dos servicios con el 10% y «+ Agregar servicio»;
 *   3. agrega un tercer servicio desde la cita, lo quita y lo vuelve a agregar, y guarda;
 *   4. revisa que la cita quedó con 3 servicios y sin pasar a «Reagendado».
 * Al final borra la cita, la clienta y el usuario temporal. No envía pagos.
 *
 * Uso:
 *   node scripts/tests/agenda_multi_browser.js [http://localhost:8088] [carpeta de capturas]
 * ---------------------------------------------------------------------------- */

const {execFileSync} = require('child_process');
const crypto = require('crypto');
const path = require('path');
const puppeteer = require(process.env.PUPPETEER_CORE || 'puppeteer-core');

const BASE_URL = process.argv[2] || 'http://localhost:8088';
const SHOTS = process.argv[3] || null;
const parsedBase = new URL(BASE_URL);
if (parsedBase.protocol !== 'http:' || !['localhost', '127.0.0.1'].includes(parsedBase.hostname) || parsedBase.port !== '8088') {
    throw new Error('Estas pruebas solo admiten HTTP local en el puerto 8088.');
}
const CHROME = process.env.CHROME_PATH || '/usr/bin/google-chrome';
const ROOT = path.resolve(__dirname, '../..');
const MAIN = Number(process.env.MAIN_ID || 10); // corte mujer (precio por largo)
const EXTRA = Number(process.env.EXTRA_ID || 25); // botox capilar (precio por largo)
const THIRD = Number(process.env.THIRD_ID || 29); // masaje ampolla (precio fijo; un segundo corte no se permite)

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

/**
 * PHP inside the app container, only against the local database.
 */
function php(code) {
    const script = `<?php
require 'config.php';
if (Config::DB_HOST !== 'db' || Config::DB_NAME !== 'agenda' || Config::WEBPAY_ENVIRONMENT !== 'integration') { exit(1); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(Config::DB_HOST, Config::DB_USERNAME, Config::DB_PASSWORD, Config::DB_NAME);
$db->set_charset('utf8mb4');
` + code;

    return execFileSync('docker', ['compose', 'exec', '-T', 'app', 'php'], {cwd: ROOT, input: script}).toString();
}

/**
 * Open the category tab that lists a service (each tab re-renders the list).
 */
async function showService(page, id) {
    const selector = `#agenda-wizard [data-service-id="${id}"]`;
    const tabs = await page.$$eval('#agenda-wizard [data-category-id]', (items) => items.length);

    for (let index = 0; index <= tabs; index++) {
        if (await page.$(selector)) {
            return true;
        }

        if (index < tabs) {
            await page.evaluate((i) => document.querySelectorAll('#agenda-wizard [data-category-id]')[i].click(), index);
            await sleep(150);
        }
    }

    return false;
}

async function shot(page, name) {
    if (SHOTS) {
        await page.screenshot({path: SHOTS + '/agenda-' + name + '.png'});
    }
}

async function main() {
    const credentials = {username: 'zz_agenda_multi_' + Date.now(), password: crypto.randomBytes(18).toString('base64url')};
    const encoded = Buffer.from(JSON.stringify(credentials)).toString('base64');
    const userId = Number(php(`
$input = json_decode(base64_decode('${encoded}'), true);
$db->query("INSERT INTO ea_users (first_name,last_name,email,id_roles,timezone,language) VALUES ('zz_test_agenda_multi','Test','" . $input['username'] . "@blondor.test',1,'America/Santiago','spanish')");
$id = $db->insert_id; $salt = bin2hex(random_bytes(32));
$half = (int) (strlen($salt) / 2); $hash = hash('sha256', substr($salt, 0, $half) . $input['password'] . substr($salt, $half));
for ($i = 0; $i < 100000; $i++) { $hash = hash('sha256', $hash); }
$stmt = $db->prepare("INSERT INTO ea_user_settings(id_users,username,password,salt,notifications,google_sync,caldav_sync) VALUES (?,?,?,?,'0',0,0)");
$stmt->bind_param('isss', $id, $input['username'], $hash, $salt); $stmt->execute(); echo $id;`));

    const browser = await puppeteer.launch({executablePath: CHROME, headless: 'new', args: ['--no-sandbox', '--disable-dev-shm-usage']});
    const page = await browser.newPage();
    const errors = [];
    let appointment = null;

    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewport({width: 420, height: 900});

    try {
        await page.goto(BASE_URL + '/index.php/login', {waitUntil: 'networkidle2'});
        await page.type('#username', credentials.username);
        await page.type('#password', credentials.password);
        await Promise.all([page.waitForNavigation({waitUntil: 'networkidle2'}).catch(() => null), page.click('#login')]);
        await page.goto(BASE_URL + '/index.php/agenda', {waitUntil: 'networkidle2'});
        check(await page.$('#agenda-page'), 'entra a la agenda');

        // 1. Una visita de dos servicios con el largo mediano, en la primera hora libre de un día que viene.
        const result = await page.evaluate(
            async ({main, extra}) => {
                const providerId = vars('agenda_providers').find((item) => item.services.includes(main) && item.services.includes(extra)).id;

                for (let offset = 12; offset < 40; offset++) {
                    const day = new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);
                    const hours = (await App.Http.Agenda.availableHours(day, main, providerId, null, 'medium', [main, extra])).hours;

                    if (hours.length) {
                        const saved = await App.Http.Agenda.save(
                            {id: '', provider_id: providerId, service_id: main, services: [main, extra], hair_length: 'medium', start: day + ' ' + hours[0], notes: 'prueba zz_test'},
                            {first_name: 'zz_test_visita', last_name: 'Agenda', phone_number: '+5690' + String(Date.now()).slice(-7)},
                            'zz' + Date.now(),
                            {},
                        );

                        return {providerId, saved, hours: hours.length};
                    }
                }

                return null;
            },
            {main: MAIN, extra: EXTRA},
        );

        appointment = result && result.saved && result.saved.appointment;
        check(Boolean(appointment), 'el equipo agenda una visita de 2 servicios');
        check(appointment.services.length === 2, 'la cita trae sus 2 servicios: ' + appointment.service_name);
        check(appointment.discount > 0, 'con el 10% dcto. (−$' + appointment.discount + ')');
        check(/ \+ /.test(appointment.service_name), 'y el nombre de la visita');

        // 2. La cita abierta muestra los servicios y «Agregar servicio».
        const date = appointment.start.slice(0, 10);
        await page.goto(`${BASE_URL}/index.php/agenda?date=${date}&provider=${result.providerId}&appointment=${appointment.id}`, {waitUntil: 'networkidle2'});
        await page.waitForSelector('#detail-add-service', {visible: true, timeout: 10000});
        const lines = await page.$$eval('.detail-visit li', (items) => items.map((item) => item.innerText.replace(/\s+/g, ' ')));
        console.log('     ' + JSON.stringify(lines));
        check(lines.length === 3, 'el detalle muestra 2 servicios y el descuento');
        await shot(page, '1-detail');

        // 3. Agregar un tercer servicio desde la cita.
        await page.click('#detail-add-service');
        await page.waitForSelector('#agenda-wizard [data-service-id]', {visible: true, timeout: 10000});
        check(await showService(page, THIRD), 'el servicio a agregar aparece en su categoría');
        const addTitle = await page.$eval('#wizard-body h2', (item) => item.innerText);
        check(/Agregar otro servicio/.test(addTitle), 'se abre «Agregar otro servicio»');
        const chosenListed = await page.$$eval(`#wizard-body [data-service-id="${MAIN}"], #wizard-body [data-service-id="${EXTRA}"]`, (items) => items.length);
        check(chosenListed === 0, 'sin los servicios que ya tiene');
        await shot(page, '2-add');

        await page.click(`#agenda-wizard [data-service-id="${THIRD}"]`);
        await page.waitForSelector('.wizard-visit li', {visible: true});
        check((await page.$$('.wizard-visit li')).length === 3, 'la visita queda con 3 servicios');
        const totals = await page.$eval('.wizard-visit__totals', (item) => item.innerText.replace(/\s+/g, ' '));
        console.log('     ' + totals);
        check(/dcto\./.test(totals), 'con el descuento y el total');

        await page.click(`[data-remove-service="${THIRD}"]`);
        await sleep(200);
        check((await page.$$('.wizard-visit li')).length === 2, 'quitar un servicio lo saca de la visita');

        await page.click('#wizard-add-service');
        await page.waitForSelector(`#agenda-wizard [data-service-id]`, {visible: true});
        await showService(page, THIRD);
        await page.click(`#agenda-wizard [data-service-id="${THIRD}"]`);
        await page.waitForFunction(() => document.querySelectorAll('#wizard-hours [data-hour]').length > 0 || document.querySelector('#wizard-confirm'), {timeout: 15000});

        // La hora de la cita queda elegida si cabe; si no, la primera libre.
        if (!(await page.$('#wizard-confirm'))) {
            await page.click('#wizard-hours [data-hour]');
        }
        await page.waitForSelector('#wizard-confirm', {visible: true});
        await shot(page, '3-visit');
        await page.click('#wizard-confirm');
        await page.waitForFunction(() => /Cita actualizada/.test(document.querySelector('#agenda-toast')?.innerText || ''), {timeout: 15000});
        check(true, 'se guarda: «Cita actualizada»');

        // 4. La cita quedó con 3 servicios y su estado.
        const after = await page.evaluate(async (id) => (await App.Http.Agenda.record({appointment_id: id})).appointment, appointment.id);
        check(after.services.length === 3, 'la cita quedó con 3 servicios: ' + after.service_name);
        check(after.status === 'Agendado', 'agregar un servicio no la deja «Reagendado» (' + after.status + ')');
        check(after.price > appointment.price, 'y el total sube ($' + appointment.price + ' → $' + after.price + ')');

        // 5. /precios: la regla de las visitas y las promociones agrupadas por su marca.
        await page.goto(BASE_URL + '/index.php/precios', {waitUntil: 'networkidle2'});
        await page.waitForSelector('#prices-visit-form', {visible: true, timeout: 10000});
        const percent = await page.$eval('#visit-percent', (item) => Number(item.value));
        check(percent > 0, '/precios muestra el % dcto. de las visitas (' + percent + '%)');
        const promoGroup = await page.evaluate(() => {
            const title = Array.from(document.querySelectorAll('.prices-group__title')).find((item) => /Promociones/.test(item.textContent));
            return title ? title.closest('.prices-group').innerText.replace(/\s+/g, ' ').slice(0, 200) : '';
        });
        console.log('     ' + promoGroup);
        check(/promociones/i.test(promoGroup) && /balayage promo/i.test(promoGroup), 'las promociones marcadas (Balayage promo) van al grupo Promociones');
        await page.click('#prices-visit-form .prices-visit__save');
        await page.waitForFunction(() => /Visitas de varios servicios/.test(document.querySelector('#prices-toast')?.innerText || ''), {timeout: 10000});
        check(true, 'guardar la regla responde: ' + (await page.$eval('#prices-toast', (item) => item.innerText)));
        await shot(page, '4-prices');

        check(!errors.length, 'sin errores de JavaScript' + (errors.length ? ': ' + errors.join(' | ') : ''));
    } catch (error) {
        failed.push(error.message);
        console.log('FAIL ' + error.message);
        await shot(page, 'error');
    } finally {
        await browser.close();

        php(`
$ids = [];
$r = $db->query("SELECT id FROM ea_users WHERE first_name = 'zz_test_visita' AND last_name = 'Agenda'");
while ($row = $r->fetch_assoc()) { $ids[] = (int) $row['id']; }
foreach ($ids as $customer) {
    $db->query("DELETE l FROM ea_appointment_services l JOIN ea_appointments a ON a.id = l.id_appointments WHERE a.id_users_customer = $customer");
    $db->query("DELETE FROM ea_appointments WHERE id_users_customer = $customer");
    $db->query("DELETE FROM ea_users WHERE id = $customer");
}
$db->query('DELETE FROM ea_user_settings WHERE id_users = ${userId}');
$db->query('DELETE FROM ea_users WHERE id = ${userId}');`);
    }

    console.log('\n' + passed + ' ok, ' + failed.length + ' con error');
    process.exit(failed.length ? 1 : 0);
}

main();
