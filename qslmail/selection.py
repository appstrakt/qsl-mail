from __future__ import annotations

from typing import Any, Iterable


SENT_DONE = {"Y", "I"}


def qsl_sent_status(qso: dict[str, Any]) -> str:
    value = qso.get("qsl_sent")
    if value is None:
        return ""
    return str(value).strip().upper()


def needs_qsl_card(qso: dict[str, Any]) -> bool:
    """QSOs, die noch eine Karte brauchen: qsl_sent weder Y noch I."""
    return qsl_sent_status(qso) not in SENT_DONE


def select_open_qsos(qsos: Iterable[dict[str, Any]]) -> list[dict[str, Any]]:
    return [qso for qso in qsos if needs_qsl_card(qso)]
