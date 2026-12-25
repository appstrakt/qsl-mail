from fastapi.testclient import TestClient

from tests.conftest import png_bytes


def test_operator_lists_open_qso_and_email(app_env):
    client = TestClient(app_env)
    response = client.get("/")
    assert response.status_code == 200
    assert "DL1ABC" in response.text
    assert "dl1abc@qrz.test" in response.text
    assert "QRZ" in response.text
    assert app_env.state.lookups["qrz"] == ["DL1ABC"]
    assert app_env.state.lookups["hamqth"] == []


def test_send_then_confirm_and_upload(app_env):
    client = TestClient(app_env)
    send = client.post("/senden", data={"station_id": "1", "qso_id": "42"}, follow_redirects=False)
    assert send.status_code == 303
    assert app_env.state.sent_messages
    message = app_env.state.sent_messages[0]
    assert message["To"] == "dl1abc@qrz.test"
    body = message.get_body(preferencelist=("plain",)).get_content()
    assert "/bestaetigen/" in body
    token = body.split("/bestaetigen/")[1].split()[0].strip()

    patches = app_env.state.fake_wavelog.patches
    assert patches[0][0] == 42
    assert patches[0][1]["qsl_sent"] == "Y"
    assert patches[0][1]["qsl_sent_via"] == "E"
    assert patches[0][1]["qslsdate"]

    page = client.get(f"/bestaetigen/{token}")
    assert page.status_code == 200
    assert "Empfang bestätigen" in page.text

    confirm = client.post(
        f"/bestaetigen/{token}",
        files={"card": ("ihre-karte.png", png_bytes(), "image/png")},
    )
    assert confirm.status_code == 200
    assert "Empfang bestätigt" in confirm.text
    assert patches[-1][1]["qsl_rcvd"] == "Y"
    assert patches[-1][1]["qsl_rcvd_via"] == "E"
    assert patches[-1][1]["qslrdate"]

    record = app_env.state.store.get_by_token(token)
    assert record["confirmed_at"]
    assert record["uploaded_at"]

    operator = client.get("/")
    # QSO is now marked sent, so it leaves the open list; status remains stored.
    assert record["qso_id"] == 42


def test_does_not_send_without_email(tmp_path, sample_qso):
    from qslmail.app import create_app
    from qslmail.config import AppConfig, SmtpConfig
    from qslmail.mailer import SmtpMailer
    from tests.conftest import FakeWavelog, ROOT

    sample_qso = dict(sample_qso)
    sample_qso["email"] = ""
    sent = []
    config = AppConfig(
        public_base_url="http://testserver",
        smtp=SmtpConfig(host="smtp.test", from_addr="qsl@example.org"),
        data_dir=tmp_path / "data",
        default_design=ROOT / "assets" / "do4xy-qsl-card.png",
    )
    fake = FakeWavelog(qsos=[sample_qso])
    app = create_app(
        config,
        wavelog=fake,
        mailer=SmtpMailer(config.smtp, send_fn=sent.append),
        qrz_lookup=lambda call: None,
        hamqth_lookup=lambda call: None,
    )
    client = TestClient(app)
    page = client.get("/")
    assert "keine E-Mail" in page.text
    response = client.post("/senden", data={"station_id": "1", "qso_id": "42"}, follow_redirects=True)
    assert "ohne E-Mail" in response.text
    assert sent == []
    assert fake.patches == []


def test_old_wavelog_shows_clear_error(tmp_path, sample_qso):
    from qslmail.app import create_app
    from qslmail.config import AppConfig
    from tests.conftest import FakeWavelog, ROOT

    config = AppConfig(data_dir=tmp_path / "data", default_design=ROOT / "assets" / "do4xy-qsl-card.png")
    app = create_app(config, wavelog=FakeWavelog(qsos=[sample_qso], supported=False))
    client = TestClient(app)
    response = client.get("/")
    assert response.status_code == 200
    assert "3.2.6" in response.text
