@echo off
setlocal
cd /d "%~dp0"
set "LARAVEL_DIR=%~dp0..\matanao-disaster"
set "HERD_PHP=%USERPROFILE%\.config\herd\bin\php84\php.exe"
if not exist "%HERD_PHP%" set "HERD_PHP=php.exe"
if not exist "%LARAVEL_DIR%\.env" (
  echo Laravel .env is missing.
  exit /b 1
)
start "Matanao Laravel API" /d "%LARAVEL_DIR%\public" "%HERD_PHP%" -d upload_max_filesize=10M -d post_max_size=320M -d max_file_uploads=60 -S 0.0.0.0:8000 ..\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php
call npx expo start --lan
