from qslmail.email_resolve import resolve_recipient_email


def test_prefers_email_stored_on_qso():
    calls = []

    def qrz(call):
        calls.append(("qrz", call))
        return "from-qrz@example.org"

    def hamqth(call):
        calls.append(("hamqth", call))
        return "from-hamqth@example.org"

    email, source = resolve_recipient_email(
        {"call": "DL1ABC", "email": "stored@example.org"},
        qrz,
        hamqth,
    )
    assert email == "stored@example.org"
    assert source == "qso"
    assert calls == []


def test_falls_back_to_qrz_then_skips_hamqth():
    calls = []

    def qrz(call):
        calls.append(("qrz", call))
        return "from-qrz@example.org"

    def hamqth(call):
        calls.append(("hamqth", call))
        return "from-hamqth@example.org"

    email, source = resolve_recipient_email({"call": "DL1ABC", "email": ""}, qrz, hamqth)
    assert email == "from-qrz@example.org"
    assert source == "qrz"
    assert calls == [("qrz", "DL1ABC")]


def test_falls_back_to_hamqth_when_qrz_has_no_email():
    calls = []

    def qrz(call):
        calls.append(("qrz", call))
        return None

    def hamqth(call):
        calls.append(("hamqth", call))
        return "from-hamqth@example.org"

    email, source = resolve_recipient_email({"call": "DL1ABC"}, qrz, hamqth)
    assert email == "from-hamqth@example.org"
    assert source == "hamqth"
    assert calls == [("qrz", "DL1ABC"), ("hamqth", "DL1ABC")]


def test_no_email_when_all_sources_empty():
    email, source = resolve_recipient_email(
        {"call": "DL1ABC", "email": "not-an-email"},
        lambda call: "",
        lambda call: None,
    )
    assert email is None
    assert source is None
