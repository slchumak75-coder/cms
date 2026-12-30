@echo off
setlocal
cd /d "%~dp0"
title CMS Launcher

rem Windows launcher for the local CMS prototype.
rem Requires Python 3.11 or newer.

if not exist "app.py" goto :missing_app
if not exist "requirements.txt" goto :missing_requirements
set "PYTHON_CMD="

where python >nul 2>&1
if errorlevel 1 goto :try_py
python -c "import sys;sys.exit(sys.version_info[:2] < (3, 11))" >nul 2>&1
if errorlevel 1 goto :try_py
set "PYTHON_CMD=python"
goto :python_found

:try_py
where py >nul 2>&1
if errorlevel 1 goto :no_python
py -3.11 -c "import sys;sys.exit(sys.version_info[:2] < (3, 11))" >nul 2>&1
if not errorlevel 1 goto :py311
py -c "import sys;sys.exit(sys.version_info[:2] < (3, 11))" >nul 2>&1
if errorlevel 1 goto :no_python
set "PYTHON_CMD=py"
goto :python_found

:py311
set "PYTHON_CMD=py -3.11"
goto :python_found

:python_found
if exist ".venv\Scripts\python.exe" goto :dependencies
%PYTHON_CMD% -m venv .venv
if errorlevel 1 goto :setup_error

:dependencies
".venv\Scripts\python.exe" -m pip install --disable-pip-version-check -r requirements.txt
if errorlevel 1 goto :setup_error

if not defined PORT set "PORT=5000"
set "PYTHONUNBUFFERED=1"
echo.
echo Starting CMS. Keep this window open.
echo Store: http://127.0.0.1:%PORT%/store/
echo CMS:   http://127.0.0.1:%PORT%/
echo Press Ctrl+C to stop the server.
echo.

".venv\Scripts\python.exe" app.py
set "APP_EXIT=%ERRORLEVEL%"
echo.
echo Server stopped. Exit code: %APP_EXIT%
pause
exit /b %APP_EXIT%

:missing_app
echo Error: app.py was not found.
echo Extract the complete CMS archive and run START_CMS.bat from that folder.
pause
exit /b 1

:missing_requirements
echo Error: requirements.txt was not found.
pause
exit /b 1

:no_python
echo Python 3.11 or newer was not found.
echo Install Python from https://www.python.org/downloads/
echo During installation, enable "Add Python to PATH".
pause
exit /b 1

:setup_error
echo.
echo Setup failed. Read the error above and try again.
pause
exit /b 1
