#!/usr/bin/env python3
"""Guarda local dos registros do Caddy. Python 3.12/stdlib; somente root.

Não acessa Laravel, banco, credenciais ou APIs. Ver operação e limites em
docs/operations/legal-access-records.md. Datas de teste são injetadas pela API
Python, nunca por opção CLI em produção.
"""

import argparse
import calendar
import datetime as dt
import fcntl
import getpass
import gzip
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time
import uuid

UTC = dt.timezone.utc
DEFAULT_ROOT = Path('/var/lib/n1rota-legal/records')
DEFAULT_BACKUP = Path('/var/lib/n1rota-legal/backup')
RAW_KEYS = {'level', 'ts', 'logger', 'msg', 'request', 'application'}
RECORD_KEYS = {'v', 'app', 'at', 'ip', 'port', 'transport'}


def utcnow():
    return dt.datetime.now(UTC)


def stamp(value):
    return value.astimezone(UTC).isoformat(timespec='microseconds').replace('+00:00', 'Z')


def date(value):
    parsed = dt.datetime.fromisoformat(value.replace('Z', '+00:00'))
    if parsed.tzinfo is None:
        raise ValueError('Data sem fuso')
    return parsed.astimezone(UTC)


def expires(value):
    """Seis meses de calendário, ajustando o último dia (31/08 -> 28/02)."""
    year, month = divmod(value.year * 12 + value.month - 1 + 6, 12)
    month += 1
    return value.replace(year=year, month=month,
                         day=min(value.day, calendar.monthrange(year, month)[1]))


def encoded(value):
    return (json.dumps(value, separators=(',', ':'), sort_keys=True) + '\n').encode()


def private(path, directory=False):
    if path.is_symlink():
        raise ValueError('Link simbólico recusado')
    if directory:
        path.mkdir(mode=0o700, parents=True, exist_ok=True)
    info = path.stat()
    if info.st_uid != os.geteuid() or info.st_mode & 0o077:
        raise PermissionError('Proprietário ou permissões incompatíveis')


def atomic(path, content):
    tmp = path.with_name(path.name + '.partial-' + uuid.uuid4().hex)
    try:
        with tmp.open('xb') as out:
            os.chmod(tmp, 0o600)
            out.write(content)
            out.flush()
            os.fsync(out.fileno())
        os.replace(tmp, path)
        fd = os.open(path.parent, os.O_DIRECTORY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)
    finally:
        tmp.unlink(missing_ok=True)


def digest(path):
    with path.open('rb') as source:
        return hashlib.file_digest(source, 'sha256').hexdigest()


def atomic_copy(source, destination):
    tmp = destination.with_name(destination.name + '.partial-' + uuid.uuid4().hex)
    try:
        with source.open('rb') as original, tmp.open('xb') as target:
            os.chmod(tmp, 0o600)
            shutil.copyfileobj(original, target, length=1024 * 1024)
            target.flush()
            os.fsync(target.fileno())
        os.replace(tmp, destination)
    finally:
        tmp.unlink(missing_ok=True)


def normalize(raw):
    if set(raw) != RAW_KEYS or set(raw['request']) != {'remote_ip', 'remote_port', 'proto'}:
        raise ValueError('Schema inesperado do Caddy; preservar origem e interromper')
    if (raw['application'] != 'n1rota' or raw['msg'] != 'handled request'
            or raw['level'] not in ('info', 'error')
            or raw['logger'] != 'http.log.access.n1rota_legal'):
        raise ValueError('Identidade do logger inesperada')
    request = raw['request']
    ip = str(ipaddress.ip_address(request['remote_ip']))
    port = int(request['remote_port'])
    if not 0 < port <= 65535 or request['proto'] not in ('HTTP/1.0', 'HTTP/1.1', 'HTTP/2.0', 'HTTP/3.0'):
        raise ValueError('Par de origem/protocolo inválido')
    return {'v': 1, 'app': 'n1rota', 'at': stamp(dt.datetime.fromtimestamp(raw['ts'], UTC)),
            'ip': ip, 'port': port, 'transport': 'quic' if request['proto'] == 'HTTP/3.0' else 'tcp'}


