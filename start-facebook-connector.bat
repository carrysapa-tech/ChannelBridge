@echo off
setlocal
set "ROOT=%~dp0"
set "CONNECTOR=%ROOT%facebook-connector"
cd /d "%CONNECTOR%"

where node >nul 2>nul
if errorlevel 1 (
  echo ERROR: Node.js is not installed or is not on PATH.
  exit /b 1
)

if not exist ".env" (
  echo ERROR: facebook-connector\.env is missing.
  echo Copy .env.example to .env and configure FB_PAGE_URL and DB_* settings.
  exit /b 1
)

if not exist "fb-state.json" (
  echo ERROR: facebook-connector\fb-state.json is missing.
  echo Run "npm run login" inside facebook-connector first to log in manually.
  exit /b 1
)

if not exist "node_modules\playwright" (
  echo ERROR: Connector dependencies are missing.
  echo Run: npm install
  exit /b 1
)

if not exist "logs" mkdir "logs"

if exist "connector.pid" (
  powershell -NoProfile -ExecutionPolicy Bypass -Command "$pidFile='%CONNECTOR%\connector.pid'; $target=[int](Get-Content -LiteralPath $pidFile -ErrorAction Stop); if(Get-Process -Id $target -ErrorAction SilentlyContinue){ Write-Output 'Facebook connector is already running.'; exit 0 }; Remove-Item -LiteralPath $pidFile -Force -ErrorAction Stop; Write-Output 'Removed stale Facebook connector PID file.'"
  if errorlevel 1 exit /b 1
)

powershell -NoProfile -ExecutionPolicy Bypass -Command "$node=(Get-Command node -ErrorAction Stop).Source; Start-Process -FilePath $node -ArgumentList 'src/worker.js' -WorkingDirectory '%CONNECTOR%' -WindowStyle Hidden -RedirectStandardOutput '%CONNECTOR%\logs\console.log' -RedirectStandardError '%CONNECTOR%\logs\console-error.log' | Out-Null"
if errorlevel 1 (
  echo ERROR: Could not start the Facebook connector. Check Node.js and facebook-connector\logs\console-error.log.
  exit /b 1
)

echo Facebook connector started. Logs: facebook-connector\logs\console.log
exit /b 0
