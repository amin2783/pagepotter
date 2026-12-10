#!/usr/bin/env python3
"""Tests for the pagepotter command, without root and without changing this computer: it runs
against a fake server root (PAGEPOTTER_TEST_ROOT) with every outside command replaced by a recorder.

    python3 tests/test_command.py

Covers: setup's short questions (defaults, changing them, running setup again), the nightly
job (copy, SQLite snapshots, disk guard, health.json), the systemd units and folders services()
writes, a whole apply(), Tailscale Funnel, and the prompts. With PAGEPOTTER_TEST_NGINX=/path/to/nginx
(or nginx installed) nginx also reads the files pagepotter writes ("nginx -t").
"""
import json
import importlib.machinery
import importlib.util
import os
import shutil
import subprocess
import sys
import tarfile
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(HERE)
FAILS = []


def check(what, ok, detail=''):
    print(('  ok   ' if ok else '  FAIL ') + what + ('' if ok else f'   ({detail})'))
    if not ok:
        FAILS.append(what)


def load(root):
    """A fresh copy of the pagepotter module, using root as the fake /."""
    os.environ['PAGEPOTTER_TEST_ROOT'] = root
    loader = importlib.machinery.SourceFileLoader('pp', os.path.join(REPO, 'pagepotter'))
    spec = importlib.util.spec_from_loader('pp', loader)
    pp = importlib.util.module_from_spec(spec)
    loader.exec_module(pp)
    pp.CALLS = []

    pp.LS_REMOTE = ''   # what "git ls-remote" answers (the newest release check)

    def fake_run(cmd, check=True, capture=False, merge=False, input=None, env=None, timeout=None):
        pp.CALLS.append(cmd)
        if cmd[0] == 'tar':   # the real tar
            return subprocess.run(cmd, capture_output=True, text=True)
        if 'ls-remote' in cmd:
            return subprocess.CompletedProcess(cmd, 0, pp.LS_REMOTE, '')
        if cmd[:2] == ['id', '-gn']:
            return subprocess.CompletedProcess(cmd, 0, cmd[-1] + '\n', '')
        return subprocess.CompletedProcess(cmd, 0, '', '')
    pp.run = fake_run
    return pp


def answers(pp, replies):
    """Answer the prompts in order; each reply is (part of the prompt, answer)."""
    queue = list(replies)
    asked = []

    def fake_input(prompt):
        asked.append(prompt.strip())
        if not queue:
            raise AssertionError('unexpected question: ' + prompt)
        want, reply = queue.pop(0)
        if want not in prompt:
            raise AssertionError(f'expected a question with "{want}", got: {prompt}')
        return reply
    pp.__builtins__['input'] = fake_input if isinstance(pp.__builtins__, dict) else None
    import builtins
    builtins.input = fake_input
    return asked, queue


def fake_root():
    root = tempfile.mkdtemp(prefix='pp-root-')
    for d in ('etc/nginx/sites-enabled', 'etc/nginx/sites-available', 'etc/nginx/conf.d', 'etc/systemd/system',
              'var/www', 'run'):
        os.makedirs(os.path.join(root, d))
    return root


