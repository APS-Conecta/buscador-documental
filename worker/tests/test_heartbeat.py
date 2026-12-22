# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
import pytest

import main


class FakeConn:
    def __init__(self, ok):
        self.ok = ok

    def __enter__(self): return self
    def __exit__(self, *a): return False

    def execute(self, *a):
        return type("R", (), {"fetchone": lambda s: (self.ok,)})()


@pytest.fixture
def connects(monkeypatch):
    calls = []
    monkeypatch.setattr(main, "LEASE_SECONDS", 0.03)

    def connect(*a, **k):
        calls.append(a)
        return FakeConn(connect.ok)
    connect.ok = True
    monkeypatch.setattr(main.psycopg, "connect", connect)
    return calls, connect


def test_short_job_opens_no_connection(connects, monkeypatch):
    calls, _ = connects
    monkeypatch.setattr(main, "LEASE_SECONDS", 60)
    hb = main.Heartbeat("dsn", 1, 1)
    hb.start()
    hb.stop.set()
    hb.join(5)
    assert not hb.is_alive() and calls == [] and not hb.lost


def test_long_job_connects_and_loses_lease(connects):
    calls, connect = connects
    connect.ok = False
    hb = main.Heartbeat("dsn", 1, 1)
    hb.start()
    hb.join(5)
    assert len(calls) == 1 and hb.lost
