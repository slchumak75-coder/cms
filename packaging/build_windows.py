"""Build the standalone Windows CMS executable with PyInstaller."""
from __future__ import annotations

import os
from pathlib import Path

import PyInstaller.__main__


ROOT = Path(__file__).resolve().parents[1]
os.chdir(ROOT)

arguments = [
    "app.py",
    "--noconfirm",
    "--clean",
    "--onefile",
    "--console",
    "--name",
    "CMS",
    "--hidden-import",
    "scripts.seed",
]

for source, target in (
    ("templates", "templates"),
    ("static", "static"),
    ("ООО_ТД_Комплект_(окончательно).xlsx", "."),
    ("Ю-Пласт общий загрузочный файл.xlsx", "."),
):
    arguments.extend(["--add-data", f"{source}{os.pathsep}{target}"])

PyInstaller.__main__.run(arguments)