def test_questions():
    print('setup questions')
    root = fake_root()
    pp = load(root)
    L = pp.Learner()
    asked, left = answers(pp, [('Domain for the website', 'example.com'), ('Change any of these?', '')])
    takeover, chown_ok = pp.questions(L)
    a = L.a
    check('two questions with the defaults', len(asked) == 2 and not left, asked)
    check('the editor goes on edit.<site>', a['EDITOR_DOMAIN'] == 'edit.example.com', a['EDITOR_DOMAIN'])
    check('folder /var/www/<site>', a['SITE_ROOT'] == '/var/www/example.com', a['SITE_ROOT'])
    check('PHP with extensions, private/, no MariaDB, hidden from search',
          (a['PHP'], a['PHP_EXTRAS'], a['PRIVATE'], a['MARIADB'], a['INDEXABLE']) == ('yes', 'yes', 'yes', 'no', 'no'), a)
    check('nothing to take over, no chown', takeover == [] and chown_ok is False)
    pp.save_answers(L)

    # Again, with a new site domain: the editor's edit. name follows it.
    pp = load(root)
    L = pp.Learner()
    check('answers saved and read back', L.a['SITE_ROOT'] == '/var/www/example.com' and L.a['PRIVATE'] == 'yes', L.a)
    answers(pp, [('Domain for the website', 'myname.duckdns.org'), ('Change any of these?', '')])
    pp.questions(L)
    check('edit. follows a new site domain', L.a['EDITOR_DOMAIN'] == 'edit.myname.duckdns.org', L.a['EDITOR_DOMAIN'])

    # Changing the settings: the editor's domain is the first of them; a bad one is refused.
    asked, left = answers(pp, [('Domain for the website', ''), ('Change any of these?', 'y'),
                               ('Domain for the editor', 'myname.duckdns.org'), ('Domain for the editor', 'editor.example.org'),
                               ("Folder for the website's files", '/srv/site'), ('Run PHP', ''), ('Install them?', 'n'),
                               ('Install MariaDB', 'y'), ('search engines', 'y')])
    pp.questions(L)
    a = L.a
    check('changing asks the rest', not left, left)
    check('changed answers', (a['EDITOR_DOMAIN'], a['SITE_ROOT'], a['PHP_EXTRAS'], a['MARIADB'], a['INDEXABLE'])
          == ('editor.example.org', '/srv/site', 'no', 'yes', 'yes'), a)
    pp.save_answers(L)
    # An editor domain chosen by hand stays when setup runs again.
    pp = load(root)
    L = pp.Learner()
    answers(pp, [('Domain for the website', ''), ('Change any of these?', '')])
    pp.questions(L)
    check('a hand-picked editor domain stays', L.a['EDITOR_DOMAIN'] == 'editor.example.org', L.a['EDITOR_DOMAIN'])

    # A bad domain is asked again.
    root3 = fake_root()
    pp = load(root3)
    L = pp.Learner()
    asked, left = answers(pp, [('Domain for the website', 'srv'), ('Domain for the website', 'example.org'),
                               ('Change any of these?', '')])
    pp.questions(L)
    check('a bad domain is asked again', not left and L.a['SITE_DOMAIN'] == 'example.org', left)

    # An existing private/ with files in it: asked before it's hidden.
    root2 = fake_root()
    os.makedirs(os.path.join(root2, 'var/www/example.net/private'))
    open(os.path.join(root2, 'var/www/example.net/private/data.txt'), 'w').close()
    pp = load(root2)
    L = pp.Learner()
    asked, left = answers(pp, [('Domain for the website', 'example.net'),
                               ('Keep private/ from visitors', 'n'), ('Change any of these?', '')])
    pp.questions(L)
    check('existing private/ with files is asked about', not left and L.a['PRIVATE'] == 'no', left)

    for r in (root, root2, root3):
        shutil.rmtree(r)


