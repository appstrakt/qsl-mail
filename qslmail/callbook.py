from __future__ import annotations

import xml.etree.ElementTree as ET
from typing import Callable
from urllib.parse import quote

import httpx


HttpGet = Callable[..., httpx.Response]


def _local(tag: str) -> str:
    return tag.split("}", 1)[-1].lower()


def _find_text(root: ET.Element, name: str) -> str | None:
    wanted = name.lower()
    for node in root.iter():
        if _local(node.tag) == wanted and node.text:
            return node.text.strip()
    return None


class QrzClient:
    LOGIN_URL = "https://xmldata.qrz.com/xml/current/"

    def __init__(self, username: str, password: str, http_get: HttpGet | None = None):
        self.username = username
        self.password = password
        self.http_get = http_get or httpx.get
        self._session: str | None = None

    def lookup_email(self, callsign: str) -> str | None:
        session = self._session or self._login()
        email = self._lookup(session, callsign)
        if email is None and self._session is None:
            return None
        return email

    def _login(self) -> str:
        url = (
            f"{self.LOGIN_URL}?username={quote(self.username)}"
            f"&password={quote(self.password)}&agent=qsl-mail"
        )
        response = self.http_get(url, timeout=20.0)
        response.raise_for_status()
        root = ET.fromstring(response.text)
        key = _find_text(root, "Key")
        if not key:
            raise RuntimeError(_find_text(root, "Error") or "QRZ-Anmeldung fehlgeschlagen")
        self._session = key
        return key

    def _lookup(self, session: str, callsign: str) -> str | None:
        url = f"{self.LOGIN_URL}?s={quote(session)}&callsign={quote(callsign)}"
        response = self.http_get(url, timeout=20.0)
        response.raise_for_status()
        root = ET.fromstring(response.text)
        error = _find_text(root, "Error")
        if error and "timeout" in error.lower():
            self._session = None
            session = self._login()
            return self._lookup(session, callsign)
        if error and "not found" in error.lower():
            return None
        return _find_text(root, "email")


class HamQthClient:
    XML_URL = "https://www.hamqth.com/xml.php"

    def __init__(self, username: str, password: str, http_get: HttpGet | None = None):
        self.username = username
        self.password = password
        self.http_get = http_get or httpx.get
        self._session: str | None = None

    def lookup_email(self, callsign: str) -> str | None:
        session = self._session or self._login()
        return self._lookup(session, callsign)

    def _login(self) -> str:
        url = f"{self.XML_URL}?u={quote(self.username)}&p={quote(self.password)}"
        response = self.http_get(url, timeout=20.0)
        response.raise_for_status()
        root = ET.fromstring(response.text)
        session = _find_text(root, "session_id")
        if not session:
            raise RuntimeError(_find_text(root, "error") or "HamQTH-Anmeldung fehlgeschlagen")
        self._session = session
        return session

    def _lookup(self, session: str, callsign: str) -> str | None:
        url = (
            f"{self.XML_URL}?id={quote(session)}&callsign={quote(callsign)}"
            f"&prg=qsl-mail"
        )
        response = self.http_get(url, timeout=20.0)
        response.raise_for_status()
        root = ET.fromstring(response.text)
        error = _find_text(root, "error")
        if error and "session" in error.lower():
            self._session = None
            session = self._login()
            return self._lookup(session, callsign)
        if error and ("not found" in error.lower() or "callsign" in error.lower()):
            return None
        return _find_text(root, "email")
