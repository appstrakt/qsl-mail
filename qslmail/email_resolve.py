from __future__ import annotations

import re
from typing import Any, Callable


EMAIL_RE = re.compile(r"^[^@\s]+@[^@\s]+\.[^@\s]+$")

LookupFn = Callable[[str], str | None]


def normalize_email(value: Any) -> str | None:
    if value is None:
        return None
    text = str(value).strip()
    if not text or not EMAIL_RE.match(text):
        return None
    return text


def resolve_recipient_email(
    qso: dict[str, Any],
    qrz_lookup: LookupFn | None = None,
    hamqth_lookup: LookupFn | None = None,
) -> tuple[str | None, str | None]:
    """Reihenfolge: QSO-Feld email, dann QRZ, dann HamQTH."""
    stored = normalize_email(qso.get("email"))
    if stored:
        return stored, "qso"

    call = str(qso.get("call") or "").strip()
    if not call:
        return None, None

    if qrz_lookup is not None:
        found = normalize_email(qrz_lookup(call))
        if found:
            return found, "qrz"

    if hamqth_lookup is not None:
        found = normalize_email(hamqth_lookup(call))
        if found:
            return found, "hamqth"

    return None, None