def test_nightly():
    print('nightly: the copy, clean SQLite copies, the disk guard, health.json')
    import json
    import sqlite3
    root = fake_root()
    pp = load(root)
    site = os.path.join(root, 'var/www/example.com')
    for path, text in (('index.html', '<p>hi</p>'), ('images/cat.svg', '<svg/>'), ('vendor/autoload.php', '<?php'),
                       ('.~index.html.1234.tmp', 'x'), ('notes.db', 'not a database, only the name')):
        os.makedirs(os.path.dirname(os.path.join(site, path)), exist_ok=True)
        with open(os.path.join(site, path), 'w') as f:
            f.write(text)
    os.makedirs(os.path.join(site, 'empty'))
    os.makedirs(os.path.join(site, 'private'))
    os.symlink('index.html', os.path.join(site, 'link.html'))
    db = sqlite3.connect(os.path.join(site, 'private/site.db'))
    db.execute('CREATE TABLE messages (text TEXT)')
    db.executemany('INSERT INTO messages VALUES (?)', [(f'hello {i}',) for i in range(500)])
    db.commit()
    db.close()
    os.makedirs(os.path.join(root, 'etc/pagepotter'))
    with open(os.path.join(root, 'etc/pagepotter/pagepotter.conf'), 'w') as f:
        f.write('SITE_DOMAIN="example.com"\nEDITOR_DOMAIN="edit.example.com"\nSITE_ROOT="/var/www/example.com"\n')
    L = pp.Learner()
    folder = root + L.backups
    os.makedirs(folder)
    for day in range(1, 9):   # eight old copies: after tonight's, the newest seven stay
        open(os.path.join(folder, f'2026-11-0{day}.tar.gz'), 'w').close()
    pp.LS_REMOTE = 'abc\trefs/tags/v0.1.0\ndef\trefs/tags/v99.0.0\n123\trefs/tags/v0.10.2\n'
    code = pp.cmd_nightly([])
    copies = sorted(n for n in os.listdir(folder) if n.endswith('.tar.gz'))
    check('exit code 0', code == 0, code)
    check('seven copies kept, the oldest gone', len(copies) == 7 and '2026-11-02.tar.gz' not in copies, copies)
    with tarfile.open(os.path.join(folder, copies[-1])) as t:
        names = sorted(t.getnames())
        link = t.getmember('link.html')
        t.extract('private/site.db', path=root + '/out', filter='data') if hasattr(tarfile, 'data_filter') \
            else t.extract('private/site.db', path=root + '/out')
    check('folders (also empty ones) and links kept; editor temp files out',
          names == ['empty', 'images', 'images/cat.svg', 'index.html', 'link.html', 'notes.db', 'private',
                    'private/site.db', 'vendor', 'vendor/autoload.php'], names)
    check('a link stays a link', link.issym() and link.linkname == 'index.html', (link.type, link.linkname))
    rows = sqlite3.connect(root + '/out/private/site.db').execute('SELECT COUNT(*) FROM messages').fetchone()[0]
    check('the database comes out whole', rows == 500, rows)
    with tempfile.TemporaryDirectory() as tmp:
        check("SQLite's own backup is used for databases, not for other .db files",
              pp.sqlite_snapshot(os.path.join(site, 'private/site.db'), tmp) is not None
              and pp.sqlite_snapshot(os.path.join(site, 'notes.db'), tmp) is None)
    health = json.load(open(os.path.join(folder, 'health.json')))
    check('health.json: copy OK, disk, both certificates, the newer release',
          health['backup']['ok'] is True and health['disk']['total'] > 0
          and sorted(health['certificates']) == ['edit.example.com', 'example.com'] and health['update'] == 'v99.0.0',
          health)

    # Not enough disk: the copy is skipped, the old ones stay, and health.json says why.
    import collections
    usage = collections.namedtuple('usage', 'total used free')
    real = pp.shutil.disk_usage
    pp.shutil.disk_usage = lambda path: usage(10 * 2**30, 10 * 2**30 - 100 * 2**20, 100 * 2**20)
    try:
        os.unlink(os.path.join(folder, copies[-1]))
        code = pp.cmd_nightly([])
    finally:
        pp.shutil.disk_usage = real
    health = json.load(open(os.path.join(folder, 'health.json')))
    check('low disk: skipped (exit 1), the reason in health.json',
          code == 1 and health['backup']['ok'] is False and health['backup']['message'].startswith('skipped:'),
          health['backup'])
    pp.LS_REMOTE = 'abc\trefs/tags/v0.1.0\n'
    pp.cmd_nightly([])
    check('no newer release: no update in health.json', json.load(open(os.path.join(folder, 'health.json')))['update'] == '')
    shutil.rmtree(root)


