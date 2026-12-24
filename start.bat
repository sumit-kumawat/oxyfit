@echo off
REM OxyFit local server. Usage: start.bat [port]   (default 8000)
cd /d "%~dp0"
set PORT=%1
if "%PORT%"=="" set PORT=8000
where php >nul 2>nul || (echo PHP 8.1+ is required. Install PHP and add it to PATH. & exit /b 1)
echo OxyFit running at http://localhost:%PORT%   (public website: http://localhost:%PORT%/public/)
php -S 127.0.0.1:%PORT% router.php
