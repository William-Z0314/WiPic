#!/usr/bin/env python3
"""
WiPic Performance & Concurrency Benchmark

Measures reproducible latency (avg/p50/p95/p99) and concurrent RPS (50 & 100
concurrent connections) against an isolated local PHP multi-worker server seeded
with realistic gallery/DB data, plus direct PHP CLI DB/config read benchmarks.

Usage:
  python3 tests/benchmark.py [--json out.json] [--compare baseline.json]
"""

import argparse
import concurrent.futures
import json
import os
import shutil
import socket
import sqlite3
import statistics
import struct
import subprocess
import sys
import tempfile
import time
import urllib.request
import zlib

ROOT_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
EXCLUDE_DIRS = {'.git', 'data', 'uploads', 'tests', '.codegraph', '.projectmem', '.trae', 'node_modules'}


def make_tiny_png(width=64, height=64, rgb=(37, 99, 235)):
    def chunk(ctype, data):
        c = ctype + data
        return struct.pack('>I', len(data)) + c + struct.pack('>I', zlib.crc32(c) & 0xffffffff)
    raw = b''.join(b'\x00' + bytes(rgb) * width for _ in range(height))
    ihdr = struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0)
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', ihdr) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')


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
    os.makedirs(os.path.join(dst, 'uploads', '2026', '12'), exist_ok=True)


def percentile(sorted_vals, pct):
    if not sorted_vals:
        return 0.0
    k = (len(sorted_vals) - 1) * (pct / 100.0)
    f = int(k)
    c = min(f + 1, len(sorted_vals) - 1)
    if f == c:
        return sorted_vals[f]
    return sorted_vals[f] + (sorted_vals[c] - sorted_vals[f]) * (k - f)


