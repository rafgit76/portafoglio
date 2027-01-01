"""Publish a reviewed release delta via explicit FTPS from GitHub Actions."""
import ftplib
import hashlib
import http.client
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import ssl
import subprocess
import sys

HOST = 'ftplnx02.aruba.it'
ROOT = '/www.raffimac.it/apps/portafoglio'
WEBSITE = 'www.raffimac.it'
PREFIX = '/apps/portafoglio/'
# Only application files. A new endpoint needs a deliberate allowlist change.
PAGES = set(('account account_history ai_report ai_report_view andamento asset assets '
             'bootstrap changelog compare credit_lines dashboard dossiers earnings '
             'earnings_event fineco_import_api index snapshot snapshots upload').split())


def require(condition, reason):
    if not condition:
        raise RuntimeError(reason)


def sha(data):
    return hashlib.sha256(data).hexdigest() if data is not None else None


def git(*args):
    return subprocess.check_output(['git', *args])


def allowed(name):
    return (name in {'VERSION', 'config/changelog.php', 'config/config.php', 'config/asset_classifications.php'}
            or name in {page + '.php' for page in PAGES}
            or bool(re.fullmatch(r'(lib|partials)/[a-z0-9_]+\.php|assets/(vendor/)?[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*\.(css|js|svg|png|jpg|webp|woff2?)', name)))


def release():
    current, base = git('log', '--first-parent', '-2', '--format=%H', '--', 'VERSION').decode().splitlines()
    names = git('diff', '--no-renames', '--name-only', '-z', base, 'HEAD').decode().split('\0')
    files = {}
    for name in filter(None, names):
        if name.startswith(('tests/', 'deploy/', 'docs/', '.github/')) or name.endswith('.md'):
            continue
        require(allowed(name), 'Modifica fuori dal perimetro del deploy applicativo')
        path = Path(name)
        require(path.is_file() and not path.is_symlink() and path.resolve() == path.absolute(),
                f'File assente o non regolare: {name}')
        data = path.read_bytes()
        require(data == git('show', 'HEAD:' + name), f'File locale modificato: {name}')
        old = git('show', base + ':' + name) if git('ls-tree', base, '--', name) else None
        files[name] = (old, data)
    version = files['VERSION'][1].decode().strip()
    require(re.fullmatch(r'\d+\.\d+\.\d+', version) and git('show', current + ':VERSION') == files['VERSION'][1],
            'Versione non valida')
    require(f"'app_version' => '{version}'" in Path('config/config.php').read_text(), 'Versione config incoerente')
    print(f'Versione {version}, base Git {base[:12]}, {len(files)} file da controllare', flush=True)
    return version, files


class ArubaFTPS(ftplib.FTP_TLS):
    # Some servers require the protected passive connection to reuse the TLS session.
    def ntransfercmd(self, cmd, rest=None):
        require(self._prot_p, 'Canale dati non protetto')
        sock, size = ftplib.FTP.ntransfercmd(self, cmd, rest)
        return self.context.wrap_socket(sock, server_hostname=self.host, session=self.sock.session), size

    def entry(self, parent, name):
        try:
            entries = [(n, f.get('type')) for n, f in self.mlsd(parent)]
        except ftplib.error_perm as error:
            if str(error)[:3] not in ('500', '501', '502', '504'):
                raise
            lines = []
            self.retrlines('LIST ' + parent, lines.append)
            entries = []
            for line in lines:
                if line.startswith('total '):
                    continue
                parts = line.split(None, 8)
                require(len(parts) == 9, 'Formato FTP LIST inatteso')
                entries.append((parts[8].split(' -> ')[0], {'d': 'dir', '-': 'file'}.get(line[0])))
        matches = [kind for n, kind in entries if n == name]
        require(len(matches) <= 1, 'Risultato FTP ambiguo')
        if not matches:
            return 'absent'
        require(matches[0] in ('dir', 'file'), 'Link o tipo remoto non consentito')
        return matches[0]

    def read(self, name):
        parent = ROOT
        path = PurePosixPath(name)
        for part in path.parts[:-1]:
            require(self.entry(parent, part) == 'dir', f'Cartella non valida: {part}')
            parent += '/' + part
        kind = self.entry(parent, path.name)
        if kind == 'absent':
            return None
        require(kind == 'file', f'File remoto non regolare: {name}')
        result = io.BytesIO()
        self.retrbinary('RETR ' + ROOT + '/' + name, result.write)
        return result.getvalue()


def check_installation(ftp):
    for marker in ('bootstrap.php', 'ai_report.php', 'index.php'):
        require(ftp.entry(ROOT, marker) == 'file', 'Installazione Aruba non riconosciuta')
    installed = json.loads(ftp.read('vendor/composer/installed.json'))
    locked = json.loads(Path('composer.lock').read_bytes())
    def versions(info):
        return {p['name']: (p['version'], p['source']['reference']) for p in info['packages']}
    require(versions(installed) == versions(locked), 'Dipendenze remote diverse dal lockfile')


