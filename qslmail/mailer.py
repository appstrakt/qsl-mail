from __future__ import annotations

import smtplib
from email.message import EmailMessage
from typing import Callable

from .config import SmtpConfig


SendFn = Callable[[EmailMessage], None]


def build_message(
    *,
    from_addr: str,
    to_addr: str,
    station_call: str,
    their_call: str,
    confirm_url: str,
    card_png: bytes,
) -> EmailMessage:
    message = EmailMessage()
    message["From"] = from_addr
    message["To"] = to_addr
    message["Subject"] = f"QSL {station_call} <> {their_call}"
    text = (
        f"Hallo {their_call},\n\n"
        f"anbei die QSL-Karte von {station_call}.\n"
        f"Bitte den Empfang hier bestätigen und optional die eigene Karte hochladen:\n"
        f"{confirm_url}\n\n"
        f"Hello {their_call},\n\n"
        f"please find the QSL card from {station_call} attached.\n"
        f"Confirm receipt and optionally upload your card:\n"
        f"{confirm_url}\n\n"
        "73\n"
    )
    message.set_content(text)
    message.add_attachment(
        card_png,
        maintype="image",
        subtype="png",
        filename=f"qsl-{station_call}-{their_call}.png",
    )
    return message


class SmtpMailer:
    def __init__(self, config: SmtpConfig, send_fn: SendFn | None = None):
        self.config = config
        self.send_fn = send_fn

    def send(self, message: EmailMessage) -> None:
        if self.send_fn is not None:
            self.send_fn(message)
            return
        if not self.config.configured:
            raise RuntimeError("SMTP ist nicht konfiguriert")
        if self.config.use_ssl:
            client: smtplib.SMTP = smtplib.SMTP_SSL(self.config.host, self.config.port, timeout=30)
        else:
            client = smtplib.SMTP(self.config.host, self.config.port, timeout=30)
        try:
            client.ehlo()
            if self.config.starttls and not self.config.use_ssl:
                client.starttls()
                client.ehlo()
            if self.config.username:
                client.login(self.config.username, self.config.password)
            client.send_message(message)
        finally:
            client.quit()
