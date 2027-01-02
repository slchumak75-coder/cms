"""Filesystem locations for source and PyInstaller builds."""
from __future__ import annotations

import os
import sys
from pathlib import Path


SOURCE_ROOT = Path(__file__).resolve().parent

if getattr(sys, "frozen", False):
    _executable_root = Path(sys.executable).resolve().parent
    RESOURCE_ROOT = Path(getattr(sys, "_MEIPASS", _executable_root))
    _default_data_root = _executable_root
else:
    RESOURCE_ROOT = SOURCE_ROOT
    _default_data_root = SOURCE_ROOT

DATA_ROOT = Path(os.environ.get("CMS_DATA_DIR", str(_default_data_root)))
