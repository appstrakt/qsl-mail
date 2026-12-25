from __future__ import annotations

from typing import Any
from urllib.parse import urljoin

import httpx


VERSION_ERROR = (
    "Wavelog 3.2.6 oder neuer ist erforderlich. "
    "Diese Instanz liefert keine Stationsfelder von 3.2.6 "
    "(zum Beispiel qrz_upload). Bitte Wavelog aktualisieren."
)


class WavelogError(Exception):
    def __init__(self, message: str, status_code: int | None = None):
        super().__init__(message)
        self.status_code = status_code


class WavelogClient:
    def __init__(
        self,
        base_url: str,
        token: str,
        client: httpx.Client | None = None,
        timeout: float = 20.0,
    ):
        self.base_url = base_url.rstrip("/")
        self.token = token
        self._client = client
        self._owns_client = client is None
        self.timeout = timeout
        self._api_prefix: str | None = None

    def close(self) -> None:
        if self._owns_client and self._client is not None:
            self._client.close()

    def _http(self) -> httpx.Client:
        if self._client is None:
            self._client = httpx.Client(timeout=self.timeout, follow_redirects=True)
        return self._client

    def _headers(self) -> dict[str, str]:
        return {
            "Authorization": f"Bearer {self.token}",
            "Accept": "application/json",
        }

    def _candidate_prefixes(self) -> list[str]:
        if self._api_prefix:
            return [self._api_prefix]
        return ["/index.php/api/v2", "/api/v2"]

    def _url(self, prefix: str, path: str) -> str:
        return urljoin(self.base_url + "/", prefix.lstrip("/") + "/" + path.lstrip("/"))

    def request(
        self,
        method: str,
        path: str,
        *,
        params: dict[str, Any] | None = None,
        json: dict[str, Any] | None = None,
        auth: bool = True,
    ) -> Any:
        last_error: Exception | None = None
        headers = self._headers() if auth else {"Accept": "application/json"}
        for prefix in self._candidate_prefixes():
            url = self._url(prefix, path)
            try:
                response = self._http().request(
                    method, url, params=params, json=json, headers=headers
                )
            except httpx.HTTPError as exc:
                last_error = exc
                continue
            if response.status_code == 404 and self._api_prefix is None:
                last_error = WavelogError(f"API v2 unter {url} nicht gefunden", 404)
                continue
            self._api_prefix = prefix
            if response.status_code >= 400:
                message = self._error_message(response)
                raise WavelogError(message, response.status_code)
            if response.status_code == 204 or not response.content:
                return None
            payload = response.json()
            if isinstance(payload, dict) and "data" in payload:
                return payload
            return payload
        if last_error:
            raise WavelogError(f"Wavelog API v2 nicht erreichbar: {last_error}")
        raise WavelogError("Wavelog API v2 nicht erreichbar")

    @staticmethod
    def _error_message(response: httpx.Response) -> str:
        try:
            payload = response.json()
        except ValueError:
            return f"Wavelog antwortete mit HTTP {response.status_code}"
        error = payload.get("error") if isinstance(payload, dict) else None
        if isinstance(error, dict):
            return error.get("message") or f"Wavelog-Fehler {error.get('code')}"
        return f"Wavelog antwortete mit HTTP {response.status_code}"

    def ping(self) -> dict[str, Any]:
        payload = self.request("GET", "status", auth=False)
        return payload.get("data", payload)

    def token_info(self) -> dict[str, Any]:
        payload = self.request("GET", "token")
        return payload.get("data", payload)

    def list_stations(self) -> list[dict[str, Any]]:
        payload = self.request("GET", "station")
        data = payload.get("data", payload)
        if isinstance(data, list):
            return data
        return []

    def get_station(self, station_id: int) -> dict[str, Any]:
        payload = self.request("GET", f"station/{int(station_id)}")
        return payload.get("data", payload)

    def ensure_supported_version(self, stations: list[dict[str, Any]] | None = None) -> None:
        self.ping()
        stations = self.list_stations() if stations is None else stations
        if not stations:
            raise WavelogError(
                "Keine Stationsprofile gefunden. Die Version kann erst mit "
                "mindestens einem Stationsprofil geprüft werden. "
                "Wavelog 3.2.6 oder neuer ist erforderlich."
            )
        sample = stations[0]
        if "qrz_upload" not in sample:
            raise WavelogError(VERSION_ERROR)

    def list_qsos(self, station_id: int) -> list[dict[str, Any]]:
        rows: list[dict[str, Any]] = []
        page = 1
        while True:
            payload = self.request(
                "GET",
                "qso",
                params={"station_id": station_id, "page": page, "per_page": 500},
            )
            chunk = payload.get("data") or []
            rows.extend(chunk)
            meta = payload.get("meta") or {}
            if not meta.get("has_more"):
                break
            page += 1
        return rows

    def get_qso(self, qso_id: int) -> dict[str, Any]:
        payload = self.request("GET", f"qso/{int(qso_id)}")
        return payload.get("data", payload)

    def patch_qso(self, qso_id: int, fields: dict[str, Any]) -> dict[str, Any]:
        payload = self.request("PATCH", f"qso/{int(qso_id)}", json=fields)
        return payload.get("data", payload) if isinstance(payload, dict) else {}
