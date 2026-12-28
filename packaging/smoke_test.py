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
import traceback
from urllib.error import URLError
from urllib.request import ProxyHandler, build_opener


EXPECTED_PRODUCTS = 1978
REPORT_PATH = Path("cms-smoke-report.txt")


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


def _emit_failure(report: str) -> None:
    REPORT_PATH.write_text(report, encoding="utf-8")
    # The Windows runner may use cp1252 for stdout/stderr.
    console_report = report.encode("ascii", "backslashreplace").decode("ascii")
    print(console_report, file=sys.stderr)
    annotation = console_report[:12000]
    annotation = (
        annotation.replace("%", "%25")
        .replace("\r", "%0D")
        .replace("\n", "%0A")
    )
    print(f"::error title=CMS EXE smoke test::{annotation}", flush=True)


def _run() -> int:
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
                if status != 200 or "СТРОЙМАРКЕТ".encode("utf-8") not in body:
                    raise RuntimeError("Storefront returned an unexpected response")
                status, _ = _fetch(f"http://127.0.0.1:{port}/static/store.css")
                if status != 200:
                    raise RuntimeError("Bundled storefront CSS is unavailable")

                database = temp / "data" / "cms.db"
                if not database.is_file() or database.stat().st_size == 0:
                    raise RuntimeError(f"Persistent database was not created: {database}")
                print(
                    f"EXE smoke test OK on port {port}: "
                    f"{EXPECTED_PRODUCTS} products; database {database}"
                )
            except Exception:
                report = (
                    "CMS EXE smoke test failed\n"
                    f"Executable: {standalone_exe}\n"
                    f"Working directory: {temp}\n"
                    f"Port: {port}\n"
                    f"Traceback:\n{traceback.format_exc()}\n"
                    "CMS log:\n"
                    + log_path.read_text(encoding="utf-8", errors="replace")
                )
                _emit_failure(report)
                raise
            finally:
                _stop(process, standalone_exe.name)

    return 0


def main() -> int:
    # Catch failures before the detailed _run block as well (copy/Popen/etc.).
    REPORT_PATH.unlink(missing_ok=True)
    try:
        return _run()
    except Exception:
        if not REPORT_PATH.exists():
            _emit_failure(
                "CMS EXE smoke test failed before detailed checks\n"
                f"Command: {' '.join(sys.argv)}\n"
                f"Traceback:\n{traceback.format_exc()}\n"
            )
        raise


if __name__ == "__main__":
    raise SystemExit(main())
