"""pagepotter: runs a site's Python app (app.py, a Flask app) for nginx.

systemd starts it as the site's user, in the site's folder:

    python-app.py SOCKET LOG RESTART_FLAG

This process holds the socket nginx talks to and runs the app in a second process, which it
starts again when a .py file in the site changes (or RESTART_FLAG does, after new packages), so a
save in the editor shows on the next page load. Requests that come in meanwhile wait on the
socket. Mistakes go to LOG, which the editor shows under Errors, and onto the page, like PHP's
errors; so does what print() prints.
"""
import os
import pwd
import signal
import socket
import subprocess
import sys
import time
import traceback

sys.dont_write_bytecode = True   # the site's folder isn't the app's to write in
SKIP_DIRS = {'private', 'vendor', 'node_modules', '__pycache__', 'static'}
CHECK_PATH = '/pagepotter-check-python'   # pagepotter's own check, after setup
NO_APP = '''Python is on for this site, but there is no app.py yet.

Make a file called app.py in the site's main folder, for example:

from flask import Flask

app = Flask(__name__)


@app.route('/')
def home():
    return '<h1>Hello from Python!</h1>'

Save it, and this page shows what home() returns.
'''
LOG = None


def stamp():
    return time.strftime('[%Y-%m-%d %H:%M:%S] ', time.gmtime())


def report(text):
    LOG.write(stamp() + text.rstrip() + '\n')
    LOG.flush()


# --- the process that holds the socket ------------------------------------------------------
def watched(site, flag):
    """When the site's .py files and the restart flag last changed."""
    seen = {}
    for folder, dirs, files in os.walk(site):
        dirs[:] = [d for d in dirs if d not in SKIP_DIRS and not d.startswith('.')]
        for name in files:
            if name.endswith('.py'):
                path = os.path.join(folder, name)
                try:
                    seen[path] = os.stat(path).st_mtime_ns
                except OSError:
                    pass
    try:
        seen[flag] = os.stat(flag).st_mtime_ns
    except OSError:
        pass
    return seen


def keeper(sock_path, log_path, flag):
    try:
        os.unlink(sock_path)
    except FileNotFoundError:
        pass
    sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    sock.bind(sock_path)
    os.chmod(sock_path, 0o666)   # nginx connects as another user
    sock.listen(64)
    site = os.getcwd()
    child, started, last = None, 0.0, watched(site, flag)

    def stop(*_):
        if child is not None:
            child.terminate()
        sys.exit(0)
    signal.signal(signal.SIGTERM, stop)
    while True:
        if child is None or child.poll() is not None:
            if child is not None and time.time() - started < 2:
                time.sleep(2)   # it stopped right away: don't start it again in a tight loop
            child = subprocess.Popen([sys.executable, '-I', os.path.abspath(__file__), '--serve',
                                      str(sock.fileno()), sock_path, log_path], pass_fds=[sock.fileno()])
            started = time.time()
        time.sleep(0.5)
        now = watched(site, flag)
        if now != last:   # the code changed: the next request gets the new version
            last = now
            child.terminate()
            try:
                child.wait(5)
            except subprocess.TimeoutExpired:
                child.kill()
                child.wait()
            child = None


# --- the process that runs the app ----------------------------------------------------------
class Lines:
    """print() and warnings: each line goes to the log with the time, so the editor shows it."""

    def __init__(self):
        self.buf = ''

    def write(self, text):
        self.buf += text
        while '\n' in self.buf:
            line, self.buf = self.buf.split('\n', 1)
            report(line)
        return len(text)

    def flush(self):
        LOG.flush()


def message(status, text):
    body = text.encode('utf-8')

    def app(environ, start_response):
        start_response('200 OK' if status == 200 else '500 Internal Server Error',
                       [('Content-Type', 'text/plain; charset=utf-8'), ('Content-Length', str(len(body)))])
        return [body]
    return app


def failed():
    """Report the exception being handled. Only the lines in the site's own files are shown:
    Flask's and pagepotter's would hide the one that matters."""
    kind, value, tb = sys.exc_info()
    site = os.getcwd() + os.sep
    frames = [f for f in traceback.extract_tb(tb) if f.filename.startswith(site)]
    text = ('Traceback (most recent call last):\n' + ''.join(traceback.format_list(frames)) if frames else '')
    text += ''.join(traceback.format_exception_only(kind, value))
    report(text)
    return 'Python error (the editor shows it under Errors too):\n\n' + text


def load():
    """The learner's app, or a stand-in page that says why it can't run."""
    try:
        import app as module
    except ModuleNotFoundError as e:
        if e.name == 'app':
            return message(200, NO_APP)
        return message(500, failed())
    except BaseException:   # a SyntaxError, or a mistake that runs when app.py loads
        return message(500, failed())
    flask_app = getattr(module, 'app', None)
    if not callable(flask_app):
        text = 'app.py has no app to run. It needs a line like this one:\n\napp = Flask(__name__)\n'
        report(text)
        return message(500, text)
    if hasattr(flask_app, 'config'):
        flask_app.config['TEMPLATES_AUTO_RELOAD'] = True   # a saved template shows on the next load
        flask_app.config['PROPAGATE_EXCEPTIONS'] = True    # mistakes come to checked() below
    return flask_app


def checked(app):
    """A mistake while answering a request shows on the page and goes to the log."""
    def wrapped(environ, start_response):
        if environ.get('PATH_INFO') == CHECK_PATH:
            body = f'pagepotter python ok user={pwd.getpwuid(os.geteuid()).pw_name}\n'.encode()
            start_response('200 OK', [('Content-Type', 'text/plain'), ('Content-Length', str(len(body)))])
            return [body]
        try:
            return app(environ, start_response)
        except Exception:
            body = failed().encode('utf-8')
            start_response('500 Internal Server Error', [('Content-Type', 'text/plain; charset=utf-8'),
                                                         ('Content-Length', str(len(body)))], sys.exc_info())
            return [body]
    return wrapped


def serve(fd, sock_path, log_path):
    global LOG
    LOG = open(log_path, 'a', encoding='utf-8', errors='replace')
    sys.stdout = sys.stderr = Lines()
    sys.path.insert(0, os.getcwd())
    app = load()
    import logging
    from werkzeug.serving import make_server
    logging.getLogger('werkzeug').setLevel(logging.ERROR)   # no line per request, only problems
    make_server('unix://' + sock_path, 0, checked(app), threaded=True, fd=fd).serve_forever()


if __name__ == '__main__':
    if len(sys.argv) == 5 and sys.argv[1] == '--serve':
        serve(int(sys.argv[2]), sys.argv[3], sys.argv[4])
    elif len(sys.argv) == 4:
        keeper(*sys.argv[1:])
    else:
        sys.exit('usage: python-app.py SOCKET LOG RESTART_FLAG')
