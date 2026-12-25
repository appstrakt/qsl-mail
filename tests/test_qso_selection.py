from qslmail.selection import needs_qsl_card, select_open_qsos


def test_open_when_sent_missing_or_not_done():
    assert needs_qsl_card({"qsl_sent": None})
    assert needs_qsl_card({"qsl_sent": ""})
    assert needs_qsl_card({"qsl_sent": "N"})
    assert needs_qsl_card({"qsl_sent": "R"})
    assert needs_qsl_card({"qsl_sent": "Q"})
    assert needs_qsl_card({"qsl_sent": "n"})


def test_closed_when_sent_or_ignored():
    assert not needs_qsl_card({"qsl_sent": "Y"})
    assert not needs_qsl_card({"qsl_sent": "y"})
    assert not needs_qsl_card({"qsl_sent": "I"})
    assert not needs_qsl_card({"qsl_sent": "i"})


def test_select_open_qsos_filters_list():
    qsos = [
        {"id": 1, "qsl_sent": "N"},
        {"id": 2, "qsl_sent": "Y"},
        {"id": 3, "qsl_sent": "I"},
        {"id": 4, "qsl_sent": "R"},
        {"id": 5, "qsl_sent": "Q"},
    ]
    selected = select_open_qsos(qsos)
    assert [q["id"] for q in selected] == [1, 4, 5]