def records(path, raw=False, snapshot=False):
    opener = gzip.open if path.suffix == '.gz' else open
    limit = path.stat().st_size if snapshot and path.suffix != '.gz' else None
    with opener(path, 'rb') as source:
        for line in iter(lambda: source.readline(8193), b''):
            if limit is not None and source.tell() > limit:
                break
            if not line.endswith(b'\n') and snapshot:
                break  # Somente a cópia de contingência aceita prefixo completo.
            if len(line) > 8192 or not line.endswith(b'\n'):
                raise ValueError('Linha inválida; nenhum descarte autorizado')
            item = json.loads(line)
            if raw:
                item = normalize(item)
            if (set(item) != RECORD_KEYS or item['v'] != 1 or item['app'] != 'n1rota'
                    or item['transport'] not in ('tcp', 'quic') or not 0 < item['port'] <= 65535):
                raise ValueError('Registro inválido')
            ipaddress.ip_address(item['ip'])
            date(item['at'])
            yield item


def opened(path):
    """Nunca remover um inode que qualquer processo do host ainda mantém aberto."""
    target = path.stat()
    for entry in Path('/proc').glob('[0-9]*/fd/*'):
        try:
            info = entry.stat()
            if (info.st_dev, info.st_ino) == (target.st_dev, target.st_ino):
                return True
        except (FileNotFoundError, ProcessLookupError):
            continue
    return False


