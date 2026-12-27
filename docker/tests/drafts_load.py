#!/usr/bin/env python3
"""Shared drafts under load, against a real appliance (plans/shared-drafts.md m4-4).

Two rounds of LOAD_SECONDS (default 60), about 5 batches a second in each:

  apart     six writers (4 people, 2 agents), a page each
  together  the same six on ONE page, a section each

Every writer sends as the console does: next seq, the version it last saw as
the base. Every tenth batch is sent a second time with the same seq, as after a
lost answer. Meanwhile six tabs look for other people's edits, read the draft
when it moved and render the preview.

Fails when a batch is lost, applied twice or refused, on any unexpected status,
or when the push p95, or the p95 until a batch is answered done (a busy page
answers 202 first), is over the budget (300 ms).
"""
import http.cookiejar
import json
import os
import sys
import threading
import time
import urllib.error
import urllib.request

BASE = os.environ['BASE_URL'].rstrip('/')
PAGES = [p for p in os.environ['PAGE_IDS'].split(',') if p]
SECONDS = int(os.environ.get('LOAD_SECONDS', '60'))
BUDGET_MS = 300
WRITERS = 6
# Under the 60 batches a minute a channel may send, resends included.
PERIOD = 1.2

jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
opener.open(os.environ['LOGIN_URL']).read()
TOKEN = opener.open(BASE + '/session/token').read().decode()

lock = threading.Lock()
problems = []
lat, codes = {}, {}
done = []


def problem(text):
    with lock:
        problems.append(text)


def call(kind, method, path, body=None):
    req = urllib.request.Request(BASE + path, method=method, data=None if body is None else json.dumps(body).encode())
    req.add_header('Content-Type', 'application/json')
    req.add_header('X-CSRF-Token', TOKEN)
    # DraftsController::PROTOCOL.
    req.add_header('X-Atelier-Drafts', '1')
    start = time.perf_counter()
    try:
        with opener.open(req, timeout=60) as r:
            payload, status = r.read(), r.status
    except urllib.error.HTTPError as e:
        payload, status = e.read(), e.code
    except OSError as e:
        payload, status = str(e).encode(), 0
    ms = (time.perf_counter() - start) * 1000
    with lock:
        lat.setdefault(kind, []).append(ms)
        key = f'{kind} {status}'
        codes[key] = codes.get(key, 0) + 1
    if status not in (200, 201, 202):
        problem(f'{kind} answered {status}: {payload[:200]!r}')
        return status, None
    return status, payload if kind == 'preview' else json.loads(payload)


def target(page):
    return {'kind': 'page', 'name': page, 'variant': 'en'}


def settle(channel, seq):
    """A 202 is stored, not lost: its answer comes from status."""
    for _ in range(100):
        _, found = call('status', 'GET', f'/atelier/drafts/status?channel={channel}&after={seq - 1}')
        for answer in (found or {}).get('answers', []):
            if answer['seq'] == seq and answer['state'] == 'done':
                return answer
        time.sleep(0.1)
    problem(f'batch {seq} of {channel} was never answered')
    return None


def writer(w, stop):
    n = 0
    due = time.time() + w['i'] * PERIOD / WRITERS
    while due < stop:
        time.sleep(max(0.0, due - time.time()))
        due += PERIOD
        n += 1
        w['seq'] += 1
        text = f"{w['round']} {w['i']}.{n}"
        batch = {'target': target(w['page']), 'channel': w['channel'], 'seq': w['seq'], 'draft': w['draft'], 'base_version': w['version'], 'format': w['format'],
                 'changes': [{'op': 'update_section', 'index': w['section'], 'props': {'heading': text}}]}
        sent = time.perf_counter()
        status, answer = call('push', 'POST', '/atelier/drafts/push', batch)
        if status == 202:
            answer = settle(w['channel'], w['seq'])
        if not answer:
            continue
        with lock:
            done.append((time.perf_counter() - sent) * 1000)
        if any(c['result'] != 'done' for c in answer['changes']):
            problem(f"refused: {answer['changes']}")
            continue
        w['version'], w['last'] = answer['version'], text
        w['done'] += 1
        if n % 10 == 0:
            _, again = call('resend', 'POST', '/atelier/drafts/push', batch)
            if again and again['op'] != answer['op']:
                problem(f"seq {w['seq']} was stored twice")


