"""pagepotter: installs a site's packages after composer.json or requirements.txt changed.

systemd starts it as the owner of the site's files, in the site's folder:

    install-packages.py SITE LOG VENV STATE

composer.json goes to composer (the packages land in vendor/), requirements.txt to pip (into the
site's own Python environment, VENV). What they print goes to LOG, which the editor shows under
Errors. STATE remembers which lists are installed, so an unchanged list isn't installed again.
"""
import hashlib
import json
import os
import subprocess
import sys
import time


def stamp():
    return time.strftime('[%Y-%m-%d %H:%M:%S] ', time.gmtime())


def main(site, log_path, venv, state_path):
    log = open(log_path, 'a', encoding='utf-8')

    def entry(text):
        log.write(stamp() + text.rstrip() + '\n')
        log.flush()

    def digest(name):
        try:
            with open(os.path.join(site, name), 'rb') as f:
                return hashlib.sha256(f.read()).hexdigest()
        except OSError:
            return None

    def install(name, cmd):
        entry(f'Installing the packages in {name}…')
        try:
            r = subprocess.run(cmd, cwd=site, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
                               timeout=840)
            output, code = r.stdout.strip(), r.returncode
        except subprocess.TimeoutExpired:
            output, code = 'It took too long (over 14 minutes) and was stopped.', -1
        except FileNotFoundError:
            output, code = f'{cmd[0]} is missing on the server; "sudo pagepotter setup" installs it.', -1
        last = '\n'.join(output.splitlines()[-40:])
        entry((f'Installed the packages in {name}.' if code == 0 else f'Installing the packages in {name} failed.')
              + ('\n' + last if last else ''))
        return code == 0

    try:
        with open(state_path, encoding='utf-8') as f:
            state = json.load(f)
    except (OSError, ValueError):
        state = {}
    h = digest('composer.json')
    if h and h != state.get('composer.json'):
        lock = os.path.join(site, 'composer.lock')
        current = os.path.exists(lock) and os.path.getmtime(lock) >= os.path.getmtime(os.path.join(site, 'composer.json'))
        # The list changed since composer.lock was written: work out the versions again.
        if install('composer.json', ['composer', 'install' if current else 'update', '--no-dev', '--no-scripts',
                                     '--no-plugins', '--no-interaction', '--no-progress', '--no-ansi']):
            state['composer.json'] = h
    h = digest('requirements.txt')
    if h and h != state.get('requirements.txt') and os.path.isdir(venv):
        if install('requirements.txt', [venv + '/bin/pip', 'install', '--no-input', '--no-cache-dir',
                                        '-r', 'requirements.txt']):
            state['requirements.txt'] = h
            with open(os.path.join(venv, 'restart'), 'w', encoding='utf-8') as f:
                f.write(stamp() + '\n')   # the Python app starts again, with the new packages
    with open(state_path, 'w', encoding='utf-8') as f:
        json.dump(state, f)


if __name__ == '__main__':
    if len(sys.argv) != 5:
        sys.exit('usage: install-packages.py SITE LOG VENV STATE')
    main(*sys.argv[1:])
