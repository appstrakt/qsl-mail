from __future__ import annotations

import io
from pathlib import Path

import pytest
from PIL import Image

from qslmail.app import create_app
from qslmail.config import AppConfig, SmtpConfig
from qslmail.mailer import SmtpMailer
from qslmail.wavelog import WavelogError


ROOT = Path(__file__).resolve().parent.parent


def png_bytes(color=(20, 40, 120), size=(32, 20)) -> bytes:
    buffer = io.BytesIO()
    Image.new("RGB", size, color).save(buffer, format="PNG")
    return buffer.getvalue()


class FakeWavelog:
    def __init__(self, stations=None, qsos=None, supported=True):
        self.stations = stations or [
            {
                "id": 1,
                "name": "DO4XY Kelkheim",
                "callsign": "DO4XY",
                "city": "Kelkheim",
                "gridsquare": "JO40FE",
                "country": "FEDERAL REPUBLIC OF GERMANY",
                "active": True,
                "qrz_upload": "disabled" if supported else None,
            }
        ]
        if not supported:
            self.stations[0].pop("qrz_upload", None)
        self.qsos = {int(q["id"]): dict(q) for q in (qsos or [])}
        self.patches: list[tuple[int, dict]] = []
        self.supported = supported

    def list_stations(self):
        return list(self.stations)

    def get_station(self, station_id: int):
        for station in self.stations:
            if int(station["id"]) == int(station_id):
                return station
        raise WavelogError("Station not found", 404)

    def ensure_supported_version(self, stations=None):
        stations = self.list_stations() if stations is None else stations
        if not stations or "qrz_upload" not in stations[0]:
            raise WavelogError(
                "Wavelog 3.2.6 oder neuer ist erforderlich. "
                "Diese Instanz liefert keine Stationsfelder von 3.2.6 "
                "(zum Beispiel qrz_upload). Bitte Wavelog aktualisieren."
            )

    def list_qsos(self, station_id: int):
        return [dict(q) for q in self.qsos.values() if int(q.get("station_id", 1)) == int(station_id)]

    def get_qso(self, qso_id: int):
        return dict(self.qsos[int(qso_id)])

    def patch_qso(self, qso_id: int, fields: dict):
        self.patches.append((int(qso_id), dict(fields)))
        self.qsos[int(qso_id)].update(fields)
        return dict(self.qsos[int(qso_id)])


@pytest.fixture
def sample_qso():
    return {
        "id": 42,
        "station_id": 1,
        "call": "DL1ABC",
        "qso_date": "2026-06-01 14:05:00",
        "band": "20m",
        "mode": "SSB",
        "submode": "USB",
        "freq": "14200000",
        "rst_sent": "59",
        "qsl_via": "DL9XYZ",
        "qsl_sent": "N",
        "qsl_rcvd": "N",
        "email": "",
    }


@pytest.fixture
def app_env(tmp_path, sample_qso):
    sent = []

    def capture(message):
        sent.append(message)

    config = AppConfig(
        wavelog_url="https://wavelog.test",
        wavelog_token="wl2_test",
        public_base_url="http://testserver",
        smtp=SmtpConfig(host="smtp.test", from_addr="qsl@example.org"),
        data_dir=tmp_path / "data",
        default_design=ROOT / "assets" / "do4xy-qsl-card.png",
    )
    fake = FakeWavelog(qsos=[sample_qso])
    lookups = {"qrz": [], "hamqth": []}

    def qrz_lookup(call):
        lookups["qrz"].append(call)
        return "dl1abc@qrz.test"

    def hamqth_lookup(call):
        lookups["hamqth"].append(call)
        return "dl1abc@hamqth.test"

    app = create_app(
        config,
        wavelog=fake,
        mailer=SmtpMailer(config.smtp, send_fn=capture),
        qrz_lookup=qrz_lookup,
        hamqth_lookup=hamqth_lookup,
    )
    app.state.sent_messages = sent
    app.state.lookups = lookups
    app.state.fake_wavelog = fake
    return app
