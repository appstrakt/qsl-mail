from __future__ import annotations

import io
from datetime import date
from pathlib import Path
from typing import Any, Callable

from fastapi import FastAPI, File, Form, Request, UploadFile
from fastapi.responses import HTMLResponse, RedirectResponse, Response
from fastapi.staticfiles import StaticFiles
from fastapi.templating import Jinja2Templates
from PIL import Image

from .callbook import HamQthClient, QrzClient
from .cards import render_card
from .config import AppConfig, load_config
from .email_resolve import resolve_recipient_email
from .mapping import card_fields
from .mailer import SmtpMailer, build_message
from .selection import select_open_qsos
from .store import Store
from .wavelog import WavelogClient, WavelogError


PACKAGE_DIR = Path(__file__).resolve().parent
ALLOWED_UPLOADS = {"image/png", "image/jpeg", "image/webp"}
MAX_UPLOAD_BYTES = 8 * 1024 * 1024


def today_iso() -> str:
    return date.today().isoformat()


def create_app(
    config: AppConfig | None = None,
    *,
    wavelog: WavelogClient | None = None,
    mailer: SmtpMailer | None = None,
    qrz_lookup: Callable[[str], str | None] | None = None,
    hamqth_lookup: Callable[[str], str | None] | None = None,
) -> FastAPI:
    config = config or load_config()
    store = Store(config.data_dir)
    templates = Jinja2Templates(directory=str(PACKAGE_DIR / "templates"))

    if wavelog is None and config.wavelog_configured:
        wavelog = WavelogClient(config.wavelog_url, config.wavelog_token)
    if mailer is None:
        mailer = SmtpMailer(config.smtp)

    if qrz_lookup is None and config.qrz and config.qrz.configured:
        qrz_lookup = QrzClient(config.qrz.username, config.qrz.password).lookup_email
    if hamqth_lookup is None and config.hamqth and config.hamqth.configured:
        hamqth_lookup = HamQthClient(config.hamqth.username, config.hamqth.password).lookup_email
    qrz_lookup = _safe_lookup(qrz_lookup)
    hamqth_lookup = _safe_lookup(hamqth_lookup)

    app = FastAPI(title="QSL-Mail")
    app.state.config = config
    app.state.store = store
    app.state.wavelog = wavelog
    app.state.mailer = mailer
    app.state.qrz_lookup = qrz_lookup
    app.state.hamqth_lookup = hamqth_lookup
    app.mount("/static", StaticFiles(directory=str(PACKAGE_DIR / "static")), name="static")

    def render(request: Request, name: str, **context: Any) -> HTMLResponse:
        context.setdefault("error", None)
        context.setdefault("notice", None)
        return templates.TemplateResponse(request, name, context)

    def require_wavelog() -> WavelogClient:
        client = app.state.wavelog
        if client is None:
            raise WavelogError(
                "Wavelog ist nicht konfiguriert. Bitte URL und API-v2-Token in config.toml setzen."
            )
        return client

    def load_station_context(station_id: int | None) -> dict[str, Any]:
        client = require_wavelog()
        stations = client.list_stations()
        client.ensure_supported_version(stations)
        if not stations:
            return {"stations": [], "station": None, "rows": []}
        if station_id is None:
            active = next((item for item in stations if item.get("active")), stations[0])
            station_id = int(active["id"])
        station = next((item for item in stations if int(item["id"]) == int(station_id)), None)
        if station is None:
            station = client.get_station(int(station_id))
        qsos = select_open_qsos(client.list_qsos(int(station["id"])))
        rows = []
        for qso in qsos:
            email, source = resolve_recipient_email(
                qso, app.state.qrz_lookup, app.state.hamqth_lookup
            )
            send = store.latest_by_qso(int(qso["id"]))
            rows.append(
                {
                    "qso": qso,
                    "email": email,
                    "email_source": source,
                    "send": send,
                    "fields": card_fields(qso, station),
                }
            )
        return {"stations": stations, "station": station, "rows": rows}

    @app.get("/", response_class=HTMLResponse)
    def operator(request: Request, station_id: int | None = None) -> HTMLResponse:
        notice = request.query_params.get("notice")
        error = request.query_params.get("error")
        try:
            context = load_station_context(station_id)
        except WavelogError as exc:
            return render(
                request,
                "operator.html",
                stations=[],
                station=None,
                rows=[],
                error=str(exc),
                notice=notice,
                design_custom=False,
            )
        station = context["station"]
        design_custom = bool(station and store.has_custom_design(int(station["id"])))
        return render(
            request,
            "operator.html",
            notice=notice,
            error=error,
            design_custom=design_custom,
            **context,
        )

    @app.post("/design")
    async def replace_design(
        station_id: int = Form(...),
        design: UploadFile = File(...),
    ) -> RedirectResponse:
        content = await design.read()
        try:
            image = Image.open(io.BytesIO(content))
            image = image.convert("RGB")
            buffer = io.BytesIO()
            image.save(buffer, format="PNG")
            store.save_design(station_id, buffer.getvalue())
        except Exception:
            return RedirectResponse(
                f"/?station_id={station_id}&error=Kartendesign+konnte+nicht+gelesen+werden",
                status_code=303,
            )
        return RedirectResponse(
            f"/?station_id={station_id}&notice=Kartendesign+gespeichert",
            status_code=303,
        )

    @app.get("/design/{station_id}")
    def show_design(station_id: int) -> Response:
        path = store.design_path(station_id, config.default_design)
        return Response(path.read_bytes(), media_type="image/png")

    @app.get("/vorschau/{qso_id}")
    def preview(qso_id: int, station_id: int) -> Response:
        client = require_wavelog()
        station = client.get_station(station_id)
        qso = client.get_qso(qso_id)
        png = render_card(store.design_path(station_id, config.default_design), card_fields(qso, station))
        return Response(png, media_type="image/png")

    @app.post("/senden")
    async def send_cards(request: Request) -> RedirectResponse:
        form = await request.form()
        station_id = int(form.get("station_id") or 0)
        selected = [int(value) for value in form.getlist("qso_id")]
        if not selected:
            return RedirectResponse(
                f"/?station_id={station_id}&error=Keine+QSOs+ausgewählt",
                status_code=303,
            )
        try:
            client = require_wavelog()
            stations = client.list_stations()
            client.ensure_supported_version(stations)
            station = client.get_station(station_id)
        except WavelogError as exc:
            return RedirectResponse(
                f"/?station_id={station_id}&error={_q(str(exc))}",
                status_code=303,
            )

        sent = 0
        skipped: list[str] = []
        failed: list[str] = []
        design = store.design_path(station_id, config.default_design)
        for qso_id in selected:
            try:
                qso = client.get_qso(qso_id)
                email, source = resolve_recipient_email(
                    qso, app.state.qrz_lookup, app.state.hamqth_lookup
                )
                call = str(qso.get("call") or qso_id)
                if not email:
                    skipped.append(call)
                    continue
                fields = card_fields(qso, station)
                png = render_card(design, fields)
                record = store.create_send(
                    qso_id=int(qso["id"]),
                    station_id=station_id,
                    callsign=call,
                    email=email,
                    email_source=source,
                    card_png=png,
                    qso=qso,
                )
                confirm_url = f"{config.public_base_url}/bestaetigen/{record['token']}"
                message = build_message(
                    from_addr=config.smtp.from_addr or "qsl@localhost",
                    to_addr=email,
                    station_call=str(station.get("callsign") or ""),
                    their_call=call,
                    confirm_url=confirm_url,
                    card_png=png,
                )
                app.state.mailer.send(message)
                client.patch_qso(
                    int(qso["id"]),
                    {
                        "qsl_sent": "Y",
                        "qsl_sent_via": "E",
                        "qslsdate": today_iso(),
                    },
                )
                sent += 1
            except Exception as exc:
                failed.append(f"{qso_id}: {exc}")

        parts = [f"{sent} Karte(n) gesendet"]
        if skipped:
            parts.append("ohne E-Mail: " + ", ".join(skipped))
        if failed:
            parts.append("Fehler: " + "; ".join(failed))
        key = "error" if failed and sent == 0 else "notice"
        return RedirectResponse(
            f"/?station_id={station_id}&{key}={_q(' · '.join(parts))}",
            status_code=303,
        )

    @app.get("/bestaetigen/{token}", response_class=HTMLResponse)
    def confirm_page(request: Request, token: str) -> HTMLResponse:
        record = store.get_by_token(token)
        if record is None:
            return render(
                request,
                "confirm.html",
                record=None,
                error="Dieser Bestätigungslink ist ungültig.",
            )
        return render(request, "confirm.html", record=record)

    @app.get("/bestaetigen/{token}/karte")
    def confirm_card(token: str) -> Response:
        record = store.get_by_token(token)
        if record is None or not record.get("card_name"):
            return Response(status_code=404)
        return Response(store.card_bytes(record["card_name"]), media_type="image/png")

    @app.post("/bestaetigen/{token}")
    async def confirm_receipt(
        request: Request,
        token: str,
        card: UploadFile | None = File(None),
    ) -> HTMLResponse:
        record = store.get_by_token(token)
        if record is None:
            return render(
                request,
                "confirm.html",
                record=None,
                error="Dieser Bestätigungslink ist ungültig.",
            )
        error = None
        notice = None
        try:
            if card is not None and card.filename:
                content = await card.read()
                _validate_upload(card.content_type, content)
                store.save_upload(token, card.filename, content)
            if not record.get("confirmed_at"):
                client = require_wavelog()
                client.patch_qso(
                    int(record["qso_id"]),
                    {
                        "qsl_rcvd": "Y",
                        "qsl_rcvd_via": "E",
                        "qslrdate": today_iso(),
                    },
                )
                store.mark_confirmed(token)
            notice = "Empfang bestätigt. Vielen Dank."
        except Exception as exc:
            error = str(exc)
        record = store.get_by_token(token)
        return render(request, "confirm.html", record=record, error=error, notice=notice)

    @app.get("/uploads/{token}")
    def show_upload(token: str) -> Response:
        record = store.get_by_token(token)
        if record is None or not record.get("upload_name"):
            return Response(status_code=404)
        path = store.upload_path(record["upload_name"])
        if not path.is_file():
            return Response(status_code=404)
        suffix = path.suffix.lower()
        media = {".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg", ".webp": "image/webp"}
        return Response(path.read_bytes(), media_type=media.get(suffix, "application/octet-stream"))

    return app


def _safe_lookup(fn: Callable[[str], str | None] | None) -> Callable[[str], str | None] | None:
    if fn is None:
        return None

    def wrapped(callsign: str) -> str | None:
        try:
            return fn(callsign)
        except Exception:
            return None

    return wrapped


def _validate_upload(content_type: str | None, content: bytes) -> None:
    if len(content) > MAX_UPLOAD_BYTES:
        raise ValueError("Die Datei ist größer als 8 MB.")
    if content_type not in ALLOWED_UPLOADS:
        raise ValueError("Bitte ein Bild im Format PNG, JPEG oder WebP hochladen.")
    try:
        Image.open(io.BytesIO(content)).verify()
    except Exception as exc:
        raise ValueError("Die hochgeladene Datei ist kein gültiges Bild.") from exc


def _q(value: str) -> str:
    from urllib.parse import quote

    return quote(value, safe="")
