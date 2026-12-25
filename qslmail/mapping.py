from __future__ import annotations

from datetime import datetime
from typing import Any


BAND_MHZ = {
    "2190m": "0.137",
    "630m": "0.475",
    "560m": "0.501",
    "160m": "1.8",
    "80m": "3.5",
    "60m": "5",
    "40m": "7",
    "30m": "10",
    "20m": "14",
    "17m": "18",
    "15m": "21",
    "12m": "24",
    "10m": "28",
    "8m": "40",
    "6m": "50",
    "5m": "56",
    "4m": "70",
    "2m": "144",
    "1.25m": "222",
    "70cm": "432",
    "33cm": "902",
    "23cm": "1296",
    "13cm": "2300",
    "9cm": "3400",
    "6cm": "5650",
    "3cm": "10000",
}


def _text(value: Any) -> str:
    if value is None:
        return ""
    return str(value).strip()


def parse_qso_datetime(qso_date: Any) -> tuple[str, str]:
    raw = _text(qso_date).replace("T", " ")
    if not raw:
        return "", ""
    for fmt in ("%Y-%m-%d %H:%M:%S", "%Y-%m-%d %H:%M", "%Y-%m-%d"):
        try:
            parsed = datetime.strptime(raw[:19] if fmt != "%Y-%m-%d" else raw[:10], fmt)
            date = parsed.strftime("%Y-%m-%d")
            time = parsed.strftime("%H:%M") if fmt != "%Y-%m-%d" else ""
            return date, time
        except ValueError:
            continue
    if " " in raw:
        date, time = raw.split(" ", 1)
        return date, time[:5]
    return raw, ""


def format_band_mhz(freq: Any, band: Any) -> str:
    raw_freq = _text(freq).replace(",", ".")
    if raw_freq:
        try:
            number = float(raw_freq)
        except ValueError:
            number = None
        if number is not None and number > 0:
            mhz = number / 1_000_000 if number >= 1000 else number
            text = f"{mhz:.6f}".rstrip("0").rstrip(".")
            return text
    band_key = _text(band).lower()
    if band_key in BAND_MHZ:
        return BAND_MHZ[band_key]
    return _text(band)


def qsl_already_received(qso: dict) -> bool:
    status = _text(qso.get("qsl_rcvd")).upper()
    return status in {"Y", "V"}


def card_fields(qso: dict, station: dict) -> dict[str, Any]:
    date_utc, time_utc = parse_qso_datetime(qso.get("qso_date"))
    received = qsl_already_received(qso)
    mode = _text(qso.get("submode")) or _text(qso.get("mode"))
    return {
        "to_radio": _text(qso.get("call")).upper(),
        "via": _text(qso.get("qsl_via")),
        "date_utc": date_utc,
        "time_utc": time_utc,
        "band_mhz": format_band_mhz(qso.get("freq"), qso.get("band")),
        "mode": mode.upper(),
        "rst": _text(qso.get("rst_sent")),
        "pse_qsl": not received,
        "tnx_qsl": received,
        "station_callsign": _text(station.get("callsign")).upper(),
        "station_city": _text(station.get("city")),
        "station_gridsquare": _text(station.get("gridsquare")).upper(),
        "station_country": _text(station.get("country")),
    }
