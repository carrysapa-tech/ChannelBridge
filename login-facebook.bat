@echo off
setlocal
set "CONNECTOR=%~dp0facebook-connector"
cd /d "%CONNECTOR%"
if not exist "node_modules\playwright" (
  echo ERROR: Run "npm install" and "npx playwright install chromium" inside facebook-connector first.
  pause
  exit /b 1
)
call npm run login
pause