def prepare(ftp, files, backup):
    plan = {}
    for name, (old, data) in files.items():
        remote = ftp.read(name)
        if remote == data:
            continue
        # The repository is public. Only archive bytes already present in Git,
        # allowing for Windows CRLF checkouts of the previous release.
        previous = (None,) if old is None else (old, old.replace(b'\r\n', b'\n').replace(b'\n', b'\r\n'))
        require(remote in previous, f'Versione inattesa su Aruba: {name}. Nessuna scrittura.')
        if remote is not None:
            dest = backup / 'before' / name
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(remote)
        plan[name] = {'before': sha(remote), 'after': sha(data)}
        print('Nuovo' if remote is None else 'Aggiorna', name, flush=True)
    (backup / 'plan.json').write_text(json.dumps(plan, indent=2))
    print(f'Piano verificato: {len(plan)} differenze', flush=True)


def publish(ftp, files, backup):
    plan = json.loads((backup / 'plan.json').read_text())
    require(plan.keys() <= files.keys(), 'Piano non valido')
    staged = {}
    run_id = secrets.token_hex(12)

    def activation_order(name):
        if name == 'VERSION':
            return (5, name)
        if name.startswith(('lib/', 'partials/')) and plan[name]['before'] is None:
            return (0, name)
        if name.startswith('assets/'):
            return (1, name)
        if name.startswith('lib/'):
            return (2, name)
        if name.startswith('partials/'):
            return (4, name)
        return (3, name)

    order = sorted(plan, key=activation_order)
    for name, (_, data) in files.items():
        expected = sha(data)
        if name in plan:
            require(plan[name]['after'] == expected, 'Pacchetto modificato')
            expected = plan[name]['before']
            if expected is not None:
                require(sha((backup / 'before' / name).read_bytes()) == expected, 'Backup alterato')
        require(sha(ftp.read(name)) == expected, f'Modifica concorrente: {name}')
    for name in order:
        path = PurePosixPath(name)
        tmp = str(path.with_name('.deploy-' + run_id + '-' + path.name))
        data = files[name][1]
        ftp.storbinary('STOR ' + ROOT + '/' + tmp, io.BytesIO(data))
        require(ftp.read(tmp) == data, f'Verifica temporanea fallita: {name}')
        staged[name] = tmp
    for name in order:
        require(sha(ftp.read(name)) == plan[name]['before'], f'Modifica concorrente: {name}')
        print('Attivazione', name, flush=True)
        ftp.rename(ROOT + '/' + staged[name], ROOT + '/' + name)
        require(ftp.read(name) == files[name][1], f'Verifica finale fallita: {name}')
        print('Verificato', name, flush=True)


def verify_site(version, files):
    def get(path):
        connection = http.client.HTTPSConnection(WEBSITE, timeout=30)
        try:
            connection.request('GET', PREFIX + path + '?deploy=' + secrets.token_hex(12))
            response = connection.getresponse()
            require(response.status == 200, f'HTTPS {response.status} su {path}')
            return response.read()
        finally:
            connection.close()
    require(get('VERSION').strip() == version.encode(), 'VERSION pubblica inattesa')
    home = get('index.php')
    require(b'Portfolio Investimenti' in home and version.encode() in home, 'Home non verificata')
    if 'assets/theme.js' in files:
        require(b'theme-toggle' in home and b'/assets/theme.js' in home, 'Selettore assente')
        for path in ('assets/theme.js', 'assets/style.css'):
            require(get(path) == files[path][1], f'Asset pubblico diverso: {path}')
    print(f'Pubblicazione {version} verificata via HTTPS')


def main(mode):
    version, files = release()
    require(mode in ('prepare', 'publish'), 'Modalita non valida')
    if mode == 'publish':
        require(os.environ.get('CONFIRM') == 'PUBBLICA ' + version, 'Conferma versione errata')
    backup = Path(os.environ['RUNNER_TEMP']) / 'aruba-backup'
    if mode == 'prepare':
        backup.mkdir()
    user = os.environ.get('ARUBA_FTP_USERNAME')
    password = os.environ.get('ARUBA_FTP_PASSWORD')
    require(user and password, 'Segreti Actions mancanti')
    with ArubaFTPS(context=ssl.create_default_context(), timeout=45) as ftp:
        ftp.connect(HOST, 21)
        ftp.login(user, password)
        ftp.prot_p()
        check_installation(ftp)
        if mode == 'prepare':
            prepare(ftp, files, backup)
        else:
            publish(ftp, files, backup)
    if mode == 'publish':
        verify_site(version, files)


if __name__ == '__main__':
    try:
        main(sys.argv[1])
    except RuntimeError as error:
        sys.exit(str(error))
    except Exception as error:
        # Never log arbitrary server replies or sensitive data in a public job.
        sys.exit('Operazione Aruba interrotta: ' + type(error).__name__)
