#!/usr/bin/env python3
"""
WiPic Comprehensive E2E Functional & Security Test Suite

Spins up an isolated local PHP server against a fresh temporary copy of the
repository (separate temp SQLite DB & uploads/), so workspace data is untouched.
Zero external Python dependencies (uses stdlib only).
"""

import base64
import http.cookiejar
import json
import os
import re
import shutil
import socket
import sqlite3
import struct
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zlib

ROOT_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
EXCLUDE_DIRS = {'.git', 'data', 'uploads', 'tests', '.codegraph', '.projectmem', '.trae', 'node_modules'}

PHP_ERROR_PATTERNS = [
    re.compile(r'<b>Fatal error</b>:|PHP Fatal error:', re.I),
    re.compile(r'<b>Parse error</b>:|PHP Parse error:', re.I),
    re.compile(r'\bUncaught (?:Error|Exception|TypeError|ValueError)\b', re.I),
    re.compile(r'<b>Warning</b>:|PHP Warning:', re.I),
    re.compile(r'<b>Notice</b>:|PHP Notice:', re.I),
    re.compile(r'^Warning:\s+.+\s+in\s+.+\s+on line\s+\d+', re.M),
    re.compile(r'^Notice:\s+.+\s+in\s+.+\s+on line\s+\d+', re.M),
]


def make_tiny_png(width=16, height=16, rgb=(37, 99, 235)):
    """Generate a valid RGB PNG image in memory using stdlib zlib."""
    def chunk(ctype, data):
        c = ctype + data
        return struct.pack('>I', len(data)) + c + struct.pack('>I', zlib.crc32(c) & 0xffffffff)

    raw = b''.join(b'\x00' + bytes(rgb) * width for _ in range(height))
    ihdr = struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0)
    return (
        b'\x89PNG\r\n\x1a\n'
        + chunk(b'IHDR', ihdr)
        + chunk(b'IDAT', zlib.compress(raw))
        + chunk(b'IEND', b'')
    )


def find_free_port():
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


def copy_workspace(src, dst):
    for root, dirs, files in os.walk(src):
        dirs[:] = [d for d in dirs if d not in EXCLUDE_DIRS]
        rel = os.path.relpath(root, src)
        target_dir = dst if rel == '.' else os.path.join(dst, rel)
        os.makedirs(target_dir, exist_ok=True)
        for f in files:
            shutil.copy2(os.path.join(root, f), os.path.join(target_dir, f))
    os.makedirs(os.path.join(dst, 'data'), exist_ok=True)
    os.makedirs(os.path.join(dst, 'uploads'), exist_ok=True)


def encode_multipart(fields, files):
    """Build multipart/form-data body and Content-Type header."""
    boundary = '----WiPicTestBoundary9f8e7d6c'
    lines = []
    for k, v in (fields or {}).items():
        lines.append(f'--{boundary}\r\n'.encode())
        lines.append(f'Content-Disposition: form-data; name="{k}"\r\n\r\n'.encode())
        lines.append(str(v).encode() + b'\r\n')
    for field_name, (filename, content, content_type) in (files or {}).items():
        lines.append(f'--{boundary}\r\n'.encode())
        lines.append(
            f'Content-Disposition: form-data; name="{field_name}"; filename="{filename}"\r\n'.encode()
        )
        lines.append(f'Content-Type: {content_type}\r\n\r\n'.encode())
        lines.append(content + b'\r\n')
    lines.append(f'--{boundary}--\r\n'.encode())
    return b''.join(lines), f'multipart/form-data; boundary={boundary}'


class NoRedirectHandler(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class HttpClient:
    def __init__(self, base_url):
        self.base_url = base_url.rstrip('/')
        self.cj = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cj),
            NoRedirectHandler(),
        )

    def request(self, method, path, data=None, headers=None, json_body=None, multipart=None):
        url = self.base_url + (path if path.startswith('/') else '/' + path)
        hdrs = {'User-Agent': 'WiPic-E2E-Test/1.0'}
        if headers:
            hdrs.update(headers)

        body = None
        if json_body is not None:
            body = json.dumps(json_body).encode('utf-8')
            hdrs['Content-Type'] = 'application/json'
        elif multipart is not None:
            body, ctype = encode_multipart(*multipart)
            hdrs['Content-Type'] = ctype
        elif isinstance(data, dict):
            body = urllib.parse.urlencode(data).encode('utf-8')
            hdrs['Content-Type'] = 'application/x-www-form-urlencoded'
        elif isinstance(data, (bytes, bytearray)):
            body = bytes(data)

        req = urllib.request.Request(url, data=body, headers=hdrs, method=method)
        try:
            with self.opener.open(req, timeout=15) as resp:
                return resp.status, dict(resp.headers.items()), resp.read()
        except urllib.error.HTTPError as e:
            return e.code, dict(e.headers.items()), e.read()

    def get(self, path, headers=None):
        return self.request('GET', path, headers=headers)

    def post(self, path, data=None, headers=None, json_body=None, multipart=None):
        return self.request('POST', path, data=data, headers=headers, json_body=json_body, multipart=multipart)

    def delete(self, path, headers=None):
        return self.request('DELETE', path, headers=headers)