class Store:
    def __init__(self, root, backup, actor, authority, now=None):
        self.root, self.backup = Path(root), Path(backup)
        if self.root.resolve() == self.backup.resolve() or self.root.resolve() in self.backup.resolve().parents or self.backup.resolve() in self.root.resolve().parents:
            raise ValueError('Diretórios de guarda e backup devem ser separados')
        if not re.fullmatch(r'[A-Za-z0-9_.@-]{1,100}', actor) or not re.fullmatch(r'[A-Za-z0-9_.:/-]{1,160}', authority):
            raise ValueError('Responsável/referência inválidos')
        self.actor, self.authority = actor, authority
        self.now = now or utcnow()
        for location in (self.root, self.backup, self.root / 'incoming', self.root / 'archive', self.root / 'holds', self.backup / 'archive', self.backup / 'live', self.backup / 'holds', self.backup / 'audit'):
            private(location, True)
        self.lock = (self.root / '.lock').open('a')
        os.chmod(self.root / '.lock', 0o600)
        fcntl.flock(self.lock, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def close(self):
        self.lock.close()

    def audit(self, action, **details):
        # Um arquivo por operação: evita arquivo append infinito e permite retenção.
        folder = self.root / 'audit'
        private(folder, True)
        body = {'at': stamp(utcnow()), 'actor': self.actor, 'uid': os.geteuid(),
                'os_user': getpass.getuser(), 'authority': self.authority,
                'action': action, **details}
        name = uuid.uuid4().hex + '.json'
        atomic(folder / name, encoded(body))
        atomic(self.backup / 'audit' / name, encoded(body))

    def package(self, destination, items):
        tmp = destination.with_name(destination.name + '.partial-' + uuid.uuid4().hex)
        count, earliest, latest = 0, None, None
        try:
            with tmp.open('xb') as target:
                os.chmod(tmp, 0o600)
                with gzip.GzipFile(fileobj=target, mode='wb', mtime=0) as zipped:
                    for item in items:
                        when = date(item['at'])
                        earliest = min(earliest, when) if earliest else when
                        latest = max(latest, when) if latest else when
                        zipped.write(encoded(item))
                        count += 1
                target.flush()
                os.fsync(target.fileno())
            if not count:
                return None
            os.replace(tmp, destination)
            meta = {'sha256': digest(destination), 'count': count,
                    'first': stamp(earliest), 'last': stamp(latest),
                    'expires': stamp(expires(latest))}
            atomic(destination.with_suffix('.meta'), encoded(meta))
            self.verify_file(destination)
            return meta
        finally:
            tmp.unlink(missing_ok=True)

    def verify_file(self, path):
        private(path)
        metadata = path.with_suffix('.meta')
        private(metadata)
        meta = json.loads(metadata.read_text())
        if digest(path) != meta['sha256']:
            raise ValueError('Integridade divergente; interromper')
        count, first, last = 0, None, None
        for item in records(path):
            value = date(item['at'])
            first = min(first, value) if first else value
            last = max(last, value) if last else value
            count += 1
        if (count != meta['count'] or not count or stamp(first) != meta['first']
                or stamp(last) != meta['last'] or stamp(expires(last)) != meta['expires']):
            raise ValueError('Metadados divergentes; interromper')
        return meta

    def mirror(self, path, folder):
        self.verify_file(path)
        target = folder / path.name
        atomic_copy(path, target)
        atomic(target.with_suffix('.meta'), path.with_suffix('.meta').read_bytes())
        self.verify_file(target)

    def capacity(self):
        disk = shutil.disk_usage(self.root)
        # Orçamento explícito: 12 GiB, primário + backup. Não é quota de descarte.
        used = sum(p.stat().st_size for folder in (self.root, self.backup) for p in folder.rglob('*') if p.is_file())
        critical = disk.free < 2 * 1024**3 or used >= 12 * 1024**3
        warning = disk.free < 5 * 1024**3 or used >= 9 * 1024**3
        self.audit('capacity', bytes=used, free=disk.free, state='critical' if critical else 'warning' if warning else 'ok')
        if critical:
            raise RuntimeError('Capacidade crítica; não apagar registros nem tentar reload')
        return 'warning' if warning else 'ok'

    def maintain(self, reload=True):
        if reload:
            result = subprocess.run(['timedatectl', 'show', '--property=NTPSynchronized', '--value'], check=True, capture_output=True, text=True)
            if result.stdout.strip() != 'yes':
                raise RuntimeError('Relógio sem sincronização confirmada; descarte suspenso')
        # Libera somente pacotes comprovadamente vencidos antes de avaliar
        # capacidade: evita travar o próprio descarte em um pico de ocupação.
        self.purge_expired()
        self.capacity()
        state_path = self.root / 'state.json'
        state = json.loads(state_path.read_text()) if state_path.exists() else {}
        if reload and state.get('rotation_day') != self.now.date().isoformat():
            self.audit('rotate_start')
            subprocess.run(['docker', 'exec', 'nissitech-edge-caddy-1', 'caddy', 'reload', '--force', '--config', '/etc/caddy/Caddyfile', '--adapter', 'caddyfile'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            state['rotation_day'] = self.now.date().isoformat()
            self.audit('rotate_done')
        for source in sorted((self.root / 'incoming').glob('access-*.jsonl*')):
            private(source)
            if not re.fullmatch(r'access-[0-9]+(?:-[0-9T:.\-Z]+)?\.jsonl(?:\.gz)?', source.name):
                raise ValueError('Nome de segmento inesperado')
            # Evita corrida com compressão/rename do lumberjack e writers abertos.
            stable = self.now.timestamp() - source.stat().st_mtime >= 300 and not opened(source)
            target_folder = self.root / 'archive' if stable else self.backup / 'live'
            target = target_folder / (source.name + '.gz')
            self.audit('capture_start', file=source.name, mode='seal' if stable else 'snapshot')
            started = time.monotonic()
            meta = self.package(target, records(source, raw=True, snapshot=not stable))
            if meta and stable:
                self.mirror(target, self.backup / 'archive')
                # Revalida inode antes de excluir a origem: sem copytruncate.
                if not opened(source):
                    source.unlink()
                    (self.backup / 'live' / target.name).unlink(missing_ok=True)
                    (self.backup / 'live' / target.name).with_suffix('.meta').unlink(missing_ok=True)
            self.audit('capture_done', file=source.name, count=meta['count'] if meta else 0, duration_ms=round((time.monotonic()-started)*1000))
        self.purge_expired()
        if state.get('integrity_day') != self.now.date().isoformat():
            self.verify()
            state['integrity_day'] = self.now.date().isoformat()
        state['last_success'] = stamp(self.now)
        self.audit('maintain_done')
        atomic(state_path, encoded(state))

    def purge_expired(self):
        # Um backup live que corresponde a rotação nativa já selada não deve
        # ficar eternamente; também obedece ao prazo, independentemente da origem.
        for folder in (self.root / 'archive', self.backup / 'archive', self.backup / 'live'):
            for file in folder.glob('*.gz'):
                metadata = file.with_suffix('.meta')
                private(metadata)
                if date(json.loads(metadata.read_text())['expires']) <= self.now:
                    self.verify_file(file)
                    self.audit('purge', file=file.name, area=folder.name, sha256=digest(file))
                    file.unlink()
                    metadata.unlink()
        for directory in (self.root / 'holds', self.backup / 'holds'):
            for file in directory.glob('*.gz'):
                private(file.with_suffix('.hold'))
                hold = json.loads(file.with_suffix('.hold').read_text())
                if hold['released'] and date(self.verify_file(file)['expires']) <= self.now:
                    self.audit('purge_released_hold', file=file.name, area=directory.parent.name)
                    for suffix in ('.gz', '.meta', '.hold'):
                        (directory / file.with_suffix(suffix).name).unlink(missing_ok=True)
        for directory in (self.root / 'audit', self.backup / 'audit'):
            for item in directory.glob('*.json'):
                private(item)
                if expires(date(json.loads(item.read_text())['at'])) <= self.now:
                    item.unlink()
    def selected(self, start, end, ip=None):
        # Inclui segmentos ativos: não depende da próxima execução do job.
        sources = list((self.root / 'archive').glob('*.gz'))
        sources += list((self.root / 'holds').glob('*.gz'))
        sources += list((self.root / 'incoming').glob('access-*.jsonl*'))
        # Não deduplicar por IP+tempo: dois acessos reais podem ser iguais.
        # Holds podem conter cópias; o export identifica seu arquivo de origem.
        for source in sorted(sources):
            private(source)
            raw = source.parent.name == 'incoming'
            if not raw:
                self.verify_file(source)
            self.audit('read_start', file=source.name)
            started = time.monotonic()
            count = 0
            try:
                for item in records(source, raw=raw, snapshot=raw):
                    if start <= date(item['at']) <= end and (ip is None or item['ip'] == ip):
                        count += 1
                        yield source.name, item
            finally:
                self.audit('read_end', file=source.name, duration_ms=round((time.monotonic()-started)*1000), count=count)

    def hold(self, reference, start, end):
        if not re.fullmatch(r'[A-Za-z0-9_-]{1,80}', reference) or start > end or end > self.now:
            raise ValueError('Hold exige referência e intervalo passado válido')
        target = self.root / 'holds' / (reference + '.gz')
        if target.exists() or target.with_suffix('.hold').exists():
            raise ValueError('Referência de hold já utilizada')
        self.audit('hold_start', reference=reference)
        meta = self.package(target, (item for _, item in self.selected(start, end)))
        if not meta:
            raise ValueError('Nenhum registro localizado; preservação não confirmada')
        atomic(target.with_suffix('.hold'), encoded({'authority': self.authority, 'released': False, 'start': stamp(start), 'end': stamp(end)}))
        self.mirror(target, self.backup / 'holds')
        atomic((self.backup / 'holds' / target.name).with_suffix('.hold'), target.with_suffix('.hold').read_bytes())
        self.audit('hold_done', reference=reference, count=meta['count'])

    def release(self, reference):
        if not re.fullmatch(r'[A-Za-z0-9_-]{1,80}', reference):
            raise ValueError('Referência inválida')
        file = self.root / 'holds' / (reference + '.hold')
        private(file)
        body = json.loads(file.read_text())
        self.audit('release_hold', reference=reference)
        body['released'] = True
        body['release_authority'] = self.authority
        atomic(file, encoded(body))
        atomic(self.backup / 'holds' / file.name, encoded(body))

    def export(self, request, destination):
        private(request)
        criteria = json.loads(request.read_text())
        start, end = date(criteria['start']), date(criteria['end'])
        if start > end:
            raise ValueError('Intervalo inválido')
        ip = str(ipaddress.ip_address(criteria['ip'])) if criteria.get('ip') else None
        destination = destination.absolute()
        private(destination.parent)
        # Nunca exportar em incoming, diretório público ou caminho existente.
        if destination.exists() or destination.is_symlink() or destination.parent != Path('/root') and 'exports' not in destination.parent.parts:
            raise ValueError('Destino deve ser novo, em /root ou diretório exports privado')
        self.audit('export_start', file=destination.name)
        count = 0
        with destination.open('xb') as target:
            os.chmod(destination, 0o600)
            for name, item in self.selected(start, end, ip):
                target.write(encoded({'segment': name, **item}))
                count += 1
            target.flush()
            os.fsync(target.fileno())
        self.audit('export_done', file=destination.name, count=count, sha256=digest(destination))

    def verify(self):
        self.audit('verify_start')
        for folder in (self.root / 'archive', self.root / 'holds', self.backup / 'archive', self.backup / 'holds', self.backup / 'live'):
            for file in folder.glob('*.gz'):
                if folder.name == 'holds':
                    private(file.with_suffix('.hold'))
                    hold = json.loads(file.with_suffix('.hold').read_text())
                    if type(hold.get('released')) is not bool:
                        raise ValueError('Estado da preservação inválido')
                self.audit('integrity_read_start', file=file.name)
                started = time.monotonic()
                self.verify_file(file)
                self.audit('integrity_read_done', file=file.name, duration_ms=round((time.monotonic()-started)*1000))
        self.audit('verify_done')

    def restore(self):
        # Somente em diretório NOVO; não sobrescreve registros existentes.
        if any(any((self.root / area).iterdir()) for area in ('archive', 'holds', 'incoming')):
            raise ValueError('Restauração exige destino vazio e escritor parado')
        self.verify()
        self.audit('restore_start')
        for area in ('archive', 'live', 'holds'):
            for file in (self.backup / area).glob('*.gz'):
                meta = self.verify_file(file)
                hold_file = file.with_suffix('.hold')
                hold = json.loads(hold_file.read_text()) if hold_file.exists() else None
                if date(meta['expires']) <= self.now and (not hold or hold['released']):
                    continue
                folder = self.root / ('holds' if area == 'holds' else 'archive')
                target = folder / (('snapshot-' if area == 'live' else '') + file.name)
                self.mirror(file, folder) if area != 'live' else self.copy_as(file, target)
                if hold:
                    atomic(target.with_suffix('.hold'), hold_file.read_bytes())
        self.audit('restore_done')

    def copy_as(self, source, target):
        atomic_copy(source, target)
        atomic(target.with_suffix('.meta'), source.with_suffix('.meta').read_bytes())
        self.verify_file(target)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=('maintain', 'verify', 'hold', 'release', 'export', 'restore', 'health'))
    parser.add_argument('--root', type=Path, default=DEFAULT_ROOT)
    parser.add_argument('--backup', type=Path, default=DEFAULT_BACKUP)
    parser.add_argument('--actor', required=True, help='Identificação individual do operador autorizado')
    parser.add_argument('--authority', required=True, help='Referência interna da autorização/ordem; sem dados pessoais')
    parser.add_argument('--reference')
    parser.add_argument('--start')
    parser.add_argument('--end')
    parser.add_argument('--request', type=Path)
    parser.add_argument('--output', type=Path)
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Somente root via SSH/sudo autorizado')
    if args.root == DEFAULT_ROOT and not os.path.ismount(DEFAULT_ROOT.parent):
        parser.error('Volume dedicado não montado; não criar arquivos no disco da aplicação')
    os.umask(0o077)
    store = None
    try:
        store = Store(args.root, args.backup, args.actor, args.authority)
        store.audit('command_start', command=args.command)
        if args.command == 'maintain':
            store.maintain()
        elif args.command == 'hold':
            store.hold(args.reference, date(args.start), date(args.end))
        elif args.command == 'release':
            store.release(args.reference)
        elif args.command == 'export':
            store.export(args.request, args.output)
        elif args.command == 'health':
            state = json.loads((store.root / 'state.json').read_text())
            if store.now - date(state['last_success']) > dt.timedelta(minutes=30):
                raise RuntimeError('Job sem sucesso recente')
            if store.capacity() != 'ok':
                raise RuntimeError('Capacidade em alerta')
        else:
            getattr(store, args.command)()
        print('OK: ' + args.command)
    except Exception as error:
        # Não emitir exceção bruta: pode conter conteúdo de um registro inválido.
        if store:
            try:
                store.audit('command_failed', command=args.command, error_type=type(error).__name__)
            except OSError:
                pass
        print('FALHA: ' + args.command + ' (' + type(error).__name__ + '); consultar procedimento protegido', file=sys.stderr)
        return 1
    finally:
        if store:
            store.close()
    return 0


if __name__ == '__main__':
    sys.exit(main())
