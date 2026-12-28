// Run with PHP and a locally installed jsdom module. No PBX or network is used.
'use strict';
const {JSDOM} = require(process.env.JSDOM_MODULE || 'jsdom');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const admin = readFileSync(path.join(root, 'app/pbx_setup/admin.js'), 'utf8');
const script = readFileSync(path.join(root, 'app/pbx_setup/trunk-diagnostics.js'), 'utf8');
const domain = 'd88a214a-417b-4d22-afd9-c93a6b2ac384';
const gateway = 'e2258e10-3047-4cb1-b83d-9b845b1c233d';
const endpoint = 'https://pbx.example.invalid/app/pbx_setup/trunk-diagnostics.php';
function markup(role) {
    return execFileSync('php', ['-r', `
        require 'resources/classes/token.php';
        function is_uuid($value) { return $value === '${gateway}'; }
        function permission_exists($name) { return $name === 'gateway_edit' && $GLOBALS['argv'][1] !== 'denied'; }
        if (str_starts_with($argv[1], 'staff')) {
            $full = ['sentinel' => true];
            $access = new class {
                function owner(){ return false; }
                function permits($permission, $key, $config, $all) {
                    return $GLOBALS['argv'][1] === 'staff' && $permission === 'providers' && $key === '1000' &&
                           !empty($config['sentinel']) && $all === true;
                }
            };
        }
        $_SESSION = ['domain_uuid'=>'${domain}'];
        $admin = new stdClass;
        $key='1000'; $view='voice';
        $row=['name'=>'Provider <a>','gateway_uuid'=>'${gateway}'];
        $readiness=['trunks'=>[$key=>['tone'=>'neutral','status'=>'Checking','next_step'=>'Reading saved state.']]];
        $e = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        require 'app/pbx_setup/trunk-diagnostics-panel.php';
    `, role], {encoding:'utf8', cwd:root});
}
assert.equal(markup('denied'), '');
assert.equal(markup('staff-denied'), '');
assert.match(markup('staff'), /data-trunk-diagnostics/);
const html = markup('owner') + '<form><input name="host" value="unsaved"><input type="password" value="test-only"></form>';
const settle = () => new Promise(resolve => setImmediate(resolve));
const answer = {
    domain_uuid:domain, gateway_uuid:gateway,
    checked_at:'2026-01-01T12:01:03+02:00',
    status:'No reply', tone:'error', message:'Registration timed out.', next_step:'Confirm the registrar.',
    details:[{label:'Transport',value:'UDP'}],
    events:[{at:'2026-01-01T10:00:00Z',tone:'error',message:'No response <img src=x>'}],
    token:{name:'b'.repeat(64),hash:'c'.repeat(64)}
};
async function run() {
    const {window:w} = new JSDOM(html, {url:endpoint,runScripts:'outside-only',pretendToBeVisual:true});
    const doc = w.document;
    const q = selector => doc.querySelector(selector);
    const timers = new Map(), requests = [];
    let id=0, data=answer, status=200;
    w.setTimeout = (fn,ms) => { timers.set(++id, {fn,ms}); return id; };
    w.clearTimeout = key => timers.delete(key);
    async function tick(delay) {
        const entry = [...timers.entries()].find(([,t]) => t.ms === delay);
        assert.ok(entry, 'No timer for '+delay);
        timers.delete(entry[0]);
        entry[1].fn();
        await settle();
    }
    w.fetch = async (url, options) => {
        requests.push({url, options});
        return {ok:status===200, status, json:async()=>data};
    };
    w.eval(admin);
    w.eval(script);
    await settle();
    const check=q('[data-provider-check]'), pause=q('[data-trunk-pause]'), log=q('[data-trunk-log]');
    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, endpoint);
    const opts = requests[0].options;
    assert.equal(opts.credentials, 'same-origin');
    assert.equal(opts.method, 'POST');
    assert.equal(opts.body.get('action'), 'status');
    assert.equal(opts.body.get('gateway_uuid'), gateway);
    assert.equal(opts.body.get('domain_uuid'), domain);
    assert.equal(opts.body.get('trunk'), '1000');
    assert.equal(opts.body.size, 5);
    assert.equal(q('[data-trunk-status]').textContent, answer.status);
    assert.equal(q('[data-trunk-message]').textContent, answer.message);
    assert.equal(q('[data-trunk-next]').textContent, answer.next_step);
    assert.equal(q('[data-trunk-details] dd').textContent, 'UDP');
    assert.match(q('[data-trunk-sync]').textContent, /10:01:03 UTC/);
    assert.equal(q('a,img'), null);
    assert.equal(q('[data-trunk-events] span').textContent, answer.events[0].message);

    log.open=false;
    check.click();
    assert.ok(check.disabled);
    assert.ok(![...timers.values()].some(t=>t.ms===15000), 'Cooldown must wait for the server result');
    await settle();
    assert.equal(requests[1].options.body.get('action'), 'check');
    assert.equal(requests[1].options.body.get(answer.token.name), answer.token.hash);
    assert.doesNotMatch(requests[1].options.body.toString(), /test-only|unsaved/);
    assert.equal(q('[name=host]').value, 'unsaved');
    assert.equal(q('[type=password]').value, 'test-only');
    assert.ok(check.disabled);
    check.click();
    assert.equal(requests.length, 2);
    data={...answer,tone:'ok',status:'Registered',events:[]};
    await tick(5000);
    assert.equal(q('[data-trunk-status]').textContent, 'Registered');
    assert.ok(!q('[data-trunk-empty]').hidden && !log.open);
    assert.ok(check.disabled);
    await tick(15000);
    assert.ok(!check.disabled);
    pause.click();
    assert.equal(timers.size,0);
    pause.click();
    await settle();
    assert.equal(requests.length,4);
    Object.defineProperty(doc,'hidden',{value:true,configurable:true});
    doc.dispatchEvent(new w.Event('visibilitychange'));
    assert.equal(timers.size,0);
    Object.defineProperty(doc,'hidden',{value:false});
    status=503;
    doc.dispatchEvent(new w.Event('visibilitychange'));
    await settle();
    assert.ok(!q('[data-trunk-notice]').hidden);
    status=200;
    await tick(10000);
    assert.equal(q('[data-trunk-status]').textContent, 'Registered');
    data={...answer,domain_uuid:'another-pbx', status:'foreign status'};
    await tick(5000);
    assert.ok(check.disabled && pause.disabled && log.hidden);
    assert.doesNotMatch(doc.body.textContent,/foreign status/);
    assert.equal(timers.size,0);
    w.close();
    for (const denial of [401,403,404,409,'opaqueredirect','changed-gateway']) {
        const {window:page} = new JSDOM(html, {url:endpoint,runScripts:'outside-only',pretendToBeVisual:true});
        let attempts=0;
        page.fetch = async () => {
            attempts++;
            if (attempts === 1) return {ok:true, status:200, json:async()=>answer};
            if (denial==='changed-gateway') {
                return {ok:true, status:200, json:async()=>({...answer,gateway_uuid:'another-gateway'})};
            }
            return {ok:false, status:denial, type:denial};
        };
        page.eval(admin);
        page.eval(script);
        await settle();
        const panel=page.document.querySelector('[data-trunk-diagnostics]');
        assert.equal(panel.querySelectorAll('li').length,1);
        panel.querySelector('[data-provider-check]').click();
        await settle();
        assert.equal(panel.querySelectorAll('li').length,0);
        assert.ok(panel.querySelector('[data-trunk-pause]').disabled);
        assert.ok(panel.querySelector('[data-provider-check]').disabled);
        assert.match(panel.querySelector('[data-trunk-sync]').textContent,/Stopped/);
        page.document.dispatchEvent(new page.Event('visibilitychange'));
        await settle();
        assert.equal(attempts,2);
        page.close();
    }
    console.log('Trunk diagnostics UI passed permission, CSRF, saved-only checks, log rendering, refresh, pause, backoff, session, gateway and PBX switch tests.');
}
run().catch(error=>{console.error(error);process.exitCode=1;});
