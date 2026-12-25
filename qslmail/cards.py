from __future__ import annotations

from io import BytesIO
from pathlib import Path
from typing import Any

from PIL import Image, ImageDraw, ImageFont


# Gemessen an der DO4XY-Vorlage 1536x1024. Werte sind Pixel, zur Laufzeit
# proportional auf die aktuelle Designgröße skaliert.
TEMPLATE_SIZE = (1536, 1024)
FIELD_BOXES = {
    "to_radio": (42, 872, 270, 918),
    "via": (294, 872, 436, 918),
    "date_utc": (460, 872, 794, 918),
    "time_utc": (818, 872, 1003, 918),
    "band_mhz": (1028, 872, 1170, 918),
    "mode": (1195, 872, 1332, 918),
    "rst": (1356, 872, 1492, 918),
}
PSE_BOX = (48, 948, 73, 972)
TNX_BOX = (205, 948, 230, 972)
FOOTER_TEXT = (860, 946, 1395, 972)


def _font(size: int) -> ImageFont.ImageFont:
    candidates = [
        "/Library/Fonts/Arial Bold.ttf",
        "/Library/Fonts/Arial.ttf",
        "/System/Library/Fonts/Supplemental/Arial Bold.ttf",
        "/System/Library/Fonts/Supplemental/Arial.ttf",
        "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
        "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
    ]
    for path in candidates:
        if Path(path).is_file():
            return ImageFont.truetype(path, size=size)
    return ImageFont.load_default()


def _scale_box(box: tuple[int, int, int, int], size: tuple[int, int]) -> tuple[int, int, int, int]:
    sx = size[0] / TEMPLATE_SIZE[0]
    sy = size[1] / TEMPLATE_SIZE[1]
    return (
        int(box[0] * sx),
        int(box[1] * sy),
        int(box[2] * sx),
        int(box[3] * sy),
    )


def _fit_text(draw: ImageDraw.ImageDraw, text: str, font: ImageFont.ImageFont, max_width: int) -> str:
    if not text:
        return ""
    if draw.textlength(text, font=font) <= max_width:
        return text
    trimmed = text
    while trimmed and draw.textlength(trimmed + "…", font=font) > max_width:
        trimmed = trimmed[:-1]
    return (trimmed + "…") if trimmed else ""


def _draw_centered(
    draw: ImageDraw.ImageDraw,
    box: tuple[int, int, int, int],
    text: str,
    font: ImageFont.ImageFont,
) -> None:
    x0, y0, x1, y1 = box
    fitted = _fit_text(draw, text, font, max(8, x1 - x0 - 12))
    if not fitted:
        return
    width = draw.textlength(fitted, font=font)
    bbox = font.getbbox(fitted)
    height = bbox[3] - bbox[1]
    x = x0 + (x1 - x0 - width) / 2
    y = y0 + (y1 - y0 - height) / 2 - bbox[1]
    draw.text((x, y), fitted, fill=(12, 28, 92), font=font)


def _draw_check(draw: ImageDraw.ImageDraw, box: tuple[int, int, int, int]) -> None:
    x0, y0, x1, y1 = box
    pad = max(2, (x1 - x0) // 7)
    draw.line(
        [
            (x0 + pad, y0 + (y1 - y0) * 0.55),
            (x0 + (x1 - x0) * 0.40, y1 - pad),
            (x1 - pad, y0 + pad),
        ],
        fill=(12, 28, 92),
        width=max(3, (x1 - x0) // 5),
    )


def _country_label(country: str) -> str:
    upper = country.upper()
    if "GERMANY" in upper or "DEUTSCHLAND" in upper:
        return "Germany"
    return country.title() if country.isupper() else country


def render_card(design_path: Path, fields: dict[str, Any]) -> bytes:
    image = Image.open(design_path).convert("RGB")
    draw = ImageDraw.Draw(image)
    size = image.size
    font_size = max(14, int(22 * size[1] / TEMPLATE_SIZE[1]))
    font = _font(font_size)

    values = {
        "to_radio": fields.get("to_radio", ""),
        "via": fields.get("via", ""),
        "date_utc": fields.get("date_utc", ""),
        "time_utc": fields.get("time_utc", ""),
        "band_mhz": fields.get("band_mhz", ""),
        "mode": fields.get("mode", ""),
        "rst": fields.get("rst", ""),
    }
    for key, box in FIELD_BOXES.items():
        _draw_centered(draw, _scale_box(box, size), str(values[key] or ""), font)

    if fields.get("pse_qsl"):
        _draw_check(draw, _scale_box(PSE_BOX, size))
    if fields.get("tnx_qsl"):
        _draw_check(draw, _scale_box(TNX_BOX, size))

    city = str(fields.get("station_city") or "").strip()
    grid = str(fields.get("station_gridsquare") or "").strip()
    country = _country_label(str(fields.get("station_country") or "").strip())
    parts = [part for part in (city, country, f"Locator: {grid}" if grid else "") if part]
    if parts:
        footer_box = _scale_box(FOOTER_TEXT, size)
        draw.rectangle(footer_box, fill=(252, 249, 246))
        footer_font = _font(max(13, int(18 * size[1] / TEMPLATE_SIZE[1])))
        _draw_centered(draw, footer_box, "  ·  ".join(parts), footer_font)

    buffer = BytesIO()
    image.save(buffer, format="PNG")
    return buffer.getvalue()
