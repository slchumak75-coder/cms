"""Extract product images embedded in an XLSX drawing.

Some supplier workbooks put PNG/JPEG files directly in cells instead of putting
URLs in the ``Ссылка на картинку`` column.  openpyxl does not expose all of
those anchors in read-only mode, so this module reads the standard XLSX drawing
relationships directly.  The returned row numbers are Excel row numbers.
"""
from __future__ import annotations

import io
import posixpath
from typing import Any
from xml.etree import ElementTree as ET
from zipfile import ZipFile


_MAIN_NS = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
_REL_NS = "http://schemas.openxmlformats.org/officeDocument/2006/relationships"
_XDR_NS = "http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"
_A_NS = "http://schemas.openxmlformats.org/drawingml/2006/main"


def _rels_part(part: str) -> str:
    directory, filename = posixpath.split(part)
    return posixpath.join(directory, "_rels", filename + ".rels")


def _resolve_target(source_part: str, target: str) -> str:
    if target.startswith("/"):
        return posixpath.normpath(target.lstrip("/"))
    return posixpath.normpath(
        posixpath.join(posixpath.dirname(source_part), target)
    )


def _relationships(archive: ZipFile, source_part: str) -> dict[str, str]:
    try:
        root = ET.fromstring(archive.read(_rels_part(source_part)))
    except KeyError:
        return {}
    return {
        relationship.attrib["Id"]: relationship.attrib["Target"]
        for relationship in root
        if "Id" in relationship.attrib and "Target" in relationship.attrib
    }


def _sheet_part(archive: ZipFile, sheet_name: str) -> str | None:
    workbook = ET.fromstring(archive.read("xl/workbook.xml"))
    relationships = _relationships(archive, "xl/workbook.xml")
    for sheet in workbook.findall(f".//{{{_MAIN_NS}}}sheet"):
        if sheet.attrib.get("name") != sheet_name:
            continue
        relationship_id = sheet.attrib.get(f"{{{_REL_NS}}}id")
        target = relationships.get(relationship_id or "")
        if target:
            return _resolve_target("xl/workbook.xml", target)
    return None


def _image_type(data: bytes) -> tuple[str, str] | None:
    """Return a browser-safe MIME type and extension for common images."""
    if data.startswith(b"\x89PNG\r\n\x1a\n"):
        return "image/png", ".png"
    if data.startswith(b"\xff\xd8\xff"):
        return "image/jpeg", ".jpg"
    if data.startswith((b"GIF87a", b"GIF89a")):
        return "image/gif", ".gif"
    if len(data) >= 12 and data.startswith(b"RIFF") and data[8:12] == b"WEBP":
        return "image/webp", ".webp"
    if data.startswith(b"BM"):
        return "image/bmp", ".bmp"
    return None


def read_embedded_images(
    source: bytes, sheet_name: str, image_column: int | None
) -> dict[int, dict[str, Any]]:
    """Return ``{excel_row: image}`` for anchors in the image column.

    ``image_column`` is zero-based, matching the worksheet column index in the
    drawing XML.  Images in other columns (for example a supplier logo) are
    deliberately ignored.  Reused image relationships are fine: each row gets
    its own reference to the same bytes.
    """
    if image_column is None or image_column < 0:
        return {}

    with ZipFile(io.BytesIO(source)) as archive:
        sheet_part = _sheet_part(archive, sheet_name)
        if not sheet_part:
            return {}
        sheet = ET.fromstring(archive.read(sheet_part))
        drawing = sheet.find(f"{{{_MAIN_NS}}}drawing")
        if drawing is None:
            return {}
        sheet_relationships = _relationships(archive, sheet_part)
        drawing_id = drawing.attrib.get(f"{{{_REL_NS}}}id")
        drawing_target = sheet_relationships.get(drawing_id or "")
        if not drawing_target:
            return {}
        drawing_part = _resolve_target(sheet_part, drawing_target)
        drawing_root = ET.fromstring(archive.read(drawing_part))
        drawing_relationships = _relationships(archive, drawing_part)

        images: dict[int, dict[str, Any]] = {}
        for anchor in drawing_root:
            start = anchor.find(f"{{{_XDR_NS}}}from")
            blip = anchor.find(f".//{{{_A_NS}}}blip")
            if start is None or blip is None:
                continue
            row_node = start.find(f"{{{_XDR_NS}}}row")
            column_node = start.find(f"{{{_XDR_NS}}}col")
            if row_node is None or column_node is None:
                continue
            try:
                row = int(row_node.text or "") + 1
                column = int(column_node.text or "")
            except ValueError:
                continue
            if column != image_column or row in images:
                continue
            relationship_id = blip.attrib.get(f"{{{_REL_NS}}}embed")
            target = drawing_relationships.get(relationship_id or "")
            if not target:
                continue
            image_part = _resolve_target(drawing_part, target)
            try:
                data = archive.read(image_part)
            except KeyError:
                continue
            image_type = _image_type(data)
            if image_type is None:
                continue
            mime_type, extension = image_type
            images[row] = {
                "data": data,
                "mime_type": mime_type,
                "extension": extension,
            }
        return images