def test_services():
    print('services(): units and folders')
    root = fake_root()
    pp = load(root)
    os.makedirs(os.path.join(root, 'etc/pagepotter'))
    with open(os.path.join(root, 'etc/pagepotter/pagepotter.conf'), 'w') as f:
        f.write('SITE_DOMAIN="example.com"\nEDITOR_DOMAIN="edit.example.com"\nSITE_ROOT="/var/www/example.com"\n'
                'OWNER="pagepotter"\nPHP="yes"\n')
    L = pp.Learner()
    sock = php_socket(root, L)   # the site's PHP "started"
    pp.services(L, 'pagepotter', '8.3')
    units = sorted(os.listdir(os.path.join(root, 'etc/systemd/system')))
    check("the site's PHP service, and the nightly service and timer, written",
          units == ['pagepotter-backup.service', 'pagepotter-backup.timer', 'pagepotter-php.service'], units)
    check('timer enabled', ['systemctl', 'enable', '--now', 'pagepotter-backup.timer'] in pp.CALLS)
    check("the site's PHP settings checked by php-fpm before it starts",
          ['php-fpm8.3', '-t', '--fpm-config', root + '/etc/pagepotter/php-fpm.conf'] in pp.CALLS)
    check("the site's PHP (re)started", ['systemctl', 'restart', 'pagepotter-php.service'] in pp.CALLS)
    fpm = open(os.path.join(root, 'etc/pagepotter/php-fpm.conf')).read()
    check('no sendmail on the server: mail() calls are logged for the Errors list',
          'php_admin_value[mail.log] = /var/log/pagepotter/site-php.log' in fpm)
    unit = open(os.path.join(root, 'etc/systemd/system/pagepotter-php.service')).read()
    check("the site's PHP may write only private/, its temp folder, the sessions and its log",
          'ReadWritePaths=-/var/www/example.com/private /var/lib/php/pagepotter-site-tmp -/var/lib/php/sessions '
          '-/var/log/pagepotter/site-php.log' in unit and 'ProtectSystem=strict' in unit, unit)
    top = os.stat(root + pp.SITE_BACKUP_DIR)
    mine = os.stat(root + L.backups)
    check('backup folder 0711, the site\'s folder 2750', oct(top.st_mode & 0o7777) == '0o711'
          and oct(mine.st_mode & 0o7777) == '0o2750', (oct(top.st_mode), oct(mine.st_mode)))
    check('the site\'s folder goes to the editor\'s group', ['chown', 'root:pagepotter', root + L.backups] in pp.CALLS)
    check('editor.json names the folder', pp.editor_settings(L)['backups'] == '/var/backups/pagepotter-sites/pagepotter')
    if shutil.which('systemd-analyze'):
        unit_dir = os.path.join(root, 'etc/systemd/system')
        r = subprocess.run(['systemd-analyze', 'verify', '--man=no', *(os.path.join(unit_dir, u) for u in units)],
                           capture_output=True, text=True)
        noise = [line for line in (r.stdout + r.stderr).splitlines()   # (paths that only exist on a server)
                 if line.strip() and not any(x in line for x in ('/opt/pagepotter', 'php-fpm8.3', '/etc/pagepotter'))]
        check('systemd-analyze verify has nothing to say', not noise, '\n'.join(noise))
    # A second run with the units there: nothing switched off.
    pp.CALLS.clear()
    pp.services(L, 'pagepotter', '8.3')
    check('running again keeps the units', not any(c[:3] == ['systemctl', 'disable', '--now'] for c in pp.CALLS), pp.CALLS)
    sock.close()
    shutil.rmtree(root)


def php_socket(root, L):
    """A listening socket where the site's PHP would have one, so waiting for it ends."""
    import socket
    os.makedirs(os.path.dirname(root + L.site_sock), exist_ok=True)
    s = socket.socket(socket.AF_UNIX)
    s.bind(root + L.site_sock)
    return s


