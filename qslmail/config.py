from __future__ import annotations

import os
import tomllib
from dataclasses import dataclass
from pathlib import Path


ROOT = Path(__file__).resolve().parent.parent


@dataclass
class CallbookAccount:
    username: str = ""
    password: str = ""

    @property
    def configured(self) -> bool:
        return bool(self.username and self.password)


@dataclass
class SmtpConfig:
    host: str = ""
    port: int = 587
    username: str = ""
    password: str = ""
    from_addr: str = ""
    starttls: bool = True
    use_ssl: bool = False

    @property
    def configured(self) -> bool:
        return bool(self.host and self.from_addr)


@dataclass
class AppConfig:
    wavelog_url: str = ""
    wavelog_token: str = ""
    public_base_url: str = "http://127.0.0.1:8080"
    qrz: CallbookAccount | None = None
    hamqth: CallbookAccount | None = None
    smtp: SmtpConfig | None = None
    data_dir: Path = ROOT / "data"
    default_design: Path = ROOT / "assets" / "do4xy-qsl-card.png"

    def __post_init__(self) -> None:
        if self.qrz is None:
            self.qrz = CallbookAccount()
        if self.hamqth is None:
            self.hamqth = CallbookAccount()
        if self.smtp is None:
            self.smtp = SmtpConfig()
        self.data_dir = Path(self.data_dir)
        self.default_design = Path(self.default_design)

    @property
    def wavelog_configured(self) -> bool:
        return bool(self.wavelog_url and self.wavelog_token)


def _env_bool(name: str, default: bool) -> bool:
    raw = os.environ.get(name)
    if raw is None:
        return default
    return raw.strip().lower() in {"1", "true", "yes", "on"}


def _config_path() -> Path | None:
    explicit = os.environ.get("QSLMAIL_CONFIG")
    if explicit:
        return Path(explicit)
    candidate = ROOT / "config.toml"
    return candidate if candidate.is_file() else None


def load_config() -> AppConfig:
    data: dict = {}
    path = _config_path()
    if path and path.is_file():
        data = tomllib.loads(path.read_text(encoding="utf-8"))

    qrz = data.get("qrz") or {}
    hamqth = data.get("hamqth") or {}
    smtp = data.get("smtp") or {}

    cfg = AppConfig(
        wavelog_url=os.environ.get("WAVELOG_URL", data.get("wavelog_url", "")).rstrip("/"),
        wavelog_token=os.environ.get("WAVELOG_TOKEN", data.get("wavelog_token", "")),
        public_base_url=os.environ.get(
            "PUBLIC_BASE_URL", data.get("public_base_url", "http://127.0.0.1:8080")
        ).rstrip("/"),
        qrz=CallbookAccount(
            username=os.environ.get("QRZ_USERNAME", qrz.get("username", "")),
            password=os.environ.get("QRZ_PASSWORD", qrz.get("password", "")),
        ),
        hamqth=CallbookAccount(
            username=os.environ.get("HAMQTH_USERNAME", hamqth.get("username", "")),
            password=os.environ.get("HAMQTH_PASSWORD", hamqth.get("password", "")),
        ),
        smtp=SmtpConfig(
            host=os.environ.get("SMTP_HOST", smtp.get("host", "")),
            port=int(os.environ.get("SMTP_PORT", smtp.get("port", 587))),
            username=os.environ.get("SMTP_USERNAME", smtp.get("username", "")),
            password=os.environ.get("SMTP_PASSWORD", smtp.get("password", "")),
            from_addr=os.environ.get("SMTP_FROM", smtp.get("from_addr", "")),
            starttls=_env_bool("SMTP_STARTTLS", bool(smtp.get("starttls", True))),
            use_ssl=_env_bool("SMTP_SSL", bool(smtp.get("use_ssl", False))),
        ),
        data_dir=Path(os.environ.get("QSLMAIL_DATA", data.get("data_dir", ROOT / "data"))),
    )
    return cfg
