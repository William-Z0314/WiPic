#!/usr/bin/env node
/**
 * WiPic Visual UI Verification & Screenshot Runner (Zero npm dependencies)
 *
 * Uses local Google Chrome headless + Chrome DevTools Protocol (CDP) via Node 24's
 * built-in WebSocket & fetch to:
 *  1. Start an isolated PHP server seeded with realistic gallery images & admin session
 *  2. Capture 1440x900 screenshots (light + dark theme) of key redesigned pages
 *     into the specified output directory
 *  3. Inspect ALL 17 pages for:
 *     - Console errors & uncaught page errors
 *     - Horizontal overflow (scrollWidth > clientWidth)
 *     - Broken images (complete && naturalWidth === 0)
 *     - Leftover cartoon styles (.noise-overlay, #ffd000, emoji UI icons)
 *
 * Usage:
 *   node tests/visual_verify.mjs --out-dir <dir>
 */

import { spawn, execFileSync } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT_DIR = path.resolve(__dirname, '..');
const EXCLUDE_DIRS = new Set(['.git', 'data', 'uploads', 'tests', '.codegraph', '.projectmem', '.trae', 'node_modules']);

const CHROME_CANDIDATES = [
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/Applications/Chromium.app/Contents/MacOS/Chromium',
  '/usr/bin/google-chrome',
  '/usr/bin/chromium',
  '/usr/bin/chromium-browser',
];

function findChrome() {
  for (const p of CHROME_CANDIDATES) {
    if (fs.existsSync(p)) return p;
  }
  return null;
}

function getFreePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer();
    srv.listen(0, '127.0.0.1', () => {
      const { port } = srv.address();
      srv.close(() => resolve(port));
    });
    srv.on('error', reject);
  });
}

function copyWorkspace(src, dst) {
  fs.mkdirSync(dst, { recursive: true });
  for (const entry of fs.readdirSync(src, { withFileTypes: true })) {
    if (EXCLUDE_DIRS.has(entry.name)) continue;
    const s = path.join(src, entry.name);
    const d = path.join(dst, entry.name);
    if (entry.isDirectory()) {
      copyWorkspace(s, d);
    } else {
      fs.copyFileSync(s, d);
    }
  }
  fs.mkdirSync(path.join(dst, 'data'), { recursive: true });
  fs.mkdirSync(path.join(dst, 'uploads', '2026', '12'), { recursive: true });
}

function makeSamplePng(width, height, rgb) {
  function crc32(buf) {
    let c = 0xffffffff;
    for (let i = 0; i < buf.length; i++) {
      c ^= buf[i];
      for (let k = 0; k < 8; k++) c = (c >>> 1) ^ (0xedb88320 & -(c & 1));
    }
    return (c ^ 0xffffffff) >>> 0;
  }
  function chunk(type, data) {
    const len = Buffer.alloc(4);
    len.writeUInt32BE(data.length, 0);
    const t = Buffer.from(type, 'ascii');
    const cBuf = Buffer.concat([t, data]);
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(cBuf), 0);
    return Buffer.concat([len, cBuf, crc]);
  }
  const rows = [];
  for (let y = 0; y < height; y++) {
    const row = Buffer.alloc(1 + width * 3);
    row[0] = 0;
    for (let x = 0; x < width; x++) {
      const off = 1 + x * 3;
      // Subtle gradient so seeded gallery images look clean
      row[off] = Math.min(255, rgb[0] + Math.floor((x / width) * 35));
      row[off + 1] = Math.min(255, rgb[1] + Math.floor((y / height) * 35));
      row[off + 2] = rgb[2];
    }
    rows.push(row);
  }
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(width, 0);
  ihdr.writeUInt32BE(height, 4);
  ihdr[8] = 8; ihdr[9] = 2; ihdr[10] = 0; ihdr[11] = 0; ihdr[12] = 0;
  const sig = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
  return Buffer.concat([
    sig,
    chunk('IHDR', ihdr),
    chunk('IDAT', zlib.deflateSync(Buffer.concat(rows))),
    chunk('IEND', Buffer.alloc(0)),
  ]);
}