def test_apply():
    print('apply(): a whole run against the fake server')
    import socket
    root = fake_root()
    pp = load(root)
    for d in ('etc/php/8.3/fpm/pool.d', 'run/php', 'etc/letsencrypt/live/example.com', 'etc/letsencrypt/live/edit.example.com'):
        os.makedirs(os.path.join(root, d), exist_ok=True)
    for d in ('example.com', 'edit.example.com'):
        open(os.path.join(root, f'etc/letsencrypt/live/{d}/fullchain.pem'), 'w').close()
    socks = [socket.socket(socket.AF_UNIX)]   # php-fpm "started" the editor's pool
    socks[0].bind(os.path.join(root, 'run/php', 'pagepotter-editor.sock'))
    os.makedirs(os.path.join(root, 'etc/pagepotter'))
    with open(os.path.join(root, 'etc/pagepotter/login.json'), 'w') as f:
        f.write('{"user": "learner", "hash": "x", "secret": "y"}\n')
    L = pp.Learner()
    L.a.update({'SITE_DOMAIN': 'example.com', 'EDITOR_DOMAIN': 'edit.example.com', 'SITE_ROOT': '/var/www/example.com',
                'PHP_EXTRAS': 'yes', 'PRIVATE': 'yes'})
    socks.append(php_socket(root, L))
    real_checks = pp.checks
    pp.checks = lambda L, login=None, mark=None: 0   # no web server here to check
    failed = pp.apply(L)
    pp.CHECK_PORT = 9   # nothing listens there: every check fails, none crashes
    try:
        n = real_checks(L, mark='config x')
        check('the checks run (and fail without a server)', isinstance(n, int) and n > 0, n)
    except Exception as e:
        check('the checks run (and fail without a server)', False, repr(e))
    files = lambda d: sorted(os.listdir(os.path.join(root, d)))
    check('apply finishes', failed == 0, failed)
    check("only the editor's pool in the system's php-fpm", files('etc/php/8.3/fpm/pool.d') == ['pagepotter-editor.conf'],
          files('etc/php/8.3/fpm/pool.d'))
    check('nginx files written and linked', files('etc/nginx/sites-enabled') == ['pagepotter-editor', 'pagepotter-site'],
          files('etc/nginx/sites-enabled'))
    check("answers, editor.json and the site's PHP settings saved",
          files('etc/pagepotter') == ['editor.json', 'login.json', 'pagepotter.conf', 'php-fpm.conf'], files('etc/pagepotter'))
    check('site folder with a first page', os.path.isfile(os.path.join(root, 'var/www/example.com/index.html')))
    pool = open(os.path.join(root, 'etc/php/8.3/fpm/pool.d/pagepotter-editor.conf')).read()
    check('editor pool may read the backups', '/var/backups/pagepotter-sites/pagepotter' in pool)
    nginx_site = open(os.path.join(root, 'etc/nginx/sites-available/pagepotter-site')).read()
    check('a 404.html is the page for missing addresses', 'error_page 404 /404.html;' in nginx_site)
    check("nginx passes PHP to the site's own service", 'fastcgi_pass unix:/run/pagepotter-php/site.sock;' in nginx_site)
    first = open(os.path.join(root, 'var/www/example.com/index.html')).read()
    check('the first page points to MDN\'s beginner guide', 'developer.mozilla.org' in first)
    for s in socks:
        s.close()
    shutil.rmtree(root)


def certs_and_sockets(root, pp, L, names):
    """What apply() waits for or reads: certificates, the two PHP sockets, a login."""
    import socket
    for d in ['etc/php/8.3/fpm/pool.d', 'run/php'] + [f'etc/letsencrypt/live/{n}' for n in names]:
        os.makedirs(os.path.join(root, d), exist_ok=True)
    for n in names:
        open(os.path.join(root, f'etc/letsencrypt/live/{n}/fullchain.pem'), 'w').close()
    editor = socket.socket(socket.AF_UNIX)
    editor.bind(os.path.join(root, 'run/php', 'pagepotter-editor.sock'))
    os.makedirs(os.path.join(root, 'etc/pagepotter'), exist_ok=True)
    with open(os.path.join(root, 'etc/pagepotter/login.json'), 'w') as f:
        f.write('{"user": "learner", "hash": "x", "secret": "y"}\n')
    return [editor, php_socket(root, L)]