def seed_database(tmp_dir):
    """Initialize DB via PHP and seed 200 public images + sample PNG file."""
    subprocess.run(
        ['php', '-r', 'require "config/database.php"; getDatabase();'],
        cwd=tmp_dir,
        check=True,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    png = make_tiny_png(64, 64)
    sample_rel = '2026/12/bench_sample.png'
    with open(os.path.join(tmp_dir, 'uploads', sample_rel), 'wb') as f:
        f.write(png)

    db_path = os.path.join(tmp_dir, 'data', 'images.db')
    conn = sqlite3.connect(db_path)
    cur = conn.cursor()
    cur.execute(
        "INSERT INTO users (username, password, role, group_id, is_active) VALUES ('benchuser', 'hash', 'user', 2, 1)"
    )
    uid = cur.lastrowid
    rows = []
    for i in range(200):
        fname = f'bench_{i:04d}.png'
        fpath = sample_rel if i == 0 else f'2026/12/{fname}'
        rows.append((
            fname, f'photo_{i}.png', fpath, len(png), 'image/png', 64, 64,
            f'md5_{i:04d}', f'sha256_{i:04d}', '127.0.0.1', i, 1, 0, uid, 0, f'deltok_{i:04d}'
        ))
    cur.executemany(
        '''INSERT INTO images (filename, original_name, file_path, file_size, file_type, width, height,
           md5, sha256, upload_ip, views, is_public, is_deleted, user_id, album_id, delete_token)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)''',
        rows,
    )
    conn.commit()
    conn.close()
    return sample_rel


def fetch_once(url):
    t0 = time.perf_counter()
    try:
        req = urllib.request.Request(url, headers={'User-Agent': 'WiPic-Bench/1.0'})
        with urllib.request.urlopen(req, timeout=15) as resp:
            body = resp.read()
            dt = (time.perf_counter() - t0) * 1000.0
            return resp.status, dt, len(body)
    except Exception:
        dt = (time.perf_counter() - t0) * 1000.0
        return 0, dt, 0


def bench_sequential(url, n=40):
    # Warmup
    for _ in range(3):
        fetch_once(url)
    latencies = []
    errors = 0
    sizes = []
    for _ in range(n):
        st, dt, sz = fetch_once(url)
        if st == 200:
            latencies.append(dt)
            sizes.append(sz)
        else:
            errors += 1
    latencies.sort()
    return {
        'requests': n,
        'errors': errors,
        'avg_ms': round(statistics.mean(latencies), 2) if latencies else 0.0,
        'p50_ms': round(percentile(latencies, 50), 2),
        'p95_ms': round(percentile(latencies, 95), 2),
        'p99_ms': round(percentile(latencies, 99), 2),
        'avg_bytes': int(statistics.mean(sizes)) if sizes else 0,
    }


def bench_concurrent(url, concurrency=50, total_requests=200):
    latencies = []
    errors = 0
    t_start = time.perf_counter()
    with concurrent.futures.ThreadPoolExecutor(max_workers=concurrency) as pool:
        futs = [pool.submit(fetch_once, url) for _ in range(total_requests)]
        for fut in concurrent.futures.as_completed(futs):
            st, dt, _ = fut.result()
            if st == 200:
                latencies.append(dt)
            else:
                errors += 1
    elapsed = time.perf_counter() - t_start
    latencies.sort()
    return {
        'concurrency': concurrency,
        'requests': total_requests,
        'errors': errors,
        'rps': round((total_requests - errors) / elapsed, 1) if elapsed > 0 else 0.0,
        'avg_ms': round(statistics.mean(latencies), 2) if latencies else 0.0,
        'p50_ms': round(percentile(latencies, 50), 2),
        'p95_ms': round(percentile(latencies, 95), 2),
    }


def bench_cli_db_paths(tmp_dir):
    code = r'''
require_once "config/database.php";
require_once "config/functions.php";

$t0 = microtime(true);
$db = getDatabase();
$bootMs = (microtime(true) - $t0) * 1000;

$t1 = microtime(true);
for ($i = 0; $i < 200; $i++) {
    getConfig("site_name");
    getConfig("max_file_size");
    getConfig("allowed_types");
    getConfig("enable_api");
    getConfig("require_invite");
}
$config1000Ms = (microtime(true) - $t1) * 1000;

$t2 = microtime(true);
for ($i = 0; $i < 50; $i++) {
    getImages(["page" => 1, "per_page" => 24, "public_only" => true]);
}
$list50Ms = (microtime(true) - $t2) * 1000;

$t3 = microtime(true);
for ($i = 0; $i < 50; $i++) {
    getStats();
}
$stats50Ms = (microtime(true) - $t3) * 1000;

echo json_encode([
    "db_boot_ms" => round($bootMs, 3),
    "config_1000_reads_ms" => round($config1000Ms, 3),
    "getImages_50_calls_ms" => round($list50Ms, 3),
    "getStats_50_calls_ms" => round($stats50Ms, 3),
]);
'''
    out = subprocess.check_output(['php', '-r', code], cwd=tmp_dir, text=True)
    return json.loads(out)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--json', help='Write JSON results to path')
    parser.add_argument('--compare', help='Compare against baseline JSON file')
    parser.add_argument('--concurrency', type=int, default=50, help='Concurrency level (default 50)')
    parser.add_argument('--requests', type=int, default=200, help='Total requests per concurrent test (default 200)')
    args = parser.parse_args()

    tmp_dir = tempfile.mkdtemp(prefix='wipic-bench-')
    server_proc = None
    try:
        copy_workspace(ROOT_DIR, tmp_dir)
        sample_rel = seed_database(tmp_dir)
        port = find_free_port()
        base_url = f'http://127.0.0.1:{port}'

        env = os.environ.copy()
        env['PHP_CLI_SERVER_WORKERS'] = '8'
        server_proc = subprocess.Popen(
            ['php', '-d', 'display_errors=0', '-S', f'127.0.0.1:{port}', '-t', tmp_dir],
            cwd=tmp_dir,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            env=env,
        )

        for _ in range(50):
            try:
                with urllib.request.urlopen(base_url + '/index.php', timeout=2) as r:
                    if r.status == 200:
                        break
            except Exception:
                time.sleep(0.1)

        endpoints = {
            '/': base_url + '/index.php',
            '/square.php': base_url + '/square.php',
            '/api/v1/list.php': base_url + '/api/v1/list.php',
            '/view.php': base_url + '/view.php?path=' + sample_rel,
        }

        results = {
            'timestamp': time.strftime('%Y-%m-%d %H:%M:%S'),
            'cli_db': bench_cli_db_paths(tmp_dir),
            'sequential': {},
            'concurrent': {},
        }

        print('=== WiPic Performance & Concurrency Benchmark ===')
        print('\n[1] PHP CLI DB/Config Micro-benchmark:')
        for k, v in results['cli_db'].items():
            print(f'  {k:24s}: {v:.3f} ms')

        print('\n[2] Sequential Latency (40 reqs each):')
        for name, url in endpoints.items():
            r = bench_sequential(url, n=40)
            results['sequential'][name] = r
            print(f"  {name:18s} avg={r['avg_ms']:6.2f}ms  p50={r['p50_ms']:6.2f}ms  p95={r['p95_ms']:6.2f}ms  size={r['avg_bytes']}B  err={r['errors']}")

        print(f'\n[3] Concurrent Throughput (c={args.concurrency}, n={args.requests}):')
        for name, url in endpoints.items():
            r = bench_concurrent(url, concurrency=args.concurrency, total_requests=args.requests)
            results['concurrent'][name] = r
            print(f"  {name:18s} rps={r['rps']:7.1f}  avg={r['avg_ms']:6.2f}ms  p50={r['p50_ms']:6.2f}ms  p95={r['p95_ms']:6.2f}ms  err={r['errors']}")

        if args.json:
            with open(args.json, 'w', encoding='utf-8') as f:
                json.dump(results, f, indent=2)
            print(f'\nSaved benchmark JSON to {args.json}')

        if args.compare and os.path.exists(args.compare):
            base = json.load(open(args.compare, encoding='utf-8'))
            print(f'\n=== Comparison vs Baseline ({args.compare}) ===')
            for k, cur_v in results['cli_db'].items():
                b_v = base.get('cli_db', {}).get(k, 0)
                if b_v > 0:
                    chg = ((b_v - cur_v) / b_v) * 100.0
                    print(f'  CLI {k:22s}: {b_v:7.2f}ms -> {cur_v:7.2f}ms ({chg:+.1f}% latency)')
            for name in endpoints:
                b_s = base.get('sequential', {}).get(name, {})
                c_s = results['sequential'][name]
                b_c = base.get('concurrent', {}).get(name, {})
                c_c = results['concurrent'][name]
                if b_s.get('avg_ms', 0) > 0:
                    lat_chg = ((b_s['avg_ms'] - c_s['avg_ms']) / b_s['avg_ms']) * 100.0
                    rps_chg = ((c_c['rps'] - b_c.get('rps', 0)) / b_c['rps']) * 100.0 if b_c.get('rps', 0) > 0 else 0.0
                    print(f"  {name:18s} seq_avg: {b_s['avg_ms']:6.2f}->{c_s['avg_ms']:6.2f}ms ({lat_chg:+.1f}%) | rps: {b_c.get('rps',0):6.1f}->{c_c['rps']:6.1f} ({rps_chg:+.1f}%) | size: {b_s.get('avg_bytes',0)}->{c_s['avg_bytes']}B")
    finally:
        if server_proc is not None:
            server_proc.terminate()
            try:
                server_proc.wait(timeout=3)
            except Exception:
                server_proc.kill()
        shutil.rmtree(tmp_dir, ignore_errors=True)


if __name__ == '__main__':
    main()
