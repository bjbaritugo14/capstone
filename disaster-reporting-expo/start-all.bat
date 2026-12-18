@echo off
cd /d "%~dp0"
echo The Expo tunnel carries Metro traffic. The API URL must also be reachable from the device.
call npx expo start --tunnel
