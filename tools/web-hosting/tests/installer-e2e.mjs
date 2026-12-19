import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { request } from 'node:https';

// Run against an unused site extracted from stasis-install.zip with the test certificate.
// Pass the owner code read in the hosting file manager via standard input.
const [fixtureFile] = process.argv.slice(2);
const fixture = JSON.parse(readFileSync(fixtureFile, 'utf8'));
const code = readFileSync(0, 'utf8').trim();
const ca = readFileSync(fixture.ca);
const entry = '/stasis-setup.php';
const cookies = new Map();

function http(path, fields, jar = cookies) {
    return new Promise((resolve, reject) => {
        const headers = { host: fixture.domain, cookie: [...jar.values()].join('; ') };
        const body = fields === undefined ? null : new URLSearchParams(fields).toString();
        if (body !== null) {
            headers['content-type'] = 'application/x-www-form-urlencoded';
            headers['content-length'] = Buffer.byteLength(body);
        }
        const req = request({
            hostname: '127.0.0.1', port: fixture.port, path, headers, ca,
            servername: fixture.domain, method: body === null ? 'GET' : 'POST',
        }, res => {
            const chunks = [];
            for (const header of res.headers['set-cookie'] ?? []) {
                const value = header.split(';')[0];
                jar.set(value.split('=')[0], value);
            }
            res.on('data', chunk => chunks.push(chunk));
            res.on('end', () => resolve({
                status: res.statusCode,
                headers: res.headers,
                body: Buffer.concat(chunks).toString('utf8'),
            }));
        });
        req.setTimeout(60_000, () => req.destroy(new Error('Request timed out.')));
        req.on('error', reject);
        req.end(body);
    });
}

function csrf(page) {
    return page.body.match(/name="csrf" value="([a-f0-9]{64})"/)?.[1];
}

async function submit(page, action, fields = {}, jar = cookies) {
    assert.ok(csrf(page));
    const post = await http(entry, { csrf: csrf(page), action, ...fields }, jar);
    assert.equal(post.status, 303, action + ' POST');
    assert.equal(post.headers.location, entry);
    return http(entry, undefined, jar);
}

let page = await http(entry);
assert.equal(page.status, 200);
assert.ok(page.body.includes('setup-code.txt'));
assert.ok(!page.body.includes('Расширения PHP'));
assert.doesNotMatch(page.body, new RegExp(code));
assert.match(page.headers['set-cookie'][0], /secure; httponly; samesite=strict/i);
assert.equal((await http('/stasis-setup/private/setup-code.txt')).status, 404);
assert.equal((await http(entry, { action: 'unlock', code })).status, 403);
page = await submit(page, 'unlock', { code: 'invalid-code' });
assert.match(page.body, /Код не подошёл/);
page = await submit(page, 'unlock', { code });
assert.match(page.body, /Расширения PHP/);
const otherSession = new Map();
const otherPage = await http(entry, undefined, otherSession);
assert.match((await submit(otherPage, 'unlock', { code }, otherSession)).body, /Код не подошёл/);
page = await submit(page, 'check');

if (fixture.occupied) {
    page = await submit(page, 'database', { ...fixture.database, database: fixture.occupied });
    assert.match(page.body, /В базе уже есть объекты/);
}
page = await submit(page, 'database', { ...fixture.database, password: 'bad-password' });
assert.match(page.body, /Подключение не удалось/);
assert.ok(!page.body.includes(fixture.database.password) && !page.body.includes('bad-password'));

page = await submit(page, 'database', fixture.database);
assert.match(page.body, /name="passwordConfirm"/);
page = await submit(page, 'install', { ...fixture.account, passwordConfirm: 'different' });
assert.match(page.body, /Пароли не совпадают/);
page = await submit(page, 'install', { ...fixture.account, passwordConfirm: fixture.account.password });
if (!page.body.includes('Открыть трекер')) {
    const errors = [...page.body.matchAll(/<li>([^<]+)<\/li>|class="field-error"[^>]*>([^<]+)/g)]
        .map(match => match[1] ?? match[2]).join('\n');
    throw new Error('Installation did not complete.\n' + errors);
}
assert.equal((await http(entry, undefined, new Map())).status, 404);
assert.equal((await http(entry, { csrf: csrf(page) ?? '', action: 'install' }, new Map())).status, 404);

const home = await http('/');
assert.equal(home.status, 200);
assert.match(home.body, /assets\/index-/);
assert.equal(JSON.parse((await http('/api/health')).body).status, 'ok');

const tokens = JSON.parse((await http('/api/auth/csrf')).body);
const login = await http('/api/auth/login', {
    login: fixture.account.login, password: fixture.account.password, _csrf_token: tokens.login,
});
assert.equal(login.status, 200);
assert.equal(JSON.parse(login.body).login, fixture.account.login);
assert.equal(JSON.parse((await http('/api/auth/me')).body).login, fixture.account.login);
console.log(fixture.database.driver + ': ZIP, HTTPS, installation guard, validation, application and sign-in passed.');