def test_funnel():
    print('Tailscale Funnel: one ts.net name, nginx on 127.0.0.1, no certificates')
    root = fake_root()
    pp = load(root)
    pp.tailscale_name = lambda: 'box.tail1234.ts.net'
    L = pp.Learner()
    asked, left = answers(pp, [('Domain for the website', 'other.tail1234.ts.net'),
                               ('Domain for the website', 'box.tail1234.ts.net'), ('Change any of these?', '')])
    pp.questions(L)
    check("another computer's ts.net name is asked again; this one's turns Funnel on", not left and L.funnel(),
          (left, L.a['ACCESS']))
    check('the editor: the same name, on port 8443',
          L.a['EDITOR_DOMAIN'] == 'box.tail1234.ts.net' and L.editor_url() == 'https://box.tail1234.ts.net:8443',
          L.editor_url())
    asked, left = answers(pp, [('Domain for the website', ''), ('Change any of these?', 'y'),
                               ("Folder for the website's files", ''), ('Run PHP', ''), ('Install them?', ''),
                               ('Install MariaDB', ''), ('search engines', '')])
    pp.questions(L)
    check("changing the settings doesn't ask for the editor's domain", not left and not any('editor' in q for q in asked),
          asked)
    site, editor = pp.site_config(L), pp.editor_config(L, 'config x')
    check('nginx listens on 127.0.0.1 only, without certificates or port 80',
          'listen 127.0.0.1:41080;' in site and 'listen 127.0.0.1:41081;' in editor
          and not any(x in site + editor for x in ('ssl', 'listen 80', 'listen 443')), site + editor)
    check("the site's PHP gets the cookies without the editor's login",
          'map $http_cookie $pagepotter_site_cookie' in site and 'fastcgi_param HTTP_COOKIE $pagepotter_site_cookie;' in site)
    check("PHP hears that visits are https, and the visitor's address from Tailscale",
          site.count('fastcgi_param HTTPS on;') == 1 and 'fastcgi_param HTTPS on;' in editor
          and 'set_real_ip_from 127.0.0.1;' in site + editor)
    check("the preview's script reports to the editor on 8443", 'data-editor="https://box.tail1234.ts.net:8443"' in site)

    socks = certs_and_sockets(root, pp, L, [])
    pp.checks = lambda L, login=None, mark=None: 0
    failed = pp.apply(L)
    calls = [' '.join(c) for c in pp.CALLS]
    check('apply finishes', failed == 0, failed)
    check('no certbot behind Funnel', not any(c.startswith('certbot') for c in calls), [c for c in calls if 'certbot' in c])
    check('Funnel passes 443 to the site and 8443 to the editor',
          'tailscale funnel --bg --https=443 http://127.0.0.1:41080' in calls
          and 'tailscale funnel --bg --https=8443 http://127.0.0.1:41081' in calls, [c for c in calls if 'tailscale' in c])
    settings = json.load(open(os.path.join(root, 'etc/pagepotter/editor.json')))
    check("editor.json has both addresses", (settings['site_url'], settings['editor_url'])
          == ('https://box.tail1234.ts.net', 'https://box.tail1234.ts.net:8443'), settings)
    first = open(os.path.join(root, 'var/www/box.tail1234.ts.net/index.html')).read()
    check('the first page shows where the editor is', 'https://box.tail1234.ts.net:8443' in first)

    # Later a domain of its own: the editor goes to edit.<domain>, and Funnel is switched off.
    L = pp.Learner()
    check('the answers remember Funnel', L.funnel() and L.funnel_before, L.a)
    answers(pp, [('Domain for the website', 'example.com'), ('Change any of these?', '')])
    pp.questions(L)
    check('a domain again: the editor on edit.<domain>', not L.funnel() and L.a['EDITOR_DOMAIN'] == 'edit.example.com',
          L.a)
    for n in ('example.com', 'edit.example.com'):
        os.makedirs(os.path.join(root, f'etc/letsencrypt/live/{n}'))
        open(os.path.join(root, f'etc/letsencrypt/live/{n}/fullchain.pem'), 'w').close()
    pp.CALLS.clear()
    pp.nginx_and_certificates(L, (), None)
    calls = [' '.join(c) for c in pp.CALLS]
    check('Funnel switched off', 'tailscale funnel --https=443 off' in calls and 'tailscale funnel --https=8443 off' in calls,
          calls)
    for s in socks:
        s.close()
    shutil.rmtree(root)


def free_port():
    import socket
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


