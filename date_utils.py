"""Consistent human-readable date and time formatting for the UI.

The database keeps its original values.  This helper only changes their
presentation: ``DD-MM-YYYY`` followed by the stored time when one is present.
No timezone conversion is performed, so the displayed wall time stays the same
as the value stored by the application.
"""
from __future__ import annotations

import re
from datetime import date, datetime
from typing import Any


_TIME_SUFFIX = (
    r"(?:[T\s]+(?P<hour>\d{2}):(?P<minute>\d{2})"
    r"(?::(?P<second>\d{2})(?:\.\d+)?)?"
    r"(?:\s*(?:[Zz]|[+-]\d{2}:?\d{2}))?)?"
)
_ISO_DATE_RE = re.compile(
    r"^(?P<year>\d{4})-(?P<month>\d{2})-(?P<day>\d{2})" + _TIME_SUFFIX + r"$"
)
_DAY_FIRST_DATE_RE = re.compile(
    r"^(?P<day>\d{2})[.-](?P<month>\d{2})[.-](?P<year>\d{4})"
    + _TIME_SUFFIX
    + r"$"
)


def _format_match(
    match: re.Match[str], *, day_first: bool = False, include_midnight: bool = True
) -> str | None:
    if day_first:
        day = int(match.group("day"))
        month = int(match.group("month"))
        year = int(match.group("year"))
    else:
        year = int(match.group("year"))
        month = int(match.group("month"))
        day = int(match.group("day"))

    hour_text = match.group("hour")
    minute_text = match.group("minute")
    second_text = match.group("second")
    hour = int(hour_text) if hour_text is not None else 0
    minute = int(minute_text) if minute_text is not None else 0
    second = int(second_text) if second_text is not None else 0
    try:
        datetime(year, month, day, hour, minute, second)
    except ValueError:
        return None

    result = f"{day:02d}-{month:02d}-{year:04d}"
    has_time = hour_text is not None and (
        include_midnight or any((hour, minute, second))
    )
    if has_time:
        result += f" {hour:02d}:{minute:02d}"
        if second_text is not None:
            result += f":{second:02d}"
    return result


def format_date(value: Any, *, include_midnight: bool = True) -> str:
    """Return ``DD-MM-YYYY`` and, when supplied, `` HH:MM[:SS]``.

    ISO/SQLite timestamps and existing ``DD.MM.YYYY``/``DD-MM-YYYY`` values
    are supported.  Date-only values stay date-only.  Set ``include_midnight``
    to false for date-only fields such as Excel delivery dates.  Unrecognised
    text (for example ``3 дн``) is returned unchanged rather than discarded.
    """
    if value is None:
        return ""
    if isinstance(value, datetime):
        # Let the string parser retain the time, including midnight and any
        # timezone suffix, without converting the stored wall time.
        return format_date(value.isoformat(), include_midnight=include_midnight)
    if isinstance(value, date):
        return value.strftime("%d-%m-%Y")

    text = str(value).strip()
    if not text:
        return ""
    for pattern, day_first in (
        (_ISO_DATE_RE, False),
        (_DAY_FIRST_DATE_RE, True),
    ):
        match = pattern.fullmatch(text)
        if match:
            formatted = _format_match(
                match, day_first=day_first, include_midnight=include_midnight
            )
            if formatted is not None:
                return formatted
    return text
