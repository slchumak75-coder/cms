"""Start a standalone CMS executable in a clean folder and verify it."""
from __future__ import annotations

import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from urllib.error import URLError
from urllib.request import ProxyHandler, build_opener


EXPECTED_PRODUCTS = 1978


def _free_port() -> int:
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def _fetch(url: str) -> tuple[int, bytes]:
    # Never route local smoke requests through a CI/proxy environment variable.
    opener = build_opener(ProxyHandler({}))
    with opener.open(url, timeout=2) as response:
        return response.status, response.read()


def _stop(process: subprocess.Popen, executable_name: str) -> None:
    if os.name == "nt":
        # A onefile bootloader starts a child Python process. The bootloader can
        # exit before that child, so also kill our uniquely named copy by image.
        if process.poll() is None:
            subprocess.run(
                ["taskkill", "/F", "/T", "/PID", str(process.pid)],
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
                check=False,
            )
        subprocess.run(
            ["taskkill", "/F", "/IM", executable_name],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            check=False,
        )
    elif process.poll() is None:
        process.terminate()
    try:
        process.wait(timeout=10)
    except subprocess.TimeoutExpired:
        process.kill()
        process.wait(timeout=10)


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: python packaging/smoke_test.py path/to/CMS.exe", file=sys.stderr)
        return 2

    executable = Path(sys.argv[1]).resolve()
    if not executable.is_file():
        print(f"Executable not found: {executable}", file=sys.stderr)
        return 2

    with tempfile.TemporaryDirectory(
        prefix="cms-exe-smoke-", ignore_cleanup_errors=True
    ) as temp_dir:
        temp = Path(temp_dir)
        # Copy only the executable. No source files, data folder, XLSX files or
        # Python installation are visible beside it in this clean directory.
        # A unique image name lets Windows clean up a onefile child process too.
        standalone_exe = temp / f"CMS-smoke-{os.getpid()}.exe"
        shutil.copy2(executable, standalone_exe)
        port = _free_port()
        env = os.environ.copy()
        env.pop("CMS_DATABASE", None)
        env.pop("CMS_DATA_DIR", None)
        env["PORT"] = str(port)
        env["PYTHONUNBUFFERED"] = "1"
        log_path = temp / "cms.log"

        with log_path.open("w", encoding="utf-8") as log:
            process = subprocess.Popen(
                [str(standalone_exe)],
                cwd=temp,
                env=env,
                stdout=log,
                stderr=subprocess.STDOUT,
            )
            try:
                deadline = time.monotonic() + 600
                while time.monotonic() < deadline:
                    if process.poll() is not None:
                        raise RuntimeError(f"CMS exited with code {process.returncode}")
                    try:
                        status, _ = _fetch(f"http://127.0.0.1:{port}/api/health")
                        if status == 200:
                            break
                    except (OSError, URLError):
                        pass
                    time.sleep(1)
                else:
                    raise RuntimeError("Timed out waiting for CMS health endpoint")

                status, body = _fetch(
                    f"http://127.0.0.1:{port}/api/products?page_size=1"
                )
                payload = json.loads(body)
                if status != 200 or payload.get("total") != EXPECTED_PRODUCTS:
                    raise RuntimeError(
                        f"Expected {EXPECTED_PRODUCTS} seeded products, got {payload}"
                    )

                status, body = _fetch(f"http://127.0.0.1:{port}/store/")
                expected_storefront_text = (
                    "СТРОЙМАРКЕТ", "Самовывоз", "Интернет-магазин", "+375(29)1228119", "store-catalog-main", "catalog-category-dropdown", "Фильтры",
                    "Сначала дешевле", "Бренд", "Доставка", "Новинки", "Все товары", "store-footer-sections", "Реквизиты", "catalog-page-size-form", "store-logo.png", "store-header-contacts", "+375 15 963-63-85",
                )
                if status != 200 or any(
                    text.encode("utf-8") not in body for text in expected_storefront_text
                ):
                    raise RuntimeError("Storefront returned an unexpected response")
                status, _ = _fetch(f"http://127.0.0.1:{port}/store/info/price-list")
                if status != 200:
                    raise RuntimeError("Storefront information page is unavailable")
                status, css = _fetch(f"http://127.0.0.1:{port}/static/store.css")
                if status != 200 or b"store-catalog-main" not in css:
                    raise RuntimeError("Bundled full-width storefront CSS is unavailable")
                status, logo = _fetch(f"http://127.0.0.1:{port}/static/store-logo.png")
                if status != 200 or not logo.startswith(bytes.fromhex("89504e470d0a1a0a")):
                    raise RuntimeError("Bundled storefront logo is unavailable")

                database = temp / "data" / "cms.db"
                if not database.is_file() or database.stat().st_size == 0:
                    raise RuntimeError(f"Persistent database was not created: {database}")
                print(
                    f"EXE smoke test OK on port {port}: "
                    f"{EXPECTED_PRODUCTS} products; database {database}",
                    flush=True,
                )
            except Exception:
                print(log_path.read_text(encoding="utf-8", errors="replace"), file=sys.stderr)
                raise
            finally:
                _stop(process, standalone_exe.name)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