def test_nginx():
    nginx = os.environ.get('PAGEPOTTER_TEST_NGINX') or shutil.which('nginx')
    if not nginx:
        print('nginx -t: skipped (no nginx here; PAGEPOTTER_TEST_NGINX=/path/to/nginx runs it)')
        return
    print('nginx -t: the files pagepotter writes, as nginx reads them')
    import re
    for mode in ('domain', 'funnel'):
        root = fake_root()
        pp = load(root)
        L = pp.Learner()
        name = 'box.tail1234.ts.net' if mode == 'funnel' else 'example.com'
        L.a.update(ACCESS=mode, SITE_DOMAIN=name, EDITOR_DOMAIN=name if mode == 'funnel' else 'edit.' + name,
                   SITE_ROOT='/var/www/' + name, PHP='yes', PRIVATE='yes', INDEXABLE='no')
        text = pp.site_config(L) + pp.editor_config(L, 'config x')
        t = os.path.join(root, 'nginx')
        os.makedirs(t + '/tmp')
        # What a server has and this computer may not: a certificate, the TLS snippet, the log folder.
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=test',
                        '-keyout', t + '/key.pem', '-out', t + '/cert.pem'], capture_output=True, check=True)
        with open(t + '/tls.conf', 'w') as f:
            f.write(pp.TLS_SNIPPET)
        with open(t + '/fastcgi_params', 'w') as f:
            f.write('fastcgi_param QUERY_STRING $query_string;\n')
        text = re.sub(r'ssl_certificate (\S+);', f'ssl_certificate {t}/cert.pem;', text)
        text = re.sub(r'ssl_certificate_key (\S+);', f'ssl_certificate_key {t}/key.pem;', text)
        text = text.replace(pp.NGX_SSL, t + '/tls.conf').replace(L.log_dir, t)
        # nginx -t also opens the ports, and 80 and 443 need root: free ones on 127.0.0.1 instead.
        text = re.sub(r'listen \[::\]:\d+( ssl)?;\n', '', text)
        text = re.sub(r'listen (\d+)( ssl)?;', lambda m: f'listen 127.0.0.1:{free_port()}{m.group(2) or ""};', text)
        with open(t + '/nginx.conf', 'w') as f:
            f.write(f'''pid {t}/nginx.pid;
events {{}}
http {{
    access_log off;
    client_body_temp_path {t}/tmp/1; proxy_temp_path {t}/tmp/2; fastcgi_temp_path {t}/tmp/3;
    uwsgi_temp_path {t}/tmp/4; scgi_temp_path {t}/tmp/5;
{text}
}}
''')
        r = subprocess.run([nginx, '-t', '-p', t, '-c', t + '/nginx.conf', '-e', t + '/error.log'], capture_output=True,
                           text=True)
        problems = [line for line in r.stderr.splitlines() if 'emerg' in line or 'warn' in line]
        check(f'nginx accepts the files ({mode})', r.returncode == 0 and not problems, r.stderr)
        shutil.rmtree(root)


def test_update():
    if not (shutil.which('git') and shutil.which('ssh-keygen')):
        print('update: skipped (needs git and ssh-keygen)')
        return
    print('update: only releases signed with a key the installed copy has')
    root = fake_root()
    pp = load(root)
    w = os.path.join(root, 'work')
    os.makedirs(w)
    env = dict(os.environ, GIT_CONFIG_GLOBAL='/dev/null', GIT_CONFIG_NOSYSTEM='1')
    saved_env = os.environ.copy()
    os.environ.update(GIT_CONFIG_GLOBAL='/dev/null', GIT_CONFIG_NOSYSTEM='1')

    def sh(*cmd, cwd=None):
        r = subprocess.run(cmd, cwd=cwd, env=env, capture_output=True, text=True)
        assert r.returncode == 0, (cmd, r.stdout, r.stderr)
        return r.stdout

    for name in ('maker', 'other'):
        sh('ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', name, '-f', f'{w}/{name}')
    line = lambda name: 'pagepotter namespaces="git" ' + ' '.join(open(f'{w}/{name}.pub').read().split()[:2]) + '\n'
    maker = f'{w}/repo'
    sh('git', 'init', '-q', '-b', 'main', maker)
    git = lambda *a: sh('git', '-c', 'user.name=Maker', '-c', 'user.email=maker@example.com', '-c', 'gpg.format=ssh', *a,
                        cwd=maker)

    def release(number, key, signers=None):
        with open(f'{maker}/VERSION', 'w') as f:
            f.write(number + '\n')
        with open(f'{maker}/allowed_signers', 'w') as f:
            f.write(signers or line('maker'))
        git('add', '-A')
        git('commit', '-q', '-m', 'v' + number)
        if key:
            git('-c', f'user.signingkey={w}/{key}', 'tag', '-s', 'v' + number, '-m', 'v' + number)
        else:
            git('tag', '-a', 'v' + number, '-m', 'v' + number)

    release('0.0.1', 'maker')
    server = f'{w}/server'
    sh('git', 'clone', '-q', maker, server)
    pp.SRC, pp.SIGNERS = server, server + '/allowed_signers'
    real = subprocess.run
    pp.run = lambda cmd, check=True, capture=False, merge=False, input=None, env=None, timeout=None: real(
        cmd, capture_output=True, text=True)

    check('nothing newer: nothing to install', pp.signed_release() is None)
    release('0.0.2', 'maker')
    check('a newer release signed by the maker is accepted', pp.signed_release() == 'v0.0.2')
    git('reset', '-q', '--hard', 'v0.0.1')   # (the maker's copy, for the next releases)
    for number, key, signers, why in (('0.0.3', None, None, 'without a signature'),
                                      ('0.0.4', 'other', line('maker') + line('other'),
                                       "signed with a key only the new release's allowed_signers has")):
        git('tag', '-d', 'v0.0.2') if number == '0.0.3' else None
        release(number, key, signers)
        try:
            pp.signed_release()
            check(f'a release {why} is refused', False, 'accepted')
        except pp.Stop as e:
            check(f'a release {why} is refused', "isn't signed with a key" in str(e), str(e))
        git('tag', '-d', 'v' + number)
        sh('git', 'tag', '-d', 'v' + number, cwd=server)
    os.environ.clear()
    os.environ.update(saved_env)
    shutil.rmtree(root)


