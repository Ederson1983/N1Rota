"""Integração local Linux: cliente real, Caddy real, volume descartável."""

import asyncio
import gzip
import http.client
import importlib.util
import json
from pathlib import Path
import socket
import ssl
import sys
import time

from aioquic.asyncio import connect
from aioquic.asyncio.protocol import QuicConnectionProtocol
from aioquic.h3.connection import H3Connection, H3_ALPN
from aioquic.h3.events import DataReceived, HeadersReceived
from aioquic.quic.configuration import QuicConfiguration

spec = importlib.util.spec_from_file_location('legal_access', '/deploy/scripts/legal-access.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
FOLDER = Path('/legal')


def read_all():
    output = []
    for path in FOLDER.glob('access-*.jsonl*'):
        output += list(module.records(path, raw=True))
    return output


def request(host, index=0):
    connection = http.client.HTTPConnection(host, 18881, timeout=10)
    connection.connect()
    source = connection.sock.getsockname()
    connection.request('POST', '/contratar/synthetic-capability?token=synthetic-token',
                       body='password=synthetic-password&cpf=synthetic-cpf', headers={
                           'Host': 'localhost', 'X-Forwarded-For': '203.0.113.99', 'Forwarded': 'for=203.0.113.98:11111',
                           'X-Real-IP': '203.0.113.97', 'User-Agent': 'synthetic-user-agent',
                           'Authorization': 'Bearer synthetic-auth', 'asaas-access-token': 'synthetic-asaas',
                           'Cookie': 'session=synthetic-cookie', 'X-Test-Secret': 'synthetic-secret-header'})
    response = connection.getresponse()
    payload = response.read()
    assert response.status == 200 and payload == b'upstream-ok', (response.status, payload)
    connection.close()
    return source[:2]


class H3Client(QuicConnectionProtocol):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.http = H3Connection(self._quic)
        self.finished = asyncio.get_event_loop().create_future()
        self.status = None

    def quic_event_received(self, event):
        for item in self.http.handle_event(event):
            if isinstance(item, HeadersReceived):
                self.status = dict(item.headers).get(b':status')
            if isinstance(item, (DataReceived, HeadersReceived)) and item.stream_ended:
                if not self.finished.done():
                    self.finished.set_result(self.status)

    async def get(self):
        self.http.send_headers(stream_id=self._quic.get_next_available_stream_id(), headers=[
            (b':method', b'GET'), (b':scheme', b'https'), (b':authority', b'localhost:18883'),
            (b':path', b'/ativar?token=synthetic-quic-token'),
            (b'x-forwarded-for', b'203.0.113.99'), (b'asaas-access-token', b'synthetic-quic-header')], end_stream=True)
        self.transmit()
        assert await asyncio.wait_for(self.finished, 10) == b'200'


async def quic(host):
    configuration = QuicConfiguration(is_client=True, alpn_protocols=H3_ALPN)
    configuration.verify_mode = ssl.CERT_NONE  # Apenas CA efêmera do teste.
    configuration.server_name = 'localhost'
    async with connect(host, 18883, configuration=configuration, create_protocol=H3Client) as client:
        port = client._transport.get_extra_info('sockname')[1]
        await client.get()
        return port


def main():
    mode = sys.argv[1]
    if mode == 'capture':
        before = time.time()
        pairs = [request('127.0.0.1'), request('::1')]
        quic_ports = [asyncio.run(quic('127.0.0.1')), asyncio.run(quic('::1'))]
        redirect = http.client.HTTPConnection('127.0.0.1', 18884, timeout=10)
        redirect.request('GET', '/ativar?token=synthetic-redirect-token')
        response = redirect.getresponse()
        assert response.status == 308
        response.read()
        redirect.close()
        time.sleep(.1)
        records = read_all()
        for ip, port in pairs:
            assert any(x['ip'] == ip and x['port'] == port and x['transport'] == 'tcp' for x in records)
        for port in quic_ports:
            assert any(x['port'] == port and x['transport'] == 'quic' for x in records)
        assert any(x['ip'] == '::1' and x['transport'] == 'quic' for x in records)
        assert all(before-1 <= module.date(x['at']).timestamp() <= time.time()+1 for x in records)
        assert all(x['ip'] in ('127.0.0.1', '::1') for x in records)
        for file in FOLDER.glob('access-*.jsonl*'):
            content = file.read_bytes()
            assert b'synthetic' not in content and b'never-store' not in content
            assert file.stat().st_mode & 0o777 == 0o600
        assert FOLDER.stat().st_mode & 0o777 == 0o700
        (FOLDER/'expected-count').write_text(str(len(records)))
        assert len(records) == 5
        print('PASS: upstream, HTTP redirect, IPv4, IPv6, TCP, QUIC/HTTP3, source ports, spoofing, UTC, minimization, 600/700')
    elif mode == 'rotation':
        # Carga exclusivamente no fixture local; 1 MiB para exercitar lumberjack.
        connection = http.client.HTTPConnection('127.0.0.1', 18881, timeout=10)
        for _ in range(5200):
            connection.request('GET', '/recover?token=synthetic-rotation-token', headers={'Host': 'localhost'})
            response = connection.getresponse()
            assert response.status == 200
            response.read()
        connection.close()
        for _ in range(50):
            if list(FOLDER.glob('*.jsonl.gz')):
                break
            time.sleep(.1)
        assert list(FOLDER.glob('*.jsonl.gz')), 'Rotação/compressão nativa não ocorreu'
        count = len(read_all())
        assert count == int((FOLDER/'expected-count').read_text())+5200
        (FOLDER/'expected-count').write_text(str(count))
        print('PASS: native rotation, gzip and exact record count (no truncation/loss)')
    elif mode == 'persistence':
        before = len(read_all())
        assert before == int((FOLDER/'expected-count').read_text())
        request('127.0.0.1')
        assert len(read_all()) == before+1
        (FOLDER/'expected-count').write_text(str(before+1))
        print('PASS: persistence across restart/recreation/reload and new writes')
    elif mode == 'sizing':
        small = {'v': 1, 'app': 'n1rota', 'at': '2026-10-19T12:34:56.123456Z', 'ip': '198.51.100.23', 'port': 54321, 'transport': 'tcp'}
        large = {**small, 'ip': 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', 'transport': 'quic'}
        print('Canonical JSON bytes: IPv4='+str(len(module.encoded(small)))+' IPv6='+str(len(module.encoded(large))))


if __name__ == '__main__':
    main()