def extract_csrf(html_text):
    m = re.search(r'name=["\']csrf_token["\']\s+value=["\']([a-f0-9]+)["\']', html_text, re.I)
    if m:
        return m.group(1)
    m = re.search(r'csrf[_-]?token["\']?\s*[:=]\s*["\']([a-f0-9]{32,})["\']', html_text, re.I)
    if m:
        return m.group(1)
    m = re.search(r'<meta\s+name=["\']csrf-token["\']\s+content=["\']([a-f0-9]+)["\']', html_text, re.I)
    if m:
        return m.group(1)
    return None


def find_php_errors(text):
    hits = []
    for pat in PHP_ERROR_PATTERNS:
        m = pat.search(text)
        if m:
            hits.append(m.group(0))
    return hits


class TestRunner:
    def __init__(self):
        self.passed = 0
        self.failed = 0
        self.failures = []

    def check(self, name, condition, detail=''):
        if condition:
            self.passed += 1
            print(f'  [PASS] {name}' + (f' ({detail})' if detail else ''))
            return True
        else:
            self.failed += 1
            msg = f'{name}: {detail}' if detail else name
            self.failures.append(msg)
            print(f'  [FAIL] {msg}')
            return False


def main():
    tmp_dir = tempfile.mkdtemp(prefix='wipic-e2e-')
    server_proc = None
    stderr_log_path = os.path.join(tmp_dir, '_php_server_stderr.log')
    try:
        copy_workspace(ROOT_DIR, tmp_dir)
        port = find_free_port()
        base_url = f'http://127.0.0.1:{port}'

        stderr_f = open(stderr_log_path, 'w+', encoding='utf-8', errors='replace')
        env = os.environ.copy()
        env['PHP_CLI_SERVER_WORKERS'] = '4'
        server_proc = subprocess.Popen(
            [
                'php',
                '-d', 'display_errors=1',
                '-d', 'error_reporting=24575',  # E_ALL & ~E_DEPRECATED (PHP 8.5+ imagedestroy compat)
                '-d', 'log_errors=1',
                '-S', f'127.0.0.1:{port}',
                '-t', tmp_dir,
            ],
            cwd=tmp_dir,
            stdout=subprocess.DEVNULL,
            stderr=stderr_f,
            env=env,
        )

        # Wait for server ready
        ready = False
        for _ in range(50):
            try:
                with urllib.request.urlopen(base_url + '/index.php', timeout=2) as r:
                    if r.status == 200:
                        ready = True
                        break
            except Exception:
                time.sleep(0.1)
        if not ready:
            print('[FATAL] Local PHP test server failed to start')
            sys.exit(2)

        t = TestRunner()
        print(f'=== WiPic E2E Test Suite ({base_url}) ===')

        # Read initial credentials & invite code created on first DB boot
        cred_path = os.path.join(tmp_dir, 'data', 'INSTALL_CREDENTIALS.txt')
        db_path = os.path.join(tmp_dir, 'data', 'images.db')
        admin_pw = None
        if os.path.exists(cred_path):
            m = re.search(r'管理员初始密码:\s*(\S+)', open(cred_path, encoding='utf-8').read())
            if m:
                admin_pw = m.group(1)
        conn = sqlite3.connect(db_path)
        invite_row = conn.execute('SELECT code FROM invitations WHERE is_used = 0 LIMIT 1').fetchone()
        invite_code = invite_row[0] if invite_row else ''
        conn.close()

        t.check('Bootstrap: DB & initial credentials/invite generated', bool(admin_pw and invite_code),
                f'admin_pw_len={len(admin_pw or "")}, invite={invite_code}')

        # ------------------------------------------------------------
        # 1. Public pages smoke test + security headers + zero PHP errors
        # ------------------------------------------------------------
        anon = HttpClient(base_url)
        public_pages = [
            '/index.php',
            '/upload.php',
            '/square.php',
            '/login.php',
            '/register.php',
            '/api.php',
            '/admin/login.php',
        ]
        for page in public_pages:
            st, hdrs, body = anon.get(page)
            text = body.decode('utf-8', errors='replace')
            errs = find_php_errors(text)
            t.check(
                f'Page {page} -> HTTP 200 & zero PHP errors',
                st == 200 and not errs,
                f'status={st}, errors={errs[:2]}' if (st != 200 or errs) else f'{len(body)} bytes',
            )

        # Security headers on index.php
        st, hdrs, _ = anon.get('/index.php')
        hdrs_low = {k.lower(): v for k, v in hdrs.items()}
        t.check(
            'Security headers present on HTML page',
            hdrs_low.get('x-content-type-options') == 'nosniff'
            and 'x-frame-options' in hdrs_low
            and 'content-security-policy' in hdrs_low,
            f'xcto={hdrs_low.get("x-content-type-options")}, xfo={hdrs_low.get("x-frame-options")}',
        )

        # 404.php page check
        st404, _, body404 = anon.get('/404.php')
        txt404 = body404.decode('utf-8', errors='replace')
        t.check(
            'Page /404.php renders cleanly without PHP errors',
            st404 in (200, 404) and not find_php_errors(txt404) and '404' in txt404,
            f'status={st404}',
        )

        # ------------------------------------------------------------
        # 2. Security tests (CSRF, cookie flags, path traversal, uploads, SQLi)
        # ------------------------------------------------------------
        cookie_client = HttpClient(base_url)
        st_l, hdrs_l, body_l = cookie_client.get('/login.php')
        set_cookies = [v for k, v in hdrs_l.items() if k.lower() == 'set-cookie']
        cookie_str = '; '.join(set_cookies).lower()
        t.check(
            'Session cookie has HttpOnly & SameSite=Lax',
            'httponly' in cookie_str and 'samesite=lax' in cookie_str,
            cookie_str[:120],
        )

        # CSRF enforcement: POST without token must return 419
        st_csrf1, _, _ = anon.post('/login.php', data={'username': 'nobody', 'password': 'Password123'})
        t.check('CSRF: POST /login.php without token blocked (419)', st_csrf1 == 419, f'status={st_csrf1}')

        st_csrf2, _, _ = anon.post('/api/v1/upload.php', data={'test': '1'})
        t.check('CSRF: POST /api/v1/upload.php without token/API key blocked (419)', st_csrf2 == 419, f'status={st_csrf2}')

        # Path traversal protection on view.php
        for bad_path in ['../../config/database.php', '../data/images.db', 'php://filter/resource=index.php', '..\\config\\database.php']:
            st_pt, _, b_pt = anon.get('/view.php?path=' + urllib.parse.quote(bad_path))
            t.check(
                f'Path traversal blocked on view.php ({bad_path[:24]})',
                st_pt in (400, 403, 404) and b'SQLite format' not in b_pt and b'DB_PATH' not in b_pt,
                f'status={st_pt}',
            )

        # SQLi smoke check on list.php
        st_sqli, _, b_sqli = anon.get('/api/v1/list.php?order_by=id;DROP%20TABLE%20images--&order_dir=DESC')
        try:
            j_sqli = json.loads(b_sqli.decode('utf-8'))
            sqli_ok = st_sqli == 200 and j_sqli.get('success') is True
        except Exception:
            sqli_ok = False
        t.check('SQLi: /api/v1/list.php rejects injected order_by safely', sqli_ok,
                f'status={st_sqli}, body={b_sqli.decode("utf-8", errors="replace")[:140]}')

        # Reflected XSS check on square.php order_by
        xss_payload = '"><script>alert(1)</script>'
        st_xss, _, b_xss = anon.get('/square.php?order_by=' + urllib.parse.quote(xss_payload))
        t.check('XSS: /square.php escapes order_by in output',
                st_xss == 200 and '<script>alert(1)</script>' not in b_xss.decode('utf-8', errors='replace'))

        # Unauthenticated API key minting blocked
        st_unkey, _, b_unkey = anon.post('/api/v1/key.php', data={'name': 'anon_key'}, headers={'X-CSRF-Token': 'x'})
        t.check('Security: unauthenticated POST /api/v1/key.php blocked (401/419)',
                st_unkey in (401, 403, 419), f'status={st_unkey}')

        # GET-based delete blocked
        st_gdel, _, _ = anon.get('/api/v1/delete.php?id=1')
        t.check('Security: GET /api/v1/delete.php rejected (405)', st_gdel == 405, f'status={st_gdel}')

        # Admin login CSRF enforcement
        adm_csrf_client = HttpClient(base_url)
        st_adm_nocsrf, _, _ = adm_csrf_client.post('/admin/login.php', data={'username': 'admin', 'password': 'wrong'})
        t.check('CSRF: POST /admin/login.php without CSRF blocked (419)', st_adm_nocsrf == 419, f'status={st_adm_nocsrf}')

        # ------------------------------------------------------------
        # 3. User Registration (with invite + CSRF), Login, Logout
        # ------------------------------------------------------------
        user_client = HttpClient(base_url)
        _, _, reg_html = user_client.get('/register.php')
        reg_csrf = extract_csrf(reg_html.decode('utf-8', errors='replace'))
        t.check('Register page provides CSRF token', bool(reg_csrf))

        # Weak password rejected
        st_weak, _, b_weak = user_client.post('/register.php', data={
            'csrf_token': reg_csrf or '',
            'username': 'testuser1',
            'password': '123',
            'invite_code': invite_code,
        })
        t.check('Register rejects weak password', st_weak == 200 and '注册成功' not in b_weak.decode('utf-8', errors='replace'))

        # Valid registration
        st_reg, _, b_reg = user_client.post('/register.php', data={
            'csrf_token': reg_csrf or '',
            'username': 'testuser1',
            'password': 'TestUser1234',
            'invite_code': invite_code,
        })
        t.check('Register succeeds with valid invite & strong password',
                st_reg == 200 and '注册成功' in b_reg.decode('utf-8', errors='replace'),
                f'status={st_reg}')

        # Login with CSRF
        _, _, login_html = user_client.get('/login.php')
        login_csrf = extract_csrf(login_html.decode('utf-8', errors='replace'))
        st_in, _, b_in = user_client.post('/login.php', data={
            'csrf_token': login_csrf or '',
            'username': 'testuser1',
            'password': 'TestUser1234',
        })
        j_in = json.loads(b_in.decode('utf-8', errors='replace')) if b_in.startswith(b'{') else {}
        t.check('User login succeeds with CSRF', st_in == 200 and j_in.get('success') is True and j_in.get('is_admin') is False, str(j_in)[:120])

        # Authenticated regular user homepage should NOT show admin link & zero PHP errors
        st_uh, _, b_uh = user_client.get('/')
        txt_uh = b_uh.decode('utf-8', errors='replace')
        t.check('Regular user homepage hides admin link & zero PHP errors',
                st_uh == 200 and not find_php_errors(txt_uh) and 'admin/index.php' not in txt_uh,
                f'status={st_uh}')

        # Authenticated user pages (manage.php, profile.php) -> 200 & zero PHP errors
        for auth_page in ['/manage.php', '/profile.php']:
            st_p, _, b_p = user_client.get(auth_page)
            txt_p = b_p.decode('utf-8', errors='replace')
            errs_p = find_php_errors(txt_p)
            t.check(f'Auth page {auth_page} -> HTTP 200 & zero PHP errors',
                    st_p == 200 and not errs_p, f'status={st_p}, errs={errs_p[:2]}')

        # Logout and verify redirect on manage.php
        st_out, _, _ = user_client.get('/logout.php')
        st_after_out, _, _ = user_client.get('/profile.php')
        t.check('User logout clears session', st_out in (200, 302) and st_after_out in (302, 401, 403),
                f'logout={st_out}, profile_after={st_after_out}')

        # Re-login user_client (use fresh cookie jar so session regeneration is clean)
        user_client = HttpClient(base_url)
        _, _, login_html2 = user_client.get('/login.php')
        user_csrf = extract_csrf(login_html2.decode('utf-8', errors='replace'))
        st_in2, _, b_in2 = user_client.post('/login.php', data={
            'csrf_token': user_csrf or '',
            'username': 'testuser1',
            'password': 'TestUser1234',
        })
        # Refresh CSRF from profile/index after session regeneration
        _, _, idx_html = user_client.get('/index.php')
        user_csrf = extract_csrf(idx_html.decode('utf-8', errors='replace')) or user_csrf

        # ------------------------------------------------------------
        # 4. Admin Login, Admin Pages & Admin API
        # ------------------------------------------------------------
        admin_client = HttpClient(base_url)

        # Unauthenticated admin API rejected
        st_unauth, _, _ = admin_client.get('/admin/api.php?action=get_user_groups')
        t.check('Admin API rejects unauthenticated access (401)', st_unauth == 401, f'status={st_unauth}')

        # Unified admin login via main /login.php
        unified_adm = HttpClient(base_url)
        _, _, u_login_html = unified_adm.get('/login.php')
        u_csrf = extract_csrf(u_login_html.decode('utf-8', errors='replace'))
        st_ua, _, b_ua = unified_adm.post('/login.php', data={
            'csrf_token': u_csrf or '',
            'username': 'admin',
            'password': admin_pw or '',
        })
        j_ua = json.loads(b_ua.decode('utf-8', errors='replace')) if b_ua.startswith(b'{') else {}
        t.check('Unified admin login via /login.php returns is_admin=True',
                st_ua == 200 and j_ua.get('success') is True and j_ua.get('is_admin') is True and j_ua.get('admin_redirect') == 'admin/index.php',
                str(j_ua)[:160])
        st_ua_home, _, b_ua_home = unified_adm.get('/')
        txt_ua_home = b_ua_home.decode('utf-8', errors='replace')
        t.check('Admin logged in via /login.php sees 管理后台 in navbar with zero PHP errors',
                st_ua_home == 200 and not find_php_errors(txt_ua_home) and 'admin/index.php' in txt_ua_home,
                f'status={st_ua_home}')
        st_ua_adm, _, b_ua_adm = unified_adm.get('/admin/index.php')
        t.check('Admin logged in via /login.php can access /admin/index.php (200)',
                st_ua_adm == 200 and not find_php_errors(b_ua_adm.decode('utf-8', errors='replace')),
                f'status={st_ua_adm}')

        # Admin login (extract CSRF if admin/login.php adds it)
        _, _, adm_login_html = admin_client.get('/admin/login.php')
        adm_csrf = extract_csrf(adm_login_html.decode('utf-8', errors='replace'))
        adm_login_data = {'username': 'admin', 'password': admin_pw or ''}
        if adm_csrf:
            adm_login_data['csrf_token'] = adm_csrf
        st_adm, hdrs_adm, _ = admin_client.post('/admin/login.php', data=adm_login_data)
        t.check('Admin login redirects to /admin/index.php', st_adm == 302, f'status={st_adm}, loc={hdrs_adm.get("Location")}')

        for adm_page in ['/admin/index.php']:
            st_ap, _, b_ap = admin_client.get(adm_page)
            txt_ap = b_ap.decode('utf-8', errors='replace')
            errs_ap = find_php_errors(txt_ap)
            t.check(f'Admin page {adm_page} -> HTTP 200 & zero PHP errors',
                    st_ap == 200 and not errs_ap, f'status={st_ap}, errs={errs_ap[:2]}')

        # Grab admin CSRF if present
        _, _, adm_idx_html = admin_client.get('/admin/index.php')
        admin_csrf = extract_csrf(adm_idx_html.decode('utf-8', errors='replace'))
        admin_hdrs = {'X-CSRF-Token': admin_csrf} if admin_csrf else {}

        # Admin page /admin/index.php?page=users includes built-in admin & allows updating admin group
        st_au, _, b_au = admin_client.get('/admin/index.php?page=users')
        txt_au = b_au.decode('utf-8', errors='replace')
        t.check('Admin user management lists built-in admin account',
                st_au == 200 and '主管理员' in txt_au and not find_php_errors(txt_au),
                f'status={st_au}')

        # Verify admin can view own tier/quota via /api/v1/user.php?action=me and update own group
        st_ame, _, b_ame = admin_client.get('/api/v1/user.php?action=me')
        j_ame = json.loads(b_ame.decode('utf-8', errors='replace')) if b_ame.startswith(b'{') else {}
        admin_uid = ((j_ame.get('user') or {}).get('id')) or 0
        t.check('Admin has real users.id and SVIP group via /api/v1/user.php?action=me',
                st_ame == 200 and admin_uid > 0 and (j_ame.get('group') or {}).get('name') == 'svip',
                str(j_ame)[:160])

        if admin_uid > 0:
            # Update admin's user group to vip2 & api_quota to 8888
            st_ugrp, _, b_ugrp = admin_client.post(
                '/admin/api.php?action=update_user',
                json_body={'user_id': admin_uid, 'role': 'admin', 'group_id': 4, 'is_active': 1, 'api_quota': 8888},
                headers=admin_hdrs,
            )
            j_ugrp = json.loads(b_ugrp.decode('utf-8', errors='replace')) if b_ugrp.startswith(b'{') else {}
            t.check('Admin group_id and api_quota updated via update_user',
                    st_ugrp == 200 and j_ugrp.get('success') is True, str(j_ugrp)[:120])

            # Primary admin cannot be demoted or deleted
            st_dem, _, b_dem = admin_client.post(
                '/admin/api.php?action=update_user',
                json_body={'user_id': admin_uid, 'role': 'user', 'group_id': 4, 'is_active': 1, 'api_quota': 8888},
                headers=admin_hdrs,
            )
            j_dem = json.loads(b_dem.decode('utf-8', errors='replace')) if b_dem.startswith(b'{') else {}
            t.check('Primary admin cannot be demoted', st_dem == 200 and j_dem.get('success') is False, str(j_dem)[:120])

            st_del_adm, _, b_del_adm = admin_client.post(
                '/admin/api.php?action=delete_user',
                json_body={'id': admin_uid},
                headers=admin_hdrs,
            )
            j_del_adm = json.loads(b_del_adm.decode('utf-8', errors='replace')) if b_del_adm.startswith(b'{') else {}
            t.check('Primary admin cannot be deleted', st_del_adm == 200 and j_del_adm.get('success') is False, str(j_del_adm)[:120])

            # Restore admin to SVIP group
            admin_client.post(
                '/admin/api.php?action=update_user',
                json_body={'user_id': admin_uid, 'role': 'admin', 'group_id': 6, 'is_active': 1, 'api_quota': 999999},
                headers=admin_hdrs,
            )

        # Admin API: get_user_groups
        st_g, _, b_g = admin_client.get('/admin/api.php?action=get_user_groups')
        j_g = json.loads(b_g.decode('utf-8', errors='replace')) if b_g.startswith(b'{') else {}
        t.check('Admin API: get_user_groups', st_g == 200 and j_g.get('success') is True and len(j_g.get('groups', [])) >= 1)

        # Admin API: create_invite
        st_inv, _, b_inv = admin_client.post('/admin/api.php?action=create_invite',
                                             data={'validity_days': '30'}, headers=admin_hdrs)
        j_inv = json.loads(b_inv.decode('utf-8', errors='replace')) if b_inv.startswith(b'{') else {}
        t.check('Admin API: create_invite', st_inv == 200 and j_inv.get('success') is True, str(j_inv)[:100])

        # Admin API: create_admin_api_key with all permissions
        all_perms = ['upload', 'card_preview', 'card_purchase', 'card_use', 'scene_preview', 'scene_purchase', 'scene_use', 'json_sync']
        form_pairs = [('name', 'e2e_master_key'), ('daily_limit', '5000'), ('json_max_repos', '10'), ('json_max_versions', '50')]
        for p in all_perms:
            form_pairs.append(('api_permissions[]', p))
        enc_body = urllib.parse.urlencode(form_pairs).encode('utf-8')
        hdrs_ak = {'Content-Type': 'application/x-www-form-urlencoded'}
        hdrs_ak.update(admin_hdrs)
        st_ak, _, b_ak = admin_client.post('/admin/api.php?action=create_admin_api_key', data=enc_body, headers=hdrs_ak)
        j_ak = json.loads(b_ak.decode('utf-8', errors='replace')) if b_ak.startswith(b'{') else {}
        api_key = j_ak.get('api_key') or j_ak.get('key') or ''
        t.check('Admin API: create_admin_api_key', st_ak == 200 and j_ak.get('success') is True and bool(api_key),
                f'key_len={len(api_key)}')

        # ------------------------------------------------------------
        # 5. Image Upload (valid + malicious), List, View, Delete
        # ------------------------------------------------------------
        png_bytes = make_tiny_png(32, 32)
        st_up, _, b_up = user_client.post(
            '/api/v1/upload.php',
            multipart=({'csrf_token': user_csrf or ''}, {'image': ('hello.png', png_bytes, 'image/png')}),
            headers={'X-CSRF-Token': user_csrf or ''},
        )
        j_up = json.loads(b_up.decode('utf-8', errors='replace')) if b_up.startswith(b'{') else {}
        t.check('Upload valid PNG via session+CSRF',
                st_up == 200 and j_up.get('result') == 'success' and 'url' in j_up,
                str(j_up)[:140])

        # Reject malicious .php upload
        st_php, _, b_php = user_client.post(
            '/api/v1/upload.php',
            multipart=({'token': api_key}, {'image': ('evil.php', b'<?php echo 1; ?>', 'application/x-php')}),
        )
        j_php = json.loads(b_php.decode('utf-8', errors='replace')) if b_php.startswith(b'{') else {}
        t.check('Upload security: rejects .php extension', j_php.get('result') == 'error', str(j_php)[:100])

        # Reject polyglot PHP-as-PNG
        st_poly, _, b_poly = user_client.post(
            '/api/v1/upload.php',
            multipart=({'token': api_key}, {'image': ('fake.png', b'<?php system($_GET["c"]); ?>', 'image/png')}),
        )
        j_poly = json.loads(b_poly.decode('utf-8', errors='replace')) if b_poly.startswith(b'{') else {}
        t.check('Upload security: rejects PHP content disguised as .png', j_poly.get('result') == 'error', str(j_poly)[:100])

        # Reject malicious SVG with <script> / onload
        bad_svg = b'<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>'
        st_svg, _, b_svg = user_client.post(
            '/api/v1/upload.php',
            multipart=({'token': api_key}, {'image': ('xss.svg', bad_svg, 'image/svg+xml')}),
        )
        j_svg = json.loads(b_svg.decode('utf-8', errors='replace')) if b_svg.startswith(b'{') else {}
        t.check('Upload security: rejects XSS SVG', j_svg.get('result') == 'error', str(j_svg)[:100])

        # List images
        st_lst, _, b_lst = anon.get('/api/v1/list.php')
        st_me, _, b_me = user_client.get('/api/v1/user.php?action=me')
        j_me = json.loads(b_me.decode('utf-8', errors='replace')) if b_me.startswith(b'{') else {}
        t.check('User tier/quota endpoint GET /api/v1/user.php?action=me',
                st_me == 200 and j_me.get('success') is True and bool((j_me.get('group') or {}).get('name')),
                str(j_me)[:140])

        st_api_up, hdrs_api_up, b_api_up = anon.post(
            '/api/v1/upload.php',
            multipart=({}, {'image': ('api_test.png', png_bytes, 'image/png')}),
            headers={'X-API-Key': api_key},
        )
        j_api_up = json.loads(b_api_up.decode('utf-8', errors='replace')) if b_api_up.startswith(b'{') else {}
        t.check('API upload via X-API-Key succeeds with X-RateLimit headers',
                st_api_up == 200 and j_api_up.get('result') == 'success' and 'x-ratelimit-limit' in {k.lower() for k in hdrs_api_up},
                str(j_api_up)[:140])

        j_lst = json.loads(b_lst.decode('utf-8', errors='replace')) if b_lst.startswith(b'{') else {}
        imgs = j_lst.get('data', [])
        t.check('List API returns uploaded image', st_lst == 200 and j_lst.get('success') is True and len(imgs) >= 1,
                f'count={len(imgs)}')
        if imgs:
            first_img = imgs[0]
            t.check(
                'Security: /api/v1/list.php strips sensitive delete_token & upload_ip',
                'delete_token' not in first_img and 'upload_ip' not in first_img,
                f'keys={list(first_img.keys())}',
            )

        if imgs:
            img_id = imgs[0]['id']
            img_path = imgs[0]['file_path']

            # View image
            st_v, hdrs_v, b_v = anon.get('/view.php?path=' + urllib.parse.quote(img_path))
            v_hdrs_low = {k.lower(): v for k, v in hdrs_v.items()}
            t.check('View image returns 200 & valid PNG',
                    st_v == 200 and v_hdrs_low.get('content-type') == 'image/png' and b_v.startswith(b'\x89PNG'),
                    f'status={st_v}, bytes={len(b_v)}')

            # Conditional GET ETag check (if ETag returned)
            etag = v_hdrs_low.get('etag')
            if etag:
                st_304, _, _ = anon.get('/view.php?path=' + urllib.parse.quote(img_path), headers={'If-None-Match': etag})
                t.check('View image supports ETag 304 Not Modified', st_304 == 304, f'status={st_304}')

            # Delete image via /api/v1/delete.php
            st_del, _, b_del = user_client.post(
                f'/api/v1/delete.php?id={img_id}',
                data={'id': img_id, 'csrf_token': user_csrf or ''},
                headers={'X-CSRF-Token': user_csrf or ''},
            )
            j_del = json.loads(b_del.decode('utf-8', errors='replace')) if b_del.startswith(b'{') else {}
            t.check('Delete image via /api/v1/delete.php', st_del == 200 and j_del.get('success') is True, str(j_del)[:100])

        # ------------------------------------------------------------
        # 6. Album & Share Links E2E
        # ------------------------------------------------------------
        st_ac, _, b_ac = user_client.post(
            '/api/v1/album.php',
            json_body={'action': 'create', 'name': 'E2E Album'},
            headers={'X-CSRF-Token': user_csrf or ''},
        )
        j_ac = json.loads(b_ac.decode('utf-8', errors='replace')) if b_ac.startswith(b'{') else {}
        album_id = j_ac.get('id') or j_ac.get('album_id') or (j_ac.get('album') or {}).get('id')
        t.check('Album: create album', st_ac == 200 and j_ac.get('success') is True and bool(album_id), str(j_ac)[:120])

        st_al, _, b_al = user_client.get('/api/v1/album.php')
        j_al = json.loads(b_al.decode('utf-8', errors='replace')) if b_al.startswith(b'{') else {}
        t.check('Album: list albums', st_al == 200 and j_al.get('result') == 'success')

        if album_id:
            # Upload image to album
            user_client.post(
                '/api/v1/upload.php',
                multipart=({'album_id': str(album_id), 'csrf_token': user_csrf or ''},
                           {'image': ('alb.png', png_bytes, 'image/png')}),
                headers={'X-CSRF-Token': user_csrf or ''},
            )
            # Create password-protected share link
            st_sh, _, b_sh = user_client.post(
                '/api/v1/share.php',
                json_body={'action': 'create', 'album_id': album_id, 'is_public': True, 'password': 'secret99'},
                headers={'X-CSRF-Token': user_csrf or ''},
            )
            j_sh = json.loads(b_sh.decode('utf-8', errors='replace')) if b_sh.startswith(b'{') else {}
            share_token = j_sh.get('share_token') or j_sh.get('token') or ''
            t.check('Share: create password-protected share link',
                    st_sh == 200 and j_sh.get('success') is True and bool(share_token), str(j_sh)[:120])

            if share_token:
                sh_client = HttpClient(base_url)
                # Visit share.php page first (also initializes session + CSRF token)
                st_sp0, _, b_sp0 = sh_client.get(f'/share.php?token={share_token}')
                sh_csrf = extract_csrf(b_sp0.decode('utf-8', errors='replace')) or ''
                sh_hdrs = {'X-CSRF-Token': sh_csrf} if sh_csrf else {}

                st_si, _, b_si = sh_client.get(f'/api/v1/share.php?action=info&token={share_token}')
                j_si = json.loads(b_si.decode('utf-8', errors='replace')) if b_si.startswith(b'{') else {}
                t.check('Share: info reports needs_password=true',
                        st_si == 200 and (j_si.get('album') or {}).get('needs_password') is True)

                st_badpw, _, _ = sh_client.post('/api/v1/share.php?action=verify',
                                                json_body={'token': share_token, 'password': 'wrong', 'csrf_token': sh_csrf},
                                                headers=sh_hdrs)
                t.check('Share: wrong password rejected (401)', st_badpw == 401, f'status={st_badpw}')

                st_okpw, _, _ = sh_client.post('/api/v1/share.php?action=verify',
                                               json_body={'token': share_token, 'password': 'secret99', 'csrf_token': sh_csrf},
                                               headers=sh_hdrs)
                t.check('Share: correct password verified (200)', st_okpw == 200, f'status={st_okpw}')

                st_simg, _, b_simg = sh_client.get(f'/api/v1/share.php?action=images&token={share_token}')
                j_simg = json.loads(b_simg.decode('utf-8', errors='replace')) if b_simg.startswith(b'{') else {}
                t.check('Share: fetch shared album images after verify',
                        st_simg == 200 and j_simg.get('result') == 'success' and len(j_simg.get('items', [])) >= 1)

                # Visit share.php page after verify
                st_sp, _, b_sp = sh_client.get(f'/share.php?token={share_token}')
                txt_sp = b_sp.decode('utf-8', errors='replace')
                t.check('Page /share.php -> HTTP 200 & zero PHP errors',
                        st_sp == 200 and not find_php_errors(txt_sp), f'status={st_sp}')

        # ------------------------------------------------------------
        # 7. Removed Content & Sync Modules Verification
        # ------------------------------------------------------------
        for removed_file in [
            'character_cards.php', 'character_card.php',
            'scene_cards.php', 'scene_card.php',
            'admin/json_files.php',
            'api/v1/character_card.php', 'api/v1/scene_card.php',
            'api/v1/json/sync.php', 'api/v1/json/pull.php',
            'api/v1/autoregister.php',
        ]:
            t.check(f'Removed file {removed_file} does not exist',
                    not os.path.exists(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), removed_file)),
                    'still exists')

        for removed_action in ['list_character_cards', 'list_scene_cards', 'get_json_sync_files', 'list_auto_register_tokens', 'list_asset_tokens']:
            st_ra, _, _ = admin_client.post(f'/admin/api.php?action={removed_action}', json_body={}, headers=admin_hdrs)
            t.check(f'Removed admin action {removed_action} returns 400', st_ra == 400, f'status={st_ra}')

        st_vjson, _, _ = anon.get('/view.php?path=' + urllib.parse.quote('json/e2e_proj/1.json'))
        t.check('Security: view.php blocks private uploads/json/*', st_vjson in (400, 403, 404), f'status={st_vjson}')
        st_tjson, _, _ = anon.get('/application/thumb.php?img=' + urllib.parse.quote('json/e2e_proj/1.json'))
        t.check('Security: thumb.php blocks private uploads/json/*', st_tjson in (400, 403, 404), f'status={st_tjson}')

        # ------------------------------------------------------------
        # 9. Rate Limiting E2E on login.php (10 failed attempts -> blocked)
        # ------------------------------------------------------------
        rl_client = HttpClient(base_url)
        _, _, rl_html = rl_client.get('/login.php')
        rl_csrf = extract_csrf(rl_html.decode('utf-8', errors='replace')) or ''
        blocked = False
        last_rl_msg = ''
        for i in range(12):
            st_rl, _, b_rl = rl_client.post('/login.php', data={
                'csrf_token': rl_csrf,
                'username': 'testuser1',
                'password': f'WrongPass{i}',
            })
            txt_rl = b_rl.decode('utf-8', errors='replace')
            try:
                err_rl = str(json.loads(txt_rl).get('error', ''))
            except Exception:
                err_rl = txt_rl
            last_rl_msg = f'status={st_rl} err={err_rl[:80]}'
            if st_rl == 429 or '尝试次数过多' in err_rl or 'rate' in err_rl.lower() or 'too many' in err_rl.lower():
                blocked = True
                break
        t.check('Rate limiting: login blocks brute-force after 10 failures', blocked, last_rl_msg)

        # Check server stderr for PHP Fatal/Parse/Warning/Notice
        stderr_f.flush()
        stderr_f.seek(0)
        stderr_text = stderr_f.read()
        php_stderr_errs = [
            line for line in stderr_text.splitlines()
            if re.search(r'PHP (Fatal error|Parse error|Warning|Notice):', line)
        ]
        t.check(
            'PHP server stderr free of Fatal/Parse/Warning/Notice',
            len(php_stderr_errs) == 0,
            '; '.join(php_stderr_errs[:3]) if php_stderr_errs else 'clean',
        )

        print(f'\nSummary: {t.passed} passed, {t.failed} failed')
        sys.exit(1 if t.failed > 0 else 0)
    finally:
        if server_proc is not None:
            server_proc.terminate()
            try:
                server_proc.wait(timeout=3)
            except Exception:
                server_proc.kill()
        try:
            stderr_f.close()
        except Exception:
            pass
        shutil.rmtree(tmp_dir, ignore_errors=True)


if __name__ == '__main__':
    main()
