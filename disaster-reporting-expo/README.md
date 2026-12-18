# Disaster Reporting Expo App

The Field Officer app uses the Laravel API for login, reports, accidents, and
evidence. Laravel uses the local MySQL database and stores new evidence in its
private filesystem. Existing Field Officer accounts use their Laravel passwords.

## Local development on Windows

Set `EXPO_PUBLIC_API_BASE_URL` in the Expo `.env` to
`http://YOUR_PC_LAN_IP:8000/api`. Keep the phone and PC on the same network.

```powershell
npm ci
npm run start:full
```

Scan the Expo QR code. The launcher starts Laravel on port 8000 and Expo in LAN
mode. The Laravel web dashboard is also available through Herd. For an Android
emulator, use `http://10.0.2.2:8000/api`. For a browser on the PC, use
`http://127.0.0.1:8000/api` or the Herd site URL with `/api` appended.

Restart Expo after an API URL change. An Expo tunnel carries Metro traffic, so
the phone still needs network access to the configured Laravel API.

## Build Android

For a release APK, set the Expo API URL to an HTTPS Laravel endpoint reachable
from the phone, then run `npm run build:android` with the Android SDK and JDK 17
or newer. The APK includes the Expo bundle and uses its configured Laravel API.
Use Expo Go or a native debug build for the local HTTP endpoint.

See the [MySQL and Herd setup guide](../matanao-disaster/docs/mysql-herd-migration.md)
for the database, evidence, and backup instructions.