def tab(w, stop):
    version = 0
    while time.time() < stop:
        _, seen = call('look', 'POST', '/atelier/drafts/look', {'target': target(w['page']), 'draft': w['draft']})
        if seen and seen['version'] != version:
            _, found = call('open', 'POST', '/atelier/drafts/open', {'target': target(w['page'])})
            if found:
                version = found['version']
                call('preview', 'POST', '/atelier/page/preview', {'schema': found['document'], 'langcode': 'en', 'doc': {'kind': 'page', 'id': w['page']}})
        time.sleep(2)


def pct(values, q):
    values = sorted(values)
    return values[min(len(values) - 1, round(q * (len(values) - 1)))] if values else float('nan')


def run(name, pages):
    lat.clear()
    codes.clear()
    done.clear()
    before = len(problems)
    writers = []
    for i in range(WRITERS):
        page = pages[i % len(pages)]
        _, opened = call('open', 'POST', '/atelier/drafts/open', {'target': target(page)})
        _, line = call('channel', 'POST', '/atelier/drafts/channel', {'kind': 'machine' if i >= 4 else 'person', 'type': 'chat' if i >= 4 else 'editor'})
        if not opened or not line:
            sys.exit(f'FAIL setup: {problems}')
        writers.append({'i': i, 'round': name, 'page': page, 'section': i if len(pages) == 1 else 0, 'channel': line['channel'],
                        'draft': opened['draft'], 'version': opened['version'], 'format': opened['format'], 'start': opened['version'], 'seq': 0, 'done': 0, 'last': None})
    stop = time.time() + SECONDS
    threads = [threading.Thread(target=f, args=(w, stop)) for w in writers for f in (writer, tab)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()

    # Each batch wrote a new value, so each made exactly one version: fewer is
    # a lost one, more is one applied twice.
    for page in pages:
        mine = [w for w in writers if w['page'] == page]
        _, end = call('open', 'POST', '/atelier/drafts/open', {'target': target(page)})
        if not end:
            continue
        made, sent = end['version'] - mine[0]['start'], sum(w['done'] for w in mine)
        if made != sent:
            problem(f'page {page}: {sent} batches answered done, {made} versions made')
        for w in mine:
            text = end['document']['sections'][w['section']]['props']['heading']
            if text != w['last']:
                problem(f"page {page} section {w['section']}: holds {text!r}, last sent {w['last']!r}")

    print(f'== round {name}: {WRITERS} writers + {WRITERS} tabs, {len(pages)} page(s), {SECONDS}s ==')
    for kind, xs in sorted(lat.items()):
        print(f'  {kind:8} n={len(xs):5}  p50={pct(xs, .5):7.1f}  p95={pct(xs, .95):7.1f}  p99={pct(xs, .99):7.1f}  max={max(xs):7.1f} ms')
    print('  statuses:', json.dumps(codes, sort_keys=True))
    p95 = pct(lat['push'], .95)
    if not p95 <= BUDGET_MS:
        problem(f'round {name}: push p95 {p95:.0f} ms is over {BUDGET_MS} ms')
    settled = pct(done, .95)
    if not settled <= BUDGET_MS:
        problem(f'round {name}: p95 until done {settled:.0f} ms is over {BUDGET_MS} ms')
    print(f'  batches {sum(w["done"] for w in writers)} · push p95 {p95:.1f} ms · done p95 {settled:.1f} ms, max {max(done, default=0):.1f} ms · problems {len(problems) - before}')


run('apart', PAGES[:WRITERS])
run('together', PAGES[WRITERS:WRITERS + 1])
for p in problems[:20]:
    print('  FAIL', p)
print(f'RESULT {"FAIL" if problems else "ok"}: {len(problems)} problem(s)')
sys.exit(1 if problems else 0)
