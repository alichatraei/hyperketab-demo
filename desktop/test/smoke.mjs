// Windows check (CI): the app (run with `electron . --remote-debugging-port=9222`, HK_URL = the demo web app)
// shows the web app instead of the install page, keeps new windows out, and hides itself while "secure" is on.
// node test/smoke.mjs <step>   steps: page | popup | secure-on | secure-off
const step = process.argv[2];
const list = async () => (await (await fetch('http://127.0.0.1:9222/json')).json()).filter((t) => t.type === 'page');
const page = (await list()).find((t) => !t.url.startsWith('devtools:'));
const ws = new WebSocket(page.webSocketDebuggerUrl);
let id = 0; const wait = new Map();
ws.onmessage = (e) => { const m = JSON.parse(e.data); if (m.id && wait.has(m.id)) wait.get(m.id)(m); };
await new Promise((r) => (ws.onopen = r));
const run = (expression) => new Promise((r) => { const n = ++id; wait.set(n, r); ws.send(JSON.stringify({ id: n, method: 'Runtime.evaluate', params: { expression, returnByValue: true, awaitPromise: true } })); })
  .then((m) => m.result?.result?.value);
const fail = (msg) => { console.error('FAIL', msg); process.exit(1); };

if (step === 'page') {
  const info = await run(`({ desktop: window.hkDesktop && { platform: hkDesktop.platform, version: hkDesktop.version }, text: document.body.innerText.slice(0, 400), url: location.href })`);
  console.log(JSON.stringify(info, null, 1));
  if (!info.desktop || info.desktop.platform !== 'win32') fail('window.hkDesktop missing');
  if (info.text.includes('روی گوشی باز کنید') || info.text.includes('روی ویندوز نصب کنید')) fail('install page shown instead of the app');
  if (!info.text.includes('هایپر')) fail('the web app did not render');
} else if (step === 'popup') {
  const before = (await list()).length;
  await run(`window.open('https://example.com/', '_blank'); 1`);
  await new Promise((r) => setTimeout(r, 2000));
  const after = await list();
  console.log('windows before/after', before, after.length, after.map((t) => t.url));
  if (after.length !== before) fail('window.open opened a window inside the app');
} else if (step === 'secure-on' || step === 'secure-off') {
  await run(`window.hkDesktop.secure(${step === 'secure-on'}); 1`);
  await new Promise((r) => setTimeout(r, 1500));
  console.log(step, 'sent');
}
ws.close();