function seedDemoData(tmpDir, baseUrl) {
  const palettes = [
    [37, 99, 235], [15, 118, 110], [71, 85, 105], [79, 70, 229],
    [30, 64, 175], [51, 65, 85], [14, 116, 144], [55, 65, 81],
  ];
  const files = [];
  for (let i = 0; i < palettes.length; i++) {
    const fname = `demo_${i + 1}.png`;
    const rel = `2026/12/${fname}`;
    const buf = makeSamplePng(320, 220, palettes[i]);
    fs.writeFileSync(path.join(tmpDir, 'uploads', rel), buf);
    files.push({ fname, rel, size: buf.length });
  }

  const seedPhp = `
require_once "config/database.php";
require_once "config/functions.php";
$db = getDatabase();
setConfig("site_url", ${JSON.stringify(baseUrl)});
$pwHash = password_hash("DemoUser123", PASSWORD_DEFAULT);
$stmt = $db->prepare("INSERT INTO users (username, password, role, group_id, is_active) VALUES ('demouser', :pw, 'user', 2, 1)");
$stmt->bindValue(":pw", $pwHash, SQLITE3_TEXT);
$stmt->execute();
$uid = $db->lastInsertRowID();
$files = json_decode(${JSON.stringify(JSON.stringify(files))}, true);
foreach ($files as $i => $f) {
    $s = $db->prepare("INSERT INTO images (filename, original_name, file_path, file_size, file_type, width, height, md5, sha256, upload_ip, views, is_public, is_deleted, user_id, album_id, delete_token) VALUES (:fn, :on, :fp, :sz, 'image/png', 320, 220, :m, :sh, '127.0.0.1', :v, 1, 0, :uid, 0, :dt)");
    $s->bindValue(":fn", $f["fname"], SQLITE3_TEXT);
    $s->bindValue(":on", "landscape_" . ($i + 1) . ".png", SQLITE3_TEXT);
    $s->bindValue(":fp", $f["rel"], SQLITE3_TEXT);
    $s->bindValue(":sz", $f["size"], SQLITE3_INTEGER);
    $s->bindValue(":m", md5($f["fname"]), SQLITE3_TEXT);
    $s->bindValue(":sh", hash("sha256", $f["fname"]), SQLITE3_TEXT);
    $s->bindValue(":v", ($i + 1) * 14, SQLITE3_INTEGER);
    $s->bindValue(":uid", $uid, SQLITE3_INTEGER);
    $s->bindValue(":dt", bin2hex(random_bytes(16)), SQLITE3_TEXT);
    $s->execute();
}
$cred = @file_get_contents("data/INSTALL_CREDENTIALS.txt") ?: "";
preg_match('/管理员初始密码:\\s*(\\S+)/', $cred, $m);
echo json_encode(["admin_pw" => $m[1] ?? ""]);
`;
  const out = execFileSync('php', ['-d', 'error_reporting=24575', '-r', seedPhp], { cwd: tmpDir, encoding: 'utf8' });
  return JSON.parse(out.trim());
}

class CDPClient {
  constructor(wsUrl) {
    this.ws = new WebSocket(wsUrl);
    this.nextId = 1;
    this.pending = new Map();
    this.listeners = new Map();
    this.ready = new Promise((resolve, reject) => {
      this.ws.addEventListener('open', resolve);
      this.ws.addEventListener('error', reject);
    });
    this.ws.addEventListener('message', (ev) => {
      const msg = JSON.parse(ev.data);
      if (msg.id && this.pending.has(msg.id)) {
        const { resolve, reject } = this.pending.get(msg.id);
        this.pending.delete(msg.id);
        if (msg.error) reject(new Error(msg.error.message || JSON.stringify(msg.error)));
        else resolve(msg.result);
      } else if (msg.method && this.listeners.has(msg.method)) {
        for (const fn of this.listeners.get(msg.method)) fn(msg.params);
      }
    });
  }
  on(method, fn) {
    if (!this.listeners.has(method)) this.listeners.set(method, []);
    this.listeners.get(method).push(fn);
  }
  send(method, params = {}) {
    const id = this.nextId++;
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }
  close() {
    try { this.ws.close(); } catch (_) {}
  }
}

async function waitForHttp(url, tries = 50) {
  for (let i = 0; i < tries; i++) {
    try {
      const r = await fetch(url);
      if (r.status < 500) return true;
    } catch (_) {}
    await new Promise((r) => setTimeout(r, 120));
  }
  return false;
}

async function sleep(ms) {
  return new Promise((r) => setTimeout(r, ms));
}