def test_prompts():
    print('prompts: unexpected answers are asked again, Ctrl+D stops')
    import builtins
    root = fake_root()
    pp = load(root)

    def feed(*replies):   # each reply is a string, or an exception to raise
        queue = list(replies)
        asked = []

        def fake(prompt=''):
            asked.append(prompt.strip())
            r = queue.pop(0)
            if isinstance(r, BaseException):
                raise r
            return r
        builtins.input = fake
        pp.getpass.getpass = fake
        return asked, queue
    asked, left = feed('sure', 'Y')
    check('"sure" is asked again, then Y is yes', pp.ask_yn('Go ahead?', False) is True and len(asked) == 2 and not left)
    feed('')
    check('Enter takes the default', pp.ask_yn('Go ahead?', True) is True)
    feed('No')
    check('"No" is no', pp.ask_yn('Go ahead?', True) is False)
    feed(EOFError())
    try:
        pp.ask('Domain for the website')
        check('Ctrl+D stops', False)
    except pp.Stop as e:
        check('Ctrl+D at a question stops cleanly', 'nothing was changed' in str(e), str(e))
    asked, left = feed(UnicodeDecodeError('utf-8', b'\xff', 0, 1, 'bad'), 'example.com', '')
    L = pp.Learner()
    pp.questions(L)
    check('garbled bytes at the domain question are asked again', L.a['SITE_DOMAIN'] == 'example.com' and not left, asked)
    asked, left = feed('bad name!', 'learner', 'short', 'longenough1', 'different1', 'longenough1', 'longenough1')
    check('login: bad username, short and mismatched passwords are asked again',
          pp.ask_login() == ('learner', 'longenough1') and not left, asked)
    feed('learner', EOFError())
    try:
        pp.ask_login()
        check('Ctrl+D at the password stops', False)
    except pp.Stop:
        check('Ctrl+D at the password stops cleanly (no traceback)', True)
    L.a['EDITOR_DOMAIN'] = 'edit.example.com'
    asked, left = feed('')
    check("Let's Encrypt: the agreement only, no email question",
          pp.lets_encrypt_registration(L) == ['--register-unsafely-without-email'] and len(asked) == 1, asked)
    shutil.rmtree(root)


if __name__ == '__main__':
    test_prompts()
    test_questions()
    test_apply()
    test_nightly()
    test_services()
    test_funnel()
    test_nginx()
    test_update()
    print('\n' + ('all passed' if not FAILS else f'{len(FAILS)} failed: ' + '; '.join(FAILS)))
    sys.exit(1 if FAILS else 0)
