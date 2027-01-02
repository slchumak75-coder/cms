from __future__ import annotations

import unittest
from datetime import date, datetime

from date_utils import format_date


class DateUtilsTestCase(unittest.TestCase):
    def test_supported_date_and_time_values(self):
        cases = {
            "2026-12-23": "23-12-2026",
            "2026-12-23T00:00:00": "23-12-2026 00:00:00",
            "2026-12-29 20:38:28": "29-12-2026 20:38:28",
            "2026-12-29T21:52:12+00:00": "29-12-2026 21:52:12",
            "2026-12-29T21:52": "29-12-2026 21:52",
            "24.12.2026": "24-12-2026",
            "23-12-2026 14:30": "23-12-2026 14:30",
            "3 дн": "3 дн",
        }
        for value, expected in cases.items():
            with self.subTest(value=value):
                self.assertEqual(format_date(value), expected)
        self.assertEqual(
            format_date("2026-12-23T00:00:00", include_midnight=False),
            "23-12-2026",
        )
        self.assertEqual(
            format_date("2026-12-23T00:00:01", include_midnight=False),
            "23-12-2026 00:00:01",
        )

    def test_date_objects_and_invalid_values(self):
        self.assertEqual(format_date(date(2026, 12, 23)), "23-12-2026")
        self.assertEqual(
            format_date(datetime(2026, 12, 23, 14, 30, 15)),
            "23-12-2026 14:30:15",
        )
        self.assertEqual(format_date(None), "")
        self.assertEqual(format_date(""), "")
        self.assertEqual(format_date("не дата"), "не дата")
        self.assertEqual(format_date("2026-99-99"), "2026-99-99")


if __name__ == "__main__":
    unittest.main()