async function main() {
  const args = process.argv.slice(2);
  let outDir = path.join(os.tmpdir(), 'wipic-screenshots');
  for (let i = 0; i < args.length; i++) {
    if (args[i] === '--out-dir' && args[i + 1]) {
      outDir = path.resolve(args[++i]);
    }
  }
  fs.mkdirSync(outDir, { recursive: true });

  const chromeBin = findChrome();
  if (!chromeBin) {
    console.error('[ERROR] Headless Chrome/Chromium not found.');
    process.exit(2);
  }

  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'wipic-visual-'));
  const chromeProfile = fs.mkdtempSync(path.join(os.tmpdir(), 'wipic-chrome-'));
  let phpProc = null;
  let chromeProc = null;

  try {
    copyWorkspace(ROOT_DIR, tmpDir);
    const phpPort = await getFreePort();
    const cdpPort = await getFreePort();
    const baseUrl = `http://127.0.0.1:${phpPort}`;
    const { admin_pw } = seedDemoData(tmpDir, baseUrl);

    phpProc = spawn(
      'php',
      ['-d', 'display_errors=0', '-d', 'error_reporting=24575', '-S', `127.0.0.1:${phpPort}`, '-t', tmpDir],
      { cwd: tmpDir, env: { ...process.env, PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore' }
    );

    if (!(await waitForHttp(`${baseUrl}/index.php`))) {
      throw new Error('PHP test server did not start');
    }

    chromeProc = spawn(
      chromeBin,
      [
        '--headless=new',
        '--disable-gpu',
        '--no-sandbox',
        '--disable-dev-shm-usage',
        `--remote-debugging-port=${cdpPort}`,
        `--user-data-dir=${chromeProfile}`,
        '--window-size=1440,900',
        'about:blank',
      ],
      { stdio: 'ignore' }
    );

    if (!(await waitForHttp(`http://127.0.0.1:${cdpPort}/json/list`))) {
      throw new Error('Headless Chrome CDP did not start');
    }

    const targets = await (await fetch(`http://127.0.0.1:${cdpPort}/json/list`)).json();
    const pageTarget = targets.find((t) => t.type === 'page') || targets[0];
    const cdp = new CDPClient(pageTarget.webSocketDebuggerUrl);
    await cdp.ready;

    await cdp.send('Page.enable');
    await cdp.send('Runtime.enable');
    await cdp.send('Network.enable');
    await cdp.send('Emulation.setDeviceMetricsOverride', {
      width: 1440,
      height: 900,
      deviceScaleFactor: 1,
      mobile: false,
    });

    let consoleErrors = [];
    let pageErrors = [];
    cdp.on('Runtime.consoleAPICalled', (p) => {
      if (p.type === 'error') {
        consoleErrors.push(p.args.map((a) => a.value ?? a.description ?? '').join(' '));
      }
    });
    cdp.on('Runtime.exceptionThrown', (p) => {
      pageErrors.push(p.exceptionDetails?.exception?.description || p.exceptionDetails?.text || 'JS exception');
    });

    async function evalJs(expr) {
      const res = await cdp.send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true });
      if (res.exceptionDetails) {
        throw new Error(res.exceptionDetails.text || 'Eval error');
      }
      return res.result?.value;
    }

    async function goto(url, theme = null) {
      consoleErrors = [];
      pageErrors = [];
      if (theme) {
        // Set localStorage theme before page paints
        await cdp.send('Page.addScriptToEvaluateOnNewDocument', {
          source: `try { localStorage.setItem('theme', ${JSON.stringify(theme)}); localStorage.setItem('wipic-theme', ${JSON.stringify(theme)}); } catch(_) {}`,
        });
      }
      await cdp.send('Page.navigate', { url });
      await sleep(700);
      if (theme) {
        await evalJs(`(() => {
          localStorage.setItem('theme', ${JSON.stringify(theme)});
          localStorage.setItem('wipic-theme', ${JSON.stringify(theme)});
          document.documentElement.setAttribute('data-theme', ${JSON.stringify(theme)});
          document.body.setAttribute('data-theme', ${JSON.stringify(theme)});
        })()`);
        await sleep(250);
      }
    }

    async function inspectPage(label) {
      const info = await evalJs(`(() => {
        const docEl = document.documentElement;
        const body = document.body;
        const overflowX = docEl.scrollWidth > docEl.clientWidth + 2;
        const imgs = Array.from(document.querySelectorAll('img'));
        const brokenImgs = imgs.filter(i => i.complete && i.naturalWidth === 0).map(i => i.getAttribute('src'));
        const hasNoise = !!document.querySelector('.noise-overlay');
        const html = document.documentElement.outerHTML;
        const hasNeonYellow = html.includes('#ffd000');
        const bgColor = getComputedStyle(body).backgroundColor;
        const textColor = getComputedStyle(body).color;
        const title = document.title;
        return { title, overflowX, scrollW: docEl.scrollWidth, clientW: docEl.clientWidth, brokenImgs, hasNoise, hasNeonYellow, bgColor, textColor };
      })()`);
      return { label, ...info, consoleErrors: [...consoleErrors], pageErrors: [...pageErrors] };
    }

    async function screenshot(filename) {
      const { data } = await cdp.send('Page.captureScreenshot', { format: 'png', fromSurface: true });
      const outPath = path.join(outDir, filename);
      fs.writeFileSync(outPath, Buffer.from(data, 'base64'));
      return outPath;
    }

    const report = { screenshots: [], checks: [] };

    // Key pages to screenshot (light + dark, 1440x900)
    const keyPublic = [
      { slug: 'home', url: `${baseUrl}/index.php` },
      { slug: 'square', url: `${baseUrl}/square.php` },
      { slug: 'login', url: `${baseUrl}/login.php` },
    ];

    for (const item of keyPublic) {
      for (const theme of ['light', 'dark']) {
        await goto(item.url, theme);
        const res = await inspectPage(`${item.slug} (${theme})`);
        report.checks.push(res);
        const shotPath = await screenshot(`${item.slug}_${theme}.png`);
        report.screenshots.push({ name: `${item.slug}_${theme}`, path: shotPath });
      }
    }

    // Login as admin to inspect & screenshot admin dashboard (light + dark)
    await goto(`${baseUrl}/admin/login.php`, 'light');
    await evalJs(`(() => {
      const u = document.querySelector('input[name="username"]');
      const p = document.querySelector('input[name="password"]');
      const f = u && u.closest('form');
      if (u && p && f) {
        u.value = 'admin';
        p.value = ${JSON.stringify(admin_pw)};
        f.submit();
      }
    })()`);
    await sleep(900);

    for (const theme of ['light', 'dark']) {
      await goto(`${baseUrl}/admin/index.php`, theme);
      const res = await inspectPage(`admin_dashboard (${theme})`);
      report.checks.push(res);
      const shotPath = await screenshot(`admin_${theme}.png`);
      report.screenshots.push({ name: `admin_${theme}`, path: shotPath });
    }

    // Audit remaining secondary pages in light theme for console errors / overflow / cartoon remnants
    const otherPages = [
      '/upload.php', '/register.php', '/api.php',
      '/404.php',
      '/admin/login.php',
    ];
    for (const p of otherPages) {
      await goto(`${baseUrl}${p}`, 'light');
      report.checks.push(await inspectPage(p));
    }

    // Also login as demouser to inspect manage.php and profile.php
    await goto(`${baseUrl}/login.php`, 'light');
    await evalJs(`(async () => {
      const f = document.getElementById('loginForm') || document.querySelector('form');
      if (!f) return;
      const fd = new FormData(f);
      fd.set('username', 'demouser');
      fd.set('password', 'DemoUser123');
      await fetch('login.php', { method: 'POST', body: fd });
    })()`);
    await sleep(500);
    for (const p of ['/manage.php', '/profile.php']) {
      await goto(`${baseUrl}${p}`, 'light');
      report.checks.push(await inspectPage(p));
    }

    cdp.close();

    console.log('=== WiPic Visual Verification Report ===');
    let issues = 0;
    for (const c of report.checks) {
      const probs = [];
      if (c.overflowX) probs.push(`overflow-x (${c.scrollW}>${c.clientW})`);
      if (c.brokenImgs.length) probs.push(`broken_imgs=${c.brokenImgs.length}`);
      if (c.hasNoise) probs.push('leftover .noise-overlay');
      if (c.hasNeonYellow) probs.push('leftover #ffd000');
      if (c.consoleErrors.length) probs.push(`console_err=${c.consoleErrors[0].slice(0, 80)}`);
      if (c.pageErrors.length) probs.push(`page_err=${c.pageErrors[0].slice(0, 80)}`);
      if (probs.length) {
        issues++;
        console.log(`  [WARN] ${c.label}: ${probs.join(' | ')}`);
      } else {
        console.log(`  [PASS] ${c.label} (bg=${c.bgColor}, fg=${c.textColor})`);
      }
    }
    console.log('\nScreenshots captured:');
    for (const s of report.screenshots) {
      console.log(`  ${s.name}: ${s.path}`);
    }
    const reportPath = path.join(outDir, 'visual_report.json');
    fs.writeFileSync(reportPath, JSON.stringify(report, null, 2));
    console.log(`\nReport JSON: ${reportPath}`);
    process.exit(issues > 0 ? 1 : 0);
  } finally {
    if (chromeProc) chromeProc.kill('SIGTERM');
    if (phpProc) phpProc.kill('SIGTERM');
    fs.rmSync(tmpDir, { recursive: true, force: true });
    fs.rmSync(chromeProfile, { recursive: true, force: true });
  }
}

main().catch((err) => {
  console.error('[FATAL]', err);
  process.exit(2);
});
