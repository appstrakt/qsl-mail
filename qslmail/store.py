from __future__ import annotations

import json
import secrets
import sqlite3
from datetime import datetime, timezone
from pathlib import Path
from typing import Any


class Store:
    def __init__(self, data_dir: Path):
        self.data_dir = Path(data_dir)
        self.data_dir.mkdir(parents=True, exist_ok=True)
        self.design_dir = self.data_dir / "designs"
        self.upload_dir = self.data_dir / "uploads"
        self.card_dir = self.data_dir / "cards"
        self.design_dir.mkdir(exist_ok=True)
        self.upload_dir.mkdir(exist_ok=True)
        self.card_dir.mkdir(exist_ok=True)
        self.db_path = self.data_dir / "qslmail.db"
        self._init_db()

    def _connect(self) -> sqlite3.Connection:
        conn = sqlite3.connect(self.db_path)
        conn.row_factory = sqlite3.Row
        return conn

    def _init_db(self) -> None:
        with self._connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS sends (
                    id INTEGER PRIMARY KEY,
                    token TEXT UNIQUE NOT NULL,
                    qso_id INTEGER NOT NULL,
                    station_id INTEGER NOT NULL,
                    callsign TEXT NOT NULL,
                    email TEXT NOT NULL,
                    email_source TEXT,
                    sent_at TEXT NOT NULL,
                    confirmed_at TEXT,
                    uploaded_at TEXT,
                    upload_name TEXT,
                    card_name TEXT,
                    qso_json TEXT NOT NULL
                )
                """
            )

    def design_path(self, station_id: int, default_design: Path) -> Path:
        custom = self.design_dir / f"{int(station_id)}.png"
        if custom.is_file():
            return custom
        return default_design

    def save_design(self, station_id: int, png_bytes: bytes) -> Path:
        path = self.design_dir / f"{int(station_id)}.png"
        path.write_bytes(png_bytes)
        return path

    def has_custom_design(self, station_id: int) -> bool:
        return (self.design_dir / f"{int(station_id)}.png").is_file()

    def create_send(
        self,
        *,
        qso_id: int,
        station_id: int,
        callsign: str,
        email: str,
        email_source: str | None,
        card_png: bytes,
        qso: dict[str, Any],
    ) -> dict[str, Any]:
        token = secrets.token_urlsafe(24)
        card_name = f"{token}.png"
        (self.card_dir / card_name).write_bytes(card_png)
        sent_at = datetime.now(timezone.utc).isoformat()
        with self._connect() as conn:
            conn.execute(
                """
                INSERT INTO sends (
                    token, qso_id, station_id, callsign, email, email_source,
                    sent_at, card_name, qso_json
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                """,
                (
                    token,
                    qso_id,
                    station_id,
                    callsign,
                    email,
                    email_source,
                    sent_at,
                    card_name,
                    json.dumps(qso),
                ),
            )
        return self.get_by_token(token)  # type: ignore[return-value]

    def get_by_token(self, token: str) -> dict[str, Any] | None:
        with self._connect() as conn:
            row = conn.execute("SELECT * FROM sends WHERE token = ?", (token,)).fetchone()
        return dict(row) if row else None

    def latest_by_qso(self, qso_id: int) -> dict[str, Any] | None:
        with self._connect() as conn:
            row = conn.execute(
                "SELECT * FROM sends WHERE qso_id = ? ORDER BY id DESC LIMIT 1",
                (qso_id,),
            ).fetchone()
        return dict(row) if row else None

    def mark_confirmed(self, token: str) -> None:
        now = datetime.now(timezone.utc).isoformat()
        with self._connect() as conn:
            conn.execute(
                "UPDATE sends SET confirmed_at = ? WHERE token = ?",
                (now, token),
            )

    def save_upload(self, token: str, filename: str, content: bytes) -> Path:
        safe = "".join(ch for ch in filename if ch.isalnum() or ch in "._-") or "upload.png"
        stored = f"{token}-{safe}"
        path = self.upload_dir / stored
        path.write_bytes(content)
        now = datetime.now(timezone.utc).isoformat()
        with self._connect() as conn:
            conn.execute(
                "UPDATE sends SET uploaded_at = ?, upload_name = ? WHERE token = ?",
                (now, stored, token),
            )
        return path

    def card_bytes(self, card_name: str) -> bytes:
        return (self.card_dir / card_name).read_bytes()

    def upload_path(self, upload_name: str) -> Path:
        return self.upload_dir / upload_name
