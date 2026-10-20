"""Testes isolados: dados sintéticos, diretórios temporários e relógio injetado."""

import datetime as dt
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('legal_access', '/deploy/scripts/legal-access.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
UTC = module.UTC


class StoreTests(unittest.TestCase):
    def setUp(self):
        os.umask(0o077)
        self.temp = tempfile.TemporaryDirectory()
        self.base = Path(self.temp.name)
        self.now = dt.datetime(2026, 10, 19, 12, tzinfo=UTC)
        self.store = module.Store(self.base / 'records', self.base / 'backup', 'test-operator', 'TEST-ORDER', self.now)

    def tearDown(self):
        self.store.close()
        self.temp.cleanup()

    def raw(self, when=None, ip='198.51.100.8', port='54321', proto='HTTP/1.1'):
        return {'level': 'info', 'ts': (when or self.now).timestamp(), 'msg': 'handled request',
                'logger': 'http.log.access.n1rota_legal', 'application': 'n1rota',
                'request': {'remote_ip': ip, 'remote_port': port, 'proto': proto}}

    def source(self, when=None):
        file = self.store.root / 'incoming' / 'access-123.jsonl'
        file.write_bytes(module.encoded(self.raw(when)))
        os.utime(file, (self.now.timestamp()-1000, self.now.timestamp()-1000))
        return file

    def archive(self, when=None):
        path = self.store.root / 'archive' / 'test.gz'
        self.store.package(path, [module.normalize(self.raw(when))])
        return path

    def test_schema_minimization_ipv4_time_port(self):
        record = module.normalize(self.raw())
        self.assertEqual(set(record), module.RECORD_KEYS)
        self.assertEqual(record['ip'], '198.51.100.8')
        self.assertEqual(record['port'], 54321)
        self.assertEqual(record['at'], '2026-10-19T12:00:00.000000Z')

    def test_ipv6_and_quic_transport(self):
        record = module.normalize(self.raw(ip='2001:db8::123', proto='HTTP/3.0'))
        self.assertEqual(record['ip'], '2001:db8::123')
        self.assertEqual(record['transport'], 'quic')

    def test_unexpected_sensitive_fields_rejected(self):
        raw = self.raw()
        raw['request']['headers'] = {'asaas-access-token': 'secret'}
        with self.assertRaises(ValueError):
            module.normalize(raw)

    def test_calendar_not_180_days(self):
        value = dt.datetime(2026, 3, 1, tzinfo=UTC)
        self.assertEqual(module.expires(value), dt.datetime(2026, 9, 1, tzinfo=UTC))
        self.assertGreater((module.expires(value)-value).days, 180)

    def test_month_end_and_leap_year(self):
        self.assertEqual(module.expires(dt.datetime(2027, 8, 31, tzinfo=UTC)).day, 29)
        self.assertEqual(module.expires(dt.datetime(2026, 8, 31, tzinfo=UTC)).day, 28)

    def test_seal_compress_backup_and_idempotence(self):
        file = self.source()
        self.store.maintain(reload=False)
        self.assertFalse(file.exists())
        archives = list((self.store.root/'archive').glob('*.gz'))
        self.assertEqual(len(archives), 1)
        self.assertEqual(self.store.verify_file(archives[0])['count'], 1)
        self.assertEqual(module.digest(archives[0]), module.digest(self.store.backup/'archive'/archives[0].name))
        self.store.maintain(reload=False)
        self.assertEqual(len(list((self.store.root/'archive').glob('*.gz'))), 1)

    def test_open_inode_is_not_removed(self):
        file = self.source()
        with file.open('rb'):
            self.store.maintain(reload=False)
        self.assertTrue(file.exists())
        self.assertEqual(len(list((self.store.backup/'live').glob('*.gz'))), 1)

    def test_corruption_stops_without_removing_source(self):
        file = self.source()
        file.write_text('not-json\n')
        with self.assertRaises(json.JSONDecodeError):
            self.store.maintain(reload=False)
        self.assertTrue(file.exists())

    def test_reject_modified_archive(self):
        file = self.archive()
        file.write_bytes(file.read_bytes()+b'corruption')
        with self.assertRaises(ValueError):
            self.store.verify_file(file)

    def test_purge_only_at_six_calendar_months(self):
        when = dt.datetime(2026, 4, 19, 12, 0, 1, tzinfo=UTC)
        file = self.archive(when)
        self.store.maintain(reload=False)
        self.assertTrue(file.exists())
        self.store.now += dt.timedelta(seconds=1)
        self.store.maintain(reload=False)
        self.assertFalse(file.exists())

    def test_hold_keeps_records_beyond_normal_retention_and_release_purges(self):
        when = dt.datetime(2026, 4, 20, tzinfo=UTC)
        self.archive(when)
        self.store.hold('ORDER-1', when, when)
        self.store.now = dt.datetime(2027, 1, 1, tzinfo=UTC)
        self.store.maintain(reload=False)
        file = self.store.root/'holds'/'ORDER-1.gz'
        self.assertTrue(file.exists())
        self.assertTrue((self.store.backup/'holds'/'ORDER-1.gz').exists())
        self.store.release('ORDER-1')
        self.store.maintain(reload=False)
        self.assertFalse(file.exists())
        self.assertFalse((self.store.backup/'holds'/'ORDER-1.gz').exists())

    def test_hold_includes_active_records_and_cannot_overwrite(self):
        self.source()
        self.store.hold('ORDER-2', self.now, self.now)
        with self.assertRaises(ValueError):
            self.store.hold('ORDER-2', self.now, self.now)

    def test_permissions_and_symlinks(self):
        file = self.archive()
        self.assertEqual(file.stat().st_mode & 0o777, 0o600)
        self.assertEqual(self.store.root.stat().st_mode & 0o777, 0o700)
        os.chmod(file, 0o644)
        with self.assertRaises(PermissionError):
            self.store.verify_file(file)
        link = self.base/'link'
        link.symlink_to(self.store.root)
        with self.assertRaises(ValueError):
            module.private(link, True)

    def test_export_restricted_audited_structured_no_stdout(self):
        self.archive()
        request = self.base/'request.json'
        request.write_bytes(module.encoded({'start': module.stamp(self.now), 'end': module.stamp(self.now), 'ip': '198.51.100.8'}))
        folder = self.base/'exports'
        folder.mkdir(mode=0o700)
        output = folder/'approved.jsonl'
        self.store.export(request, output)
        item = json.loads(output.read_text())
        self.assertEqual(item['ip'], '198.51.100.8')
        self.assertEqual(output.stat().st_mode & 0o777, 0o600)
        events = [json.loads(x.read_text()) for x in (self.store.root/'audit').glob('*.json')]
        self.assertIn('export_start', [x['action'] for x in events])
        self.assertIn('read_end', [x['action'] for x in events])
        self.assertIn('export_done', [x['action'] for x in events])
        with self.assertRaises(ValueError):
            self.store.export(request, self.base/'public.jsonl')

    def test_backup_restore_preserves_records_and_holds(self):
        self.source()
        self.store.hold('ORDER-3', self.now, self.now)
        self.store.maintain(reload=False)
        fresh = module.Store(self.base/'restored', self.store.backup, 'restorer', 'RESTORE-ORDER', self.now)
        try:
            fresh.restore()
            fresh.verify()
            self.assertEqual(len(list((fresh.root/'archive').glob('*.gz'))), 1)
            self.assertTrue((fresh.root/'holds'/'ORDER-3.hold').exists())
            with self.assertRaises(ValueError):
                fresh.restore()
        finally:
            fresh.close()

    def test_restore_does_not_resurrect_expired_records(self):
        file = self.archive(dt.datetime(2025, 1, 1, tzinfo=UTC))
        self.store.mirror(file, self.store.backup/'archive')
        fresh = module.Store(self.base/'restored', self.store.backup, 'restorer', 'RESTORE-ORDER', self.now)
        try:
            fresh.restore()
            self.assertEqual(list((fresh.root/'archive').glob('*')), [])
        finally:
            fresh.close()

    def test_capacity_critical_does_not_delete_or_reload(self):
        file = self.source()
        usage = type('Usage', (), {'free': 1024})()
        synchronized = type('Result', (), {'stdout': 'yes\n'})()
        with patch.object(module.shutil, 'disk_usage', return_value=usage), patch.object(module.subprocess, 'run', return_value=synchronized) as command:
            with self.assertRaises(RuntimeError):
                self.store.maintain()
            self.assertEqual(command.call_count, 1)
            self.assertEqual(command.call_args.args[0][0], 'timedatectl')
        self.assertTrue(file.exists())

    def test_failure_to_reload_does_not_dispose_source(self):
        file = self.source()
        synchronized = type('Result', (), {'stdout': 'yes\n'})()
        with patch.object(module.subprocess, 'run', side_effect=[synchronized, RuntimeError('reload failed')]):
            with self.assertRaises(RuntimeError):
                self.store.maintain()
        self.assertTrue(file.exists())

    def test_unsynchronized_clock_suspends_purge(self):
        file = self.archive(dt.datetime(2025, 1, 1, tzinfo=UTC))
        unsynchronized = type('Result', (), {'stdout': 'no\n'})()
        with patch.object(module.subprocess, 'run', return_value=unsynchronized) as command:
            with self.assertRaises(RuntimeError):
                self.store.maintain()
        self.assertEqual(command.call_count, 1)
        self.assertTrue(file.exists())

    def test_native_rotated_gzip_is_accepted(self):
        import gzip
        file = self.store.root/'incoming'/'access-123-2026-10-18T12-00-00.000.jsonl.gz'
        with gzip.open(file, 'wb') as target:
            target.write(module.encoded(self.raw()))
        os.utime(file, (self.now.timestamp()-1000, self.now.timestamp()-1000))
        self.store.maintain(reload=False)
        self.assertFalse(file.exists())


if __name__ == '__main__':
    unittest.main(verbosity=2)
