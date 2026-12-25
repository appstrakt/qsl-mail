from qslmail.cards import render_card
from qslmail.mapping import card_fields, format_band_mhz, parse_qso_datetime
from pathlib import Path


STATION = {
    "callsign": "DO4XY",
    "city": "Kelkheim",
    "gridsquare": "JO40FE",
    "country": "FEDERAL REPUBLIC OF GERMANY",
}


def test_parse_qso_datetime():
    assert parse_qso_datetime("2026-06-01 14:05:00") == ("2026-06-01", "14:05")
    assert parse_qso_datetime("2026-06-01T09:30:00") == ("2026-06-01", "09:30")


def test_band_from_freq_hz_then_band():
    assert format_band_mhz("14200000", "20m") == "14.2"
    assert format_band_mhz("", "40m") == "7"
    assert format_band_mhz(None, "70cm") == "432"


def test_card_field_mapping_pse_and_submode():
    qso = {
        "call": "dl1abc",
        "qsl_via": "DL9XYZ",
        "qso_date": "2026-06-01 14:05:00",
        "band": "20m",
        "freq": "14200000",
        "mode": "SSB",
        "submode": "USB",
        "rst_sent": "59",
        "qsl_rcvd": "N",
    }
    fields = card_fields(qso, STATION)
    assert fields["to_radio"] == "DL1ABC"
    assert fields["via"] == "DL9XYZ"
    assert fields["date_utc"] == "2026-06-01"
    assert fields["time_utc"] == "14:05"
    assert fields["band_mhz"] == "14.2"
    assert fields["mode"] == "USB"
    assert fields["rst"] == "59"
    assert fields["pse_qsl"] is True
    assert fields["tnx_qsl"] is False
    assert fields["station_callsign"] == "DO4XY"
    assert fields["station_city"] == "Kelkheim"
    assert fields["station_gridsquare"] == "JO40FE"


def test_card_marks_tnx_when_already_received():
    qso = {
        "call": "DL1ABC",
        "qso_date": "2026-06-01 14:05:00",
        "mode": "CW",
        "band": "40m",
        "rst_sent": "579",
        "qsl_rcvd": "Y",
    }
    fields = card_fields(qso, STATION)
    assert fields["mode"] == "CW"
    assert fields["pse_qsl"] is False
    assert fields["tnx_qsl"] is True
    assert fields["band_mhz"] == "7"


def test_render_card_returns_png():
    design = Path(__file__).resolve().parent.parent / "assets" / "do4xy-qsl-card.png"
    fields = card_fields(
        {
            "call": "DL1ABC",
            "qso_date": "2026-06-01 14:05:00",
            "freq": "14200000",
            "mode": "SSB",
            "submode": "USB",
            "rst_sent": "59",
            "qsl_rcvd": "N",
        },
        STATION,
    )
    png = render_card(design, fields)
    assert png.startswith(b"\x89PNG")
    assert len(png) > 1000
